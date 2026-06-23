<?php
// teacher-messages.php - One-on-one messaging for teachers
session_start();
include(__DIR__ . "/includes/db.php");
include(__DIR__ . "/includes/functions.php");

// Check if user is logged in and has 'teacher' role
check_session();
if ($_SESSION['role'] !== 'teacher') {
    header("Location: login.php");
    exit;
}

date_default_timezone_set('UTC');

// Get teacher details
$teacher_id = $_SESSION['user_id'];
$teacher_name = "Teacher";
$initials = "T";

// Initialize variables to avoid undefined warnings
$selected_contact_id = 0;
$selected_type = '';
$errors = [];
$success = '';

// Check for unread messages count for badge - FIXED: Only count messages from existing users
$unread_messages_count = 0;
try {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) as unread_count 
        FROM direct_messages dm
        WHERE dm.receiver_id = ? 
        AND dm.is_read = 0
        AND EXISTS (
            SELECT 1 FROM students WHERE id = dm.sender_id
            UNION ALL
            SELECT 1 FROM financiers WHERE id = dm.sender_id  
            UNION ALL
            SELECT 1 FROM users WHERE id = dm.sender_id
        )
    ");
    $stmt->execute([$teacher_id]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    $unread_messages_count = $result['unread_count'] ?? 0;
} catch (PDOException $e) {
    error_log("Error counting unread messages: " . $e->getMessage());
}

try {
    // Get teacher name
    $stmt = $pdo->prepare("SELECT first_name, last_name FROM users WHERE id = :teacher_id");
    $stmt->execute(['teacher_id' => $teacher_id]);
    $teacher = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($teacher) {
        $teacher_name = $teacher['first_name'] . ' ' . $teacher['last_name'];
        $initials = strtoupper(substr($teacher['first_name'], 0, 1) . substr($teacher['last_name'], 0, 1));
    }

    // Get students assigned to this teacher (only active students)
    $stmt = $pdo->prepare("
        SELECT DISTINCT s.id, CONCAT(s.first_name, ' ', s.surname) AS full_name, 'student' as role
        FROM students s
        INNER JOIN student_teacher_assignments sta ON s.id = sta.student_id
        WHERE sta.teacher_id = :teacher_id
        AND s.id IS NOT NULL
        ORDER BY s.first_name, s.surname
    ");
    $stmt->execute(['teacher_id' => $teacher_id]);
    $students = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get parents of assigned students - Fetch from financiers table (only active parents with active students)
    $stmt = $pdo->prepare("
        SELECT DISTINCT 
            f.id as parent_id,
            f.email,
            s.financier_name,
            CONCAT(s.first_name, ' ', s.surname) as student_name,
            'parent' as role
        FROM financiers f
        JOIN students s ON f.student_id = s.id
        INNER JOIN student_teacher_assignments sta ON s.id = sta.student_id
        WHERE sta.teacher_id = :teacher_id 
        AND s.financier_name IS NOT NULL 
        AND s.financier_name != ''
        AND f.id IS NOT NULL
        AND s.id IS NOT NULL
        ORDER BY s.financier_name
    ");
    $stmt->execute(['teacher_id' => $teacher_id]);
    $parents = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Process parents to use proper IDs and display names
    $processed_parents = [];
    foreach ($parents as $parent) {
        $processed_parents[] = [
            'id' => $parent['parent_id'], // Use actual financier ID
            'full_name' => $parent['financier_name'],
            'display_name' => $parent['financier_name'] . ' (Parent of ' . $parent['student_name'] . ')',
            'role' => 'parent',
            'student_id' => $parent['parent_id']
        ];
    }

    // Get other teachers, content developers, and admins (only active users)
    $stmt = $pdo->prepare("
        SELECT id, CONCAT(first_name, ' ', last_name) AS full_name, role,
               CASE 
                   WHEN role = 'teacher' THEN CONCAT(first_name, ' ', last_name, ' (Teacher)')
                   WHEN role = 'admin' THEN CONCAT(first_name, ' ', last_name, ' (Admin)')
                   WHEN role = 'content_developer' THEN CONCAT(first_name, ' ', last_name, ' (Content Developer)')
                   ELSE CONCAT(first_name, ' ', last_name)
               END as display_name
        FROM users 
        WHERE id != :teacher_id 
        AND role IN ('teacher', 'admin', 'content_developer')
        AND id IS NOT NULL
        ORDER BY role, first_name, last_name
    ");
    $stmt->execute(['teacher_id' => $teacher_id]);
    $staff = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Process students to add display names
    $processed_students = [];
    foreach ($students as $student) {
        $processed_students[] = [
            'id' => $student['id'],
            'full_name' => $student['full_name'],
            'display_name' => $student['full_name'] . ' (Student)',
            'role' => 'student'
        ];
    }

    // Combine all contacts
    $contacts = array_merge($processed_students, $processed_parents, $staff);

} catch (PDOException $e) {
    error_log("Error loading contacts: " . $e->getMessage());
    $error_message = "Database error loading contacts.";
    $contacts = [];
}

// Handle sending message
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['send_message'])) {
        $receiver_id = $_POST['receiver_id'] ?? 0;
        $receiver_type = $_POST['receiver_type'] ?? '';
        $message = trim($_POST['message'] ?? '');

        if (!$receiver_id || !in_array($receiver_type, ['student', 'parent', 'teacher', 'admin', 'content_developer'])) {
            $errors[] = "Invalid recipient.";
        } else {
            // Validate that the recipient still exists in the database
            $recipient_exists = false;
            $recipient_name = "Unknown";
            
            try {
                if ($receiver_type === 'student') {
                    $stmt = $pdo->prepare("SELECT CONCAT(first_name, ' ', surname) AS full_name FROM students WHERE id = ?");
                    $stmt->execute([$receiver_id]);
                    $recipient = $stmt->fetch();
                    if ($recipient) {
                        $recipient_exists = true;
                        $recipient_name = $recipient['full_name'];
                    }
                } elseif ($receiver_type === 'parent') {
                    $stmt = $pdo->prepare("
                        SELECT s.financier_name 
                        FROM financiers f
                        JOIN students s ON f.student_id = s.id
                        WHERE f.id = ?
                    ");
                    $stmt->execute([$receiver_id]);
                    $recipient = $stmt->fetch();
                    if ($recipient) {
                        $recipient_exists = true;
                        $recipient_name = $recipient['financier_name'];
                    }
                } else {
                    $stmt = $pdo->prepare("SELECT CONCAT(first_name, ' ', last_name) AS full_name FROM users WHERE id = ? AND role = ?");
                    $stmt->execute([$receiver_id, $receiver_type]);
                    $recipient = $stmt->fetch();
                    if ($recipient) {
                        $recipient_exists = true;
                        $recipient_name = $recipient['full_name'];
                    }
                }
                
                if (!$recipient_exists) {
                    $errors[] = "The recipient you are trying to message no longer exists or has been removed from the system.";
                }
            } catch (PDOException $e) {
                error_log("Error validating recipient: " . $e->getMessage());
                $errors[] = "Error validating recipient. Please try again.";
            }
        }
        
        if (empty($message) && empty($_FILES['attachment']['name'])) {
            $errors[] = "Message cannot be empty or must include an attachment.";
        }

        if (strlen($message) > 1000) {
            $errors[] = "Message too long.";
        }

        if (empty($errors)) {
            try {
                // Insert message into direct_messages table
                $stmt = $pdo->prepare("
                    INSERT INTO direct_messages (sender_id, receiver_id, message, created_at)
                    VALUES (?, ?, ?, NOW())
                ");
                $stmt->execute([$teacher_id, $receiver_id, $message]);
                $message_id = $pdo->lastInsertId();
                
                // Handle file upload
                if (isset($_FILES['attachment']) && $_FILES['attachment']['error'] === UPLOAD_ERR_OK) {
                    $upload_dir = __DIR__ . '/uploads/messages/';
                    if (!is_dir($upload_dir)) {
                        mkdir($upload_dir, 0755, true);
                    }
                    
                    $file_name = basename($_FILES['attachment']['name']);
                    $file_tmp = $_FILES['attachment']['tmp_name'];
                    $file_size = $_FILES['attachment']['size'];
                    $file_type = $_FILES['attachment']['type'];
                    
                    // Generate unique filename
                    $file_extension = pathinfo($file_name, PATHINFO_EXTENSION);
                    $unique_name = uniqid() . '_' . time() . '.' . $file_extension;
                    $file_path = $upload_dir . $unique_name;
                    
                    // Check file size (5MB limit)
                    if ($file_size > 5 * 1024 * 1024) {
                        $errors[] = "File size too large. Maximum 5MB allowed.";
                    } else {
                        // Move uploaded file
                        if (move_uploaded_file($file_tmp, $file_path)) {
                            // Insert file info into message_uploads table
                            $stmt = $pdo->prepare("
                                INSERT INTO message_uploads (message_id, file_name, file_path, file_type, file_size)
                                VALUES (?, ?, ?, ?, ?)
                            ");
                            $stmt->execute([$message_id, $file_name, $unique_name, $file_type, $file_size]);
                        } else {
                            $errors[] = "Failed to upload file.";
                        }
                    }
                }

                if (empty($errors)) {
                    $success = "Message sent!";
                    // Redirect to stay in the same conversation
                    header("Location: teacher-messages.php?to=$receiver_id&type=$receiver_type&success=1");
                    exit;
                }
            } catch (PDOException $e) {
                error_log("Send message error: " . $e->getMessage());
                $errors[] = "Failed to send message.";
            }
        }
    }
    
    // Handle message editing
    if (isset($_POST['edit_message'])) {
        $message_id = $_POST['message_id'] ?? 0;
        $edited_message = trim($_POST['edited_message'] ?? '');
        
        if ($message_id && !empty($edited_message)) {
            try {
                // Check if the message belongs to the current user
                $stmt = $pdo->prepare("SELECT id FROM direct_messages WHERE id = ? AND sender_id = ?");
                $stmt->execute([$message_id, $teacher_id]);
                $message = $stmt->fetch();
                
                if ($message) {
                    // Update the message
                    $stmt = $pdo->prepare("UPDATE direct_messages SET message = ? WHERE id = ?");
                    $stmt->execute([$edited_message, $message_id]);
                    $success = "Message updated successfully!";
                    
                    // Get current conversation from POST or GET
                    $current_contact_id = $_POST['selected_contact_id'] ?? $_GET['to'] ?? 0;
                    $current_type = $_POST['selected_type'] ?? $_GET['type'] ?? '';
                    
                    // Redirect to stay in conversation
                    if ($current_contact_id) {
                        header("Location: teacher-messages.php?to=$current_contact_id&type=$current_type&success=1");
                        exit;
                    } else {
                        header("Location: teacher-messages.php?success=1");
                        exit;
                    }
                } else {
                    $errors[] = "You can only edit your own messages.";
                }
            } catch (PDOException $e) {
                error_log("Edit message error: " . $e->getMessage());
                $errors[] = "Failed to update message.";
            }
        } else {
            $errors[] = "Message cannot be empty.";
        }
    }
    
    // Handle message deletion
    if (isset($_POST['delete_message'])) {
        $message_id = $_POST['message_id'] ?? 0;
        
        if ($message_id) {
            try {
                // Check if the message belongs to the current user
                $stmt = $pdo->prepare("SELECT id FROM direct_messages WHERE id = ? AND sender_id = ?");
                $stmt->execute([$message_id, $teacher_id]);
                $message = $stmt->fetch();
                
                if ($message) {
                    // Delete message attachments first
                    $stmt = $pdo->prepare("DELETE FROM message_uploads WHERE message_id = ?");
                    $stmt->execute([$message_id]);
                    
                    // Delete the message
                    $stmt = $pdo->prepare("DELETE FROM direct_messages WHERE id = ?");
                    $stmt->execute([$message_id]);
                    $success = "Message deleted successfully!";
                    
                    // Get current conversation from POST or GET
                    $current_contact_id = $_POST['selected_contact_id'] ?? $_GET['to'] ?? 0;
                    $current_type = $_POST['selected_type'] ?? $_GET['type'] ?? '';
                    
                    // Redirect to stay in conversation
                    if ($current_contact_id) {
                        header("Location: teacher-messages.php?to=$current_contact_id&type=$current_type&success=1");
                        exit;
                    } else {
                        header("Location: teacher-messages.php?success=1");
                        exit;
                    }
                } else {
                    $errors[] = "You can only delete your own messages.";
                }
            } catch (PDOException $e) {
                error_log("Delete message error: " . $e->getMessage());
                $errors[] = "Failed to delete message.";
            }
        }
    }
}

// Fetch conversations (recent unique recipients) - Only show conversations with existing users
$conversations = [];
try {
    $stmt = $pdo->prepare("
        SELECT DISTINCT 
            CASE 
                WHEN sender_id = :teacher_id THEN receiver_id
                ELSE sender_id
            END as contact_id,
            MAX(created_at) as last_active
        FROM direct_messages
        WHERE sender_id = :teacher_id OR receiver_id = :teacher_id
        GROUP BY contact_id
        ORDER BY last_active DESC
        LIMIT 50
    ");
    $stmt->execute(['teacher_id' => $teacher_id]);
    $conversations_raw = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Filter conversations to only include existing users
    foreach ($conversations_raw as $conv) {
        $contact_id = $conv['contact_id'];
        $user_exists = false;
        
        // Check if contact exists in any of the user tables
        if ($contact_id > 0) {
            // Check students table
            $stmt = $pdo->prepare("SELECT id FROM students WHERE id = ?");
            $stmt->execute([$contact_id]);
            if ($stmt->fetch()) {
                $user_exists = true;
            } else {
                // Check financiers table
                $stmt = $pdo->prepare("SELECT id FROM financiers WHERE id = ?");
                $stmt->execute([$contact_id]);
                if ($stmt->fetch()) {
                    $user_exists = true;
                } else {
                    // Check users table
                    $stmt = $pdo->prepare("SELECT id FROM users WHERE id = ?");
                    $stmt->execute([$contact_id]);
                    if ($stmt->fetch()) {
                        $user_exists = true;
                    }
                }
            }
        }
        
        if ($user_exists && $contact_id != $teacher_id) {
            $conversations[] = $conv;
        }
    }
} catch (PDOException $e) {
    error_log("Error loading conversations: " . $e->getMessage());
}

// Load messages for selected conversation
$messages = [];
$selected_contact_id = isset($_GET['to']) ? (int)$_GET['to'] : 0;
$selected_type = $_GET['type'] ?? '';

// Get preselected contact info if coming from my-students.php
$preselected_contact_name = '';
$preselected_contact_type = '';
$preselected_contact_display = '';

// Check if we have parent info from URL parameters
$parent_name = $_GET['parent_name'] ?? '';
$student_name = $_GET['student_name'] ?? '';

// Validate that selected contact exists
$selected_contact_exists = false;
if ($selected_contact_id) {
    try {
        // Check if it's a student (positive ID)
        $stmt = $pdo->prepare("SELECT CONCAT(first_name, ' ', surname) AS full_name FROM students WHERE id = ?");
        $stmt->execute([$selected_contact_id]);
        $student = $stmt->fetch();
        
        if ($student) {
            $preselected_contact_name = $student['full_name'];
            $preselected_contact_type = 'student';
            $preselected_contact_display = $student['full_name'] . ' (Student)';
            $selected_contact_exists = true;
        } else {
            // Check if it's a parent (in financiers table)
            $stmt = $pdo->prepare("
                SELECT f.id, s.financier_name, CONCAT(s.first_name, ' ', s.surname) as student_name 
                FROM financiers f
                JOIN students s ON f.student_id = s.id
                WHERE f.id = ?
            ");
            $stmt->execute([$selected_contact_id]);
            $parent = $stmt->fetch();
            
            if ($parent) {
                $preselected_contact_name = $parent['financier_name'];
                $preselected_contact_type = 'parent';
                $preselected_contact_display = $parent['financier_name'] . ' (Parent of ' . $parent['student_name'] . ')';
                $selected_contact_exists = true;
            } else {
                // Check if it's a teacher/admin/content_developer
                $stmt = $pdo->prepare("SELECT CONCAT(first_name, ' ', last_name) AS full_name, role FROM users WHERE id = ?");
                $stmt->execute([$selected_contact_id]);
                $user = $stmt->fetch();
                
                if ($user) {
                    $preselected_contact_name = $user['full_name'];
                    $preselected_contact_type = $user['role'];
                    $role_display = ucfirst(str_replace('_', ' ', $user['role']));
                    $preselected_contact_display = $user['full_name'] . ' (' . $role_display . ')';
                    $selected_contact_exists = true;
                }
            }
        }
        
        // Override with URL parameters if available (for parents coming from my-students.php)
        if ($selected_type === 'parent' && $parent_name && $student_name) {
            $preselected_contact_display = $parent_name . ' (Parent of ' . $student_name . ')';
        }
        
        // If contact doesn't exist, show error
        if (!$selected_contact_exists) {
            $errors[] = "The user you are trying to message no longer exists or has been removed from the system.";
            $selected_contact_id = 0; // Reset selected contact
            $selected_type = '';
        }
    } catch (PDOException $e) {
        error_log("Error fetching preselected contact: " . $e->getMessage());
        $errors[] = "Error loading contact information. Please try again.";
        $selected_contact_id = 0;
        $selected_type = '';
    }
}

if ($selected_contact_id && $selected_contact_exists) {
    try {
        $stmt = $pdo->prepare("
            SELECT dm.*, 
                CASE 
                    WHEN u.id IS NOT NULL THEN CONCAT(u.first_name, ' ', u.last_name)
                    WHEN s.id IS NOT NULL AND dm.sender_id = s.id THEN CONCAT(s.first_name, ' ', s.surname)
                    WHEN f.id IS NOT NULL THEN COALESCE(s_parent.financier_name, CONCAT('Parent of ', s_parent.first_name, ' ', s_parent.surname))
                    ELSE 'Unknown'
                END as sender_name,
                CASE 
                    WHEN u.id IS NOT NULL THEN u.role
                    WHEN s.id IS NOT NULL AND dm.sender_id = s.id THEN 'student'
                    WHEN f.id IS NOT NULL THEN 'parent'
                    ELSE 'unknown'
                END as sender_type,
                mu.file_name,
                mu.file_path,
                mu.file_type,
                mu.file_size
            FROM direct_messages dm
            LEFT JOIN users u ON dm.sender_id = u.id
            LEFT JOIN students s ON dm.sender_id = s.id
            LEFT JOIN financiers f ON dm.sender_id = f.id
            LEFT JOIN students s_parent ON f.student_id = s_parent.id
            LEFT JOIN message_uploads mu ON dm.id = mu.message_id
            WHERE (dm.sender_id = ? AND dm.receiver_id = ?) OR (dm.sender_id = ? AND dm.receiver_id = ?)
            ORDER BY dm.created_at ASC
        ");
        $stmt->execute([$teacher_id, $selected_contact_id, $selected_contact_id, $teacher_id]);
        $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Mark messages as read when viewing conversation
        if (!empty($messages)) {
            $stmt = $pdo->prepare("
                UPDATE direct_messages
                SET is_read = 1
                WHERE receiver_id = ? AND sender_id = ? AND is_read = 0
            ");
            $stmt->execute([$teacher_id, $selected_contact_id]);
            
            // Update unread count after marking messages as read
            $stmt = $pdo->prepare("
                SELECT COUNT(*) as unread_count 
                FROM direct_messages dm
                WHERE dm.receiver_id = ? 
                AND dm.is_read = 0
                AND EXISTS (
                    SELECT 1 FROM students WHERE id = dm.sender_id
                    UNION ALL
                    SELECT 1 FROM financiers WHERE id = dm.sender_id  
                    UNION ALL
                    SELECT 1 FROM users WHERE id = dm.sender_id
                )
            ");
            $stmt->execute([$teacher_id]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            $unread_messages_count = $result['unread_count'] ?? 0;
        }
    } catch (PDOException $e) {
        error_log("Error loading messages: " . $e->getMessage());
    }
}

// Helper function to format file size
function formatFileSize($bytes) {
    if ($bytes == 0) return '0 Bytes';
    
    $k = 1024;
    $sizes = ['Bytes', 'KB', 'MB', 'GB'];
    $i = floor(log($bytes) / log($k));
    
    return round($bytes / pow($k, $i), 2) . ' ' . $sizes[$i];
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Teacher Messages - NovaTech FET College</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --navy: #1e3a6c;
            --gold: #fbbf24;
            --beige: #f5f5dc;
        }
        body { font-family: 'Poppins', sans-serif; }
        .bg-navy { background-color: var(--navy); }
        .bg-gold { background-color: var(--gold); }
        .bg-beige { background-color: var(--beige); }
        .text-navy { color: var(--navy); }
        .text-gold { color: var(--gold); }
        .border-gold { border-color: var(--gold); }
        .dashboard-card { transition: transform 0.3s ease, box-shadow 0.3s ease; }
        .dashboard-card:hover { transform: translateY(-5px); box-shadow: 0 10px 20px rgba(0, 0, 0, 0.1); }
        .sidebar { transition: all 0.3s ease; }
        .message { margin-bottom: 1rem; padding: 0.75rem; border-radius: 0.5rem; position: relative; padding-right: 60px; }
        .message.sent { background-color: #e0f2fe; border-left: 4px solid #0ea5e9; }
        .message.received { background-color: #f3f4f6; border-left: 4px solid #6b7280; }
        .message .username { font-weight: 600; }
        .message .time { font-size: 0.75rem; color: #6b7280; }
        .message-actions { position: absolute; top: 0.5rem; right: 0.5rem; opacity: 0; transition: opacity 0.3s; }
        .message:hover .message-actions { opacity: 1; }
        .attachment { margin-top: 0.5rem; padding: 0.5rem; background: rgba(255,255,255,0.5); border-radius: 0.25rem; }
        .file-attachment {
            display: inline-flex;
            align-items: center;
            background: #f3f4f6;
            padding: 8px 12px;
            border-radius: 6px;
            margin-top: 5px;
            text-decoration: none;
            color: #374151;
            border: 1px solid #d1d5db;
        }
        .file-attachment:hover {
            background: #e5e7eb;
        }
        .file-attachment i {
            margin-right: 8px;
            color: #6b7280;
        }
        .attachment-container {
            margin-top: 8px;
        }
        .image-preview {
            max-width: 300px;
            max-height: 200px;
            border-radius: 8px;
            margin-top: 8px;
            border: 1px solid #d1d5db;
            cursor: pointer;
            transition: transform 0.2s;
        }
        .image-preview:hover {
            transform: scale(1.02);
        }
        .video-preview {
            max-width: 300px;
            max-height: 200px;
            border-radius: 8px;
            margin-top: 8px;
            border: 1px solid #d1d5db;
        }
        .audio-preview {
            width: 100%;
            max-width: 300px;
            margin-top: 8px;
        }
        .search-suggestions {
            position: absolute;
            z-index: 10;
            background: white;
            border: 1px solid #d1d5db;
            border-top: none;
            max-height: 200px;
            overflow-y: auto;
            width: 100%;
            display: none;
        }
        .search-suggestion-item {
            padding: 0.5rem 1rem;
            cursor: pointer;
        }
        .search-suggestion-item:hover {
            background-color: #f3f4f6;
        }
        #attachmentArea {
            display: none;
            margin-bottom: 10px;
            padding: 10px;
            background: #f9fafb;
            border-radius: 8px;
            border: 1px dashed #d1d5db;
        }
        .file-preview-image {
            max-width: 200px;
            max-height: 150px;
            border-radius: 8px;
            margin-top: 5px;
            display: none;
        }
        @media (max-width: 768px) {
            .sidebar { position: fixed; left: -300px; z-index: 1000; height: 100vh; }
            .sidebar.active { left: 0; }
            .overlay { display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background-color: rgba(0, 0, 0, 0.5); z-index: 999; }
            .overlay.active { display: block; }
            .image-preview, .video-preview {
                max-width: 250px;
                max-height: 150px;
            }
        }
    </style>
</head>
<body class="bg-beige">
    <div class="overlay" id="overlay"></div>

    <!-- Sidebar Navigation -->
    <div class="sidebar bg-navy text-white w-64 fixed h-screen overflow-y-auto" id="sidebar">
        <div class="p-6">
            <div class="flex items-center justify-between mb-10">
                <div class="flex items-center">
                    <img src="Images/ChatGPT Image Sep 15, 2025, 08_43_22 PM.png" alt="NovaTech Logo" class="h-10 w-auto"/>
                    <span class="ml-3 text-xl font-bold">NovaTech FET <span class="text-gold">College</span></span>
                </div>
                <button class="text-white md:hidden" id="closeSidebar"><i class="fas fa-times"></i></button>
            </div>
            <div class="mb-8 p-4 bg-white bg-opacity-10 rounded-lg">
                <div class="flex items-center">
                    <div class="w-12 h-12 bg-gold rounded-full flex items-center justify-center mr-3">
                        <span class="text-navy font-bold"><?php echo $initials; ?></span>
                    </div>
                    <div>
                        <h3 class="font-semibold"><?php echo htmlspecialchars($teacher_name); ?></h3>
                        <p class="text-gold text-sm">Teacher Portal</p>
                    </div>
                </div>
            </div>
            <nav class="space-y-2">
                <a href="teacher_dashboard.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'teacher-dashboard.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-home mr-3"></i><span>Dashboard</span>
                </a>
				<a href="my-students.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-users mr-3"></i><span>My Students</span>
                </a>
                <a href="my-subjects.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-book mr-3"></i><span>My Subjects</span>
                </a>
                <a href="teacher-schedule.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-calendar-alt mr-3"></i><span>Timetable</span>
                </a>
                <a href="teacher-live-lessons.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-video mr-3"></i><span>Live Lessons</span>
                </a>
                <a href="assignments.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'assignments.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-check-square mr-3"></i><span>Assignments</span>
                </a>
                 <a href="teacher-messages.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white border-b-2 border-gold relative">
                    <i class="fas fa-envelope mr-3"></i><span>Messages</span>
                    <?php if ($unread_messages_count > 0): ?>
                    <span id="messagesBadge" class="ml-auto bg-gold text-navy text-xs px-2 py-1 rounded-full animate-pulse-slow">
                        <?php echo $unread_messages_count; ?>
                    </span>
                    <?php endif; ?>
                </a>
                <a href="teacher-settings.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-cog mr-3"></i><span>Settings</span>
                </a>
                <a href="logout.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-sign-out-alt mr-3"></i><span>Logout</span>
                </a>
            </nav>
        </div>
    </div>

    <!-- Main Content -->
    <div class="md:ml-64">
        <header class="bg-white shadow-md">
            <div class="container mx-auto px-6 py-4">
                <div class="flex items-center justify-between">
                    <button class="text-navy md:hidden" id="menuButton"><i class="fas fa-bars text-xl"></i></button>
                    <h1 class="text-xl font-bold text-navy">Teacher Messages</h1>
                    <div class="hidden md:flex items-center">
                        <div class="w-8 h-8 bg-gold rounded-full flex items-center justify-center mr-2">
                            <span class="text-navy font-bold text-sm"><?php echo $initials; ?></span>
                        </div>
                        <span class="text-navy font-medium"><?php echo htmlspecialchars($teacher_name); ?></span>
                    </div>
                </div>
            </div>
        </header>

        <main class="container mx-auto px-6 py-8">
            <!-- Display error messages at the top -->
            <?php if (!empty($errors)): ?>
                <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-6">
                    <div class="flex items-center">
                        <i class="fas fa-exclamation-triangle mr-2"></i>
                        <strong class="font-bold">Error:</strong>
                    </div>
                    <div class="mt-2">
                        <?php foreach ($errors as $error): ?>
                            <div class="ml-4">• <?php echo htmlspecialchars($error); ?></div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>
            
            <?php if ($success): ?>
                <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded mb-6">
                    <div class="flex items-center">
                        <i class="fas fa-check-circle mr-2"></i>
                        <span><?php echo htmlspecialchars($success); ?></span>
                    </div>
                </div>
            <?php endif; ?>

            <div class="grid grid-cols-1 lg:grid-cols-4 gap-6">
                <!-- New Message + Conversations -->
                <div class="lg:col-span-1 bg-white rounded-xl shadow-lg p-6 dashboard-card">
                    <h2 class="text-xl font-bold text-navy mb-4">New Message</h2>

                    <form method="POST" enctype="multipart/form-data" class="space-y-3" id="messageForm">
                        <input type="hidden" name="send_message" value="1">
                        <div class="relative">
                            <label class="block text-sm font-medium text-navy">Search Contact</label>
                            <input type="text" id="searchRecipient" placeholder="Type to search..." class="w-full p-2 border rounded mt-1" value="<?php echo $preselected_contact_display ? htmlspecialchars($preselected_contact_display) : ''; ?>">
                            <div id="searchSuggestions" class="search-suggestions"></div>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-navy">To</label>
                            <select name="receiver_id" required class="w-full p-2 border rounded" id="recipientSelect">
                                <option value="">Select contact</option>
                                <?php foreach ($contacts as $c): ?>
                                    <option value="<?php echo $c['id']; ?>"
                                        data-type="<?php echo $c['role']; ?>"
                                        data-display="<?php echo htmlspecialchars($c['display_name']); ?>"
                                        <?php echo ($selected_contact_id == $c['id']) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($c['display_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <input type="hidden" name="receiver_type" id="receiverTypeInput" value="<?php echo $selected_type; ?>">
                        </div>
                        
                        <!-- Attachment Preview Area - Only shows when file is selected -->
                        <div id="attachmentArea" class="attachment-area">
                            <div class="flex items-center justify-between mb-2">
                                <span class="text-sm text-gray-600">Attachment:</span>
                                <button type="button" onclick="removeAttachment()" class="text-red-500 hover:text-red-700">
                                    <i class="fas fa-times"></i>
                                </button>
                            </div>
                            <img id="filePreview" src="" alt="File preview" class="file-preview-image">
                            <div id="fileName" class="text-sm text-gray-600 mt-1"></div>
                        </div>
                        
                        <div>
                            <textarea name="message" placeholder="Write your message..." rows="3" class="w-full p-2 border rounded"></textarea>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-navy mb-2">Attachment (Optional)</label>
                            <div class="flex space-x-2">
                                <input type="file" name="attachment" id="attachmentInput" class="hidden" accept="image/*,.pdf,.doc,.docx,.txt,.zip,.mp4,.mp3">
                                <button type="button" id="attachButton" class="bg-gray-200 text-navy font-bold py-2 px-4 rounded hover:bg-gray-300 flex-1">
                                    <i class="fas fa-paperclip mr-2"></i>Attach File
                                </button>
                            </div>
                            <p class="text-xs text-gray-500 mt-1">Max file size: 5MB. Allowed: Images, PDF, DOC, Text, ZIP, MP4, MP3</p>
                        </div>
                        <button type="submit" class="w-full bg-gold text-navy font-bold py-2 rounded hover:bg-yellow-400">Send</button>
                    </form>

                    <hr class="my-6">

                    <h2 class="text-xl font-bold text-navy mb-4">Recent Conversations</h2>
                    <?php if (empty($conversations)): ?>
                        <p class="text-gray-600 text-sm">No conversations yet.</p>
                    <?php else: ?>
                        <div class="space-y-2 max-h-[300px] overflow-y-auto pr-1">
                            <?php foreach ($conversations as $conv): ?>
                                <?php
                                $contact_id = $conv['contact_id'];
                                $name = "Unknown";
                                $contact_type = 'unknown';
                                $display_name = "Unknown";

                                if ($contact_id == $teacher_id) continue;

                                // Check if it's a student
                                $stmt = $pdo->prepare("SELECT CONCAT(first_name, ' ', surname) AS full_name FROM students WHERE id = ?");
                                $stmt->execute([$contact_id]);
                                $user = $stmt->fetch();
                                if ($user) {
                                    $name = $user['full_name'];
                                    $contact_type = 'student';
                                    $display_name = $name . ' (Student)';
                                } else {
                                    // Check if it's a parent (in financiers table)
                                    $stmt = $pdo->prepare("
                                        SELECT f.id, s.financier_name, CONCAT(s.first_name, ' ', s.surname) as student_name 
                                        FROM financiers f
                                        JOIN students s ON f.student_id = s.id
                                        WHERE f.id = ?
                                    ");
                                    $stmt->execute([$contact_id]);
                                    $parent = $stmt->fetch();
                                    
                                    if ($parent) {
                                        $name = $parent['financier_name'];
                                        $contact_type = 'parent';
                                        $display_name = $name . ' (Parent of ' . $parent['student_name'] . ')';
                                    } else {
                                        // Check if it's a teacher/admin/content_developer
                                        $stmt = $pdo->prepare("SELECT CONCAT(first_name, ' ', last_name) AS full_name, role FROM users WHERE id = ?");
                                        $stmt->execute([$contact_id]);
                                        $user = $stmt->fetch();
                                        if ($user) {
                                            $name = $user['full_name'];
                                            $contact_type = $user['role'];
                                            $role_display = ucfirst(str_replace('_', ' ', $user['role']));
                                            $display_name = $name . ' (' . $role_display . ')';
                                        } else {
                                            $display_name = 'User No Longer Exists';
                                        }
                                    }
                                }
                                ?>
                                <a href="teacher-messages.php?to=<?php echo $contact_id; ?>&type=<?php echo $contact_type; ?>"
                                   class="block p-2 hover:bg-gray-100 rounded <?php echo ($selected_contact_id == $contact_id) ? 'bg-gold' : ''; ?>">
                                    <?php echo htmlspecialchars($display_name); ?>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Chat Area -->
                <div class="lg:col-span-3 bg-white rounded-xl shadow-lg p-6 dashboard-card">
                    <?php if ($selected_contact_id && $selected_contact_exists): ?>
                        <h2 class="text-xl font-bold text-navy mb-4">
                            Conversation with 
                            <?php
                            $name = "Unknown";
                            $type = "User";

                            // Check if it's a student
                            $stmt = $pdo->prepare("SELECT CONCAT(first_name, ' ', surname) AS full_name FROM students WHERE id = ?");
                            $stmt->execute([$selected_contact_id]);
                            $user = $stmt->fetch();
                            if ($user) {
                                $name = $user['full_name'];
                                $type = 'Student';
                            } else {
                                // Check if it's a parent (in financiers table)
                                $stmt = $pdo->prepare("
                                    SELECT f.id, s.financier_name, CONCAT(s.first_name, ' ', s.surname) as student_name 
                                    FROM financiers f
                                    JOIN students s ON f.student_id = s.id
                                    WHERE f.id = ?
                                ");
                                $stmt->execute([$selected_contact_id]);
                                $parent = $stmt->fetch();
                                
                                if ($parent) {
                                    $name = $parent['financier_name'];
                                    $type = 'Parent';
                                } else {
                                    // Check if it's a teacher/admin/content_developer
                                    $stmt = $pdo->prepare("SELECT CONCAT(first_name, ' ', last_name) AS full_name, role FROM users WHERE id = ?");
                                    $stmt->execute([$selected_contact_id]);
                                    $user = $stmt->fetch();
                                    if ($user) {
                                        $name = $user['full_name'];
                                        $type = ucfirst(str_replace('_', ' ', $user['role']));
                                    }
                                }
                            }
                            echo htmlspecialchars($name . ' (' . $type . ')');
                            ?>
                        </h2>
                        <div id="chatContainer" class="mb-4 p-4 border rounded max-h-[400px] overflow-y-auto">
                            <?php if (empty($messages)): ?>
                                <p class="text-gray-500">No messages yet.</p>
                            <?php else: ?>
                                <?php foreach ($messages as $msg): ?>
                                    <div class="message <?php echo ($msg['sender_id'] == $teacher_id) ? 'sent' : 'received'; ?>" id="message-<?php echo $msg['id']; ?>" data-message-id="<?php echo $msg['id']; ?>" data-sender-id="<?php echo $msg['sender_id']; ?>">
                                        <!-- Edit/Delete Actions for user's own messages -->
                                        <?php if ($msg['sender_id'] == $teacher_id): ?>
                                            <div class="message-actions">
                                                <button onclick="openEditModal(<?php echo $msg['id']; ?>, '<?php echo addslashes($msg['message']); ?>')" 
                                                        class="text-blue-600 hover:text-blue-800 text-sm mr-2" title="Edit">
                                                    <i class="fas fa-edit"></i>
                                                </button>
                                                <button onclick="deleteMessage(<?php echo $msg['id']; ?>)" 
                                                        class="text-red-600 hover:text-red-800 text-sm" title="Delete">
                                                    <i class="fas fa-trash"></i>
                                                </button>
                                            </div>
                                        <?php endif; ?>
                                        
                                        <div class="username"><?php echo htmlspecialchars($msg['sender_name']); ?>:</div>
                                        <div class="message-content">
                                            <?php echo nl2br(htmlspecialchars($msg['message'])); ?>
                                        </div>
                                        
                                        <!-- Attachment Display - Enhanced with visible previews -->
                                        <?php if (!empty($msg['file_name'])): ?>
                                            <div class="attachment-container">
                                                <?php
                                                $file_extension = pathinfo($msg['file_name'], PATHINFO_EXTENSION);
                                                $file_url = 'uploads/messages/' . $msg['file_path'];
                                                $image_extensions = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp'];
                                                
                                                if (in_array(strtolower($file_extension), $image_extensions)): ?>
                                                    <!-- Image files - display preview -->
                                                    <div class="mb-2">
                                                        <img src="<?php echo $file_url; ?>" alt="<?php echo htmlspecialchars($msg['file_name']); ?>" 
                                                             class="image-preview cursor-pointer" 
                                                             onclick="openImageModal('<?php echo $file_url; ?>', '<?php echo htmlspecialchars($msg['file_name']); ?>')">
                                                        <div class="text-xs text-gray-500 mt-1">
                                                            <i class="fas fa-image mr-1"></i><?php echo htmlspecialchars($msg['file_name']); ?>
                                                            <span class="ml-2">(<?php echo formatFileSize($msg['file_size']); ?>)</span>
                                                        </div>
                                                    </div>
                                                <?php elseif (in_array(strtolower($file_extension), ['mp4'])): ?>
                                                    <!-- Video files - display video player -->
                                                    <div class="mb-2">
                                                        <video controls class="video-preview">
                                                            <source src="<?php echo $file_url; ?>" type="video/mp4">
                                                            Your browser does not support the video tag.
                                                        </video>
                                                        <div class="text-xs text-gray-500 mt-1">
                                                            <i class="fas fa-video mr-1"></i><?php echo htmlspecialchars($msg['file_name']); ?>
                                                            <span class="ml-2">(<?php echo formatFileSize($msg['file_size']); ?>)</span>
                                                        </div>
                                                    </div>
                                                <?php elseif (in_array(strtolower($file_extension), ['mp3', 'wav'])): ?>
                                                    <!-- Audio files - display audio player -->
                                                    <div class="mb-2">
                                                        <audio controls class="audio-preview">
                                                            <source src="<?php echo $file_url; ?>" type="audio/mpeg">
                                                            Your browser does not support the audio tag.
                                                        </audio>
                                                        <div class="text-xs text-gray-500 mt-1">
                                                            <i class="fas fa-music mr-1"></i><?php echo htmlspecialchars($msg['file_name']); ?>
                                                            <span class="ml-2">(<?php echo formatFileSize($msg['file_size']); ?>)</span>
                                                        </div>
                                                    </div>
                                                <?php else: ?>
                                                    <!-- Other files - download link with icon -->
                                                    <a href="<?php echo $file_url; ?>" download="<?php echo htmlspecialchars($msg['file_name']); ?>" class="file-attachment">
                                                        <i class="fas fa-file-download"></i>
                                                        <?php echo htmlspecialchars($msg['file_name']); ?>
                                                        <span class="text-xs text-gray-500 ml-2">(<?php echo formatFileSize($msg['file_size']); ?>)</span>
                                                    </a>
                                                <?php endif; ?>
                                            </div>
                                        <?php endif; ?>
                                        
                                        <div class="time"><?php echo date('M d, H:i', strtotime($msg['created_at'])); ?></div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                        
                        <!-- Chat Input Form -->
                        <form method="POST" enctype="multipart/form-data" class="flex flex-col space-y-2">
                            <input type="hidden" name="send_message" value="1">
                            <input type="hidden" name="receiver_id" value="<?php echo $selected_contact_id; ?>">
                            <input type="hidden" name="receiver_type" value="<?php echo $selected_type; ?>">
                            <input type="hidden" name="selected_contact_id" value="<?php echo $selected_contact_id; ?>">
                            <input type="hidden" name="selected_type" value="<?php echo $selected_type; ?>">
                            
                            <!-- Attachment Preview Area for Chat - Only shows when file is selected -->
                            <div id="chatAttachmentArea" class="attachment-area">
                                <div class="flex items-center justify-between mb-2">
                                    <span class="text-sm text-gray-600">Attachment:</span>
                                    <button type="button" onclick="removeChatAttachment()" class="text-red-500 hover:text-red-700">
                                        <i class="fas fa-times"></i>
                                    </button>
                                </div>
                                <img id="chatFilePreview" src="" alt="File preview" class="file-preview-image">
                                <div id="chatFileName" class="text-sm text-gray-600 mt-1"></div>
                            </div>
                            
                            <div class="flex space-x-2">
                                <div class="flex-1 flex flex-col space-y-2">
                                    <textarea name="message" placeholder="Type a message..." class="flex-1 p-2 border rounded" rows="2"></textarea>
                                    <div class="flex space-x-2">
                                        <input type="file" name="attachment" id="chatAttachmentInput" class="hidden" accept="image/*,.pdf,.doc,.docx,.txt,.zip,.mp4,.mp3">
                                        <button type="button" id="chatAttachButton" class="bg-gray-200 text-navy font-bold py-2 px-4 rounded hover:bg-gray-300">
                                            <i class="fas fa-paperclip mr-2"></i>Attach
                                        </button>
                                    </div>
                                </div>
                                <button type="submit" class="bg-gold text-navy px-4 rounded hover:bg-yellow-400 self-end h-fit">Send</button>
                            </div>
                        </form>
                    <?php else: ?>
                        <div class="text-center py-12">
                            <i class="fas fa-comments text-gray-400 text-6xl mb-4"></i>
                            <h3 class="text-xl font-medium text-gray-600">Select a conversation</h3>
                            <p class="text-gray-500 mt-2">Choose a contact from the list to start messaging</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </main>
    </div>

    <!-- Edit Message Modal -->
    <div id="editModal" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center hidden z-50">
        <div class="bg-white p-6 rounded-lg w-full max-w-md">
            <h3 class="text-lg font-bold text-navy mb-4">Edit Message</h3>
            <form method="POST" id="editForm">
                <input type="hidden" name="edit_message" value="1">
                <input type="hidden" name="message_id" id="editMessageId">
                <input type="hidden" name="selected_contact_id" value="<?php echo $selected_contact_id; ?>">
                <input type="hidden" name="selected_type" value="<?php echo $selected_type; ?>">
                <textarea name="edited_message" id="editMessageText" rows="4" class="w-full p-2 border rounded mb-4"></textarea>
                <div class="flex justify-end space-x-2">
                    <button type="button" onclick="closeEditModal()" class="bg-gray-300 text-gray-700 px-4 py-2 rounded hover:bg-gray-400">Cancel</button>
                    <button type="submit" class="bg-gold text-navy font-bold px-4 py-2 rounded hover:bg-yellow-400">Update</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Image Preview Modal -->
    <div id="imageModal" class="fixed inset-0 bg-black bg-opacity-90 flex items-center justify-center hidden z-50">
        <div class="max-w-4xl max-h-full">
            <div class="flex justify-between items-center p-4">
                <h3 id="imageFileName" class="text-lg font-semibold text-white"></h3>
                <button onclick="closeImageModal()" class="text-white hover:text-gray-300">
                    <i class="fas fa-times text-2xl"></i>
                </button>
            </div>
            <div class="p-4 flex justify-center">
                <img id="modalImage" src="" alt="Image preview" class="max-w-full max-h-[80vh] object-contain">
            </div>
        </div>
    </div>

    <script>
        // Mobile sidebar toggle
        const menuButton = document.getElementById('menuButton');
        const closeSidebar = document.getElementById('closeSidebar');
        const sidebar = document.getElementById('sidebar');
        const overlay = document.getElementById('overlay');

        menuButton.addEventListener('click', () => {
            sidebar.classList.add('active');
            overlay.classList.add('active');
        });

        closeSidebar.addEventListener('click', () => {
            sidebar.classList.remove('active');
            overlay.classList.remove('active');
        });

        overlay.addEventListener('click', () => {
            sidebar.classList.remove('active');
            overlay.classList.remove('active');
        });

        // ========== FILE ATTACHMENT FUNCTIONALITY ==========
        const attachmentInput = document.getElementById('attachmentInput');
        const attachButton = document.getElementById('attachButton');
        const filePreview = document.getElementById('filePreview');
        const fileName = document.getElementById('fileName');
        const attachmentArea = document.getElementById('attachmentArea');

        // Chat attachment elements
        const chatAttachmentInput = document.getElementById('chatAttachmentInput');
        const chatAttachButton = document.getElementById('chatAttachButton');
        const chatFilePreview = document.getElementById('chatFilePreview');
        const chatFileName = document.getElementById('chatFileName');
        const chatAttachmentArea = document.getElementById('chatAttachmentArea');

        // File attachment handling for new message form
        if (attachButton && attachmentInput) {
            attachButton.addEventListener('click', () => {
                attachmentInput.click();
            });

            attachmentInput.addEventListener('change', function(e) {
                handleFileSelection(this.files[0], filePreview, fileName, attachmentArea);
            });
        }

        // File attachment handling for chat form
        if (chatAttachButton && chatAttachmentInput) {
            chatAttachButton.addEventListener('click', () => {
                chatAttachmentInput.click();
            });

            chatAttachmentInput.addEventListener('change', function(e) {
                handleFileSelection(this.files[0], chatFilePreview, chatFileName, chatAttachmentArea);
            });
        }

        function handleFileSelection(file, previewElement, nameElement, areaElement) {
            if (file) {
                const validTypes = ['image/jpeg', 'image/jpg', 'image/png', 'image/gif', 'image/webp', 'application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'text/plain', 'application/zip', 'video/mp4', 'audio/mpeg', 'audio/wav'];
                const maxSize = 5 * 1024 * 1024; // 5MB

                if (!validTypes.includes(file.type)) {
                    alert('Please select a valid file type (images, PDF, Word, text, ZIP, MP4, MP3).');
                    return;
                }

                if (file.size > maxSize) {
                    alert('File size must be less than 5MB.');
                    return;
                }

                // Show file preview for images
                if (file.type.startsWith('image/')) {
                    const reader = new FileReader();
                    reader.onload = function(e) {
                        previewElement.src = e.target.result;
                        previewElement.style.display = 'block';
                    }
                    reader.readAsDataURL(file);
                } else {
                    previewElement.style.display = 'none';
                }

                nameElement.textContent = file.name;
                areaElement.style.display = 'block';
            }
        }

        function removeAttachment() {
            attachmentInput.value = '';
            filePreview.style.display = 'none';
            fileName.textContent = '';
            attachmentArea.style.display = 'none';
        }

        function removeChatAttachment() {
            chatAttachmentInput.value = '';
            chatFilePreview.style.display = 'none';
            chatFileName.textContent = '';
            chatAttachmentArea.style.display = 'none';
        }

        // ========== MESSAGE EDIT/DELETE FUNCTIONS ==========
        function openEditModal(messageId, currentMessage) {
            document.getElementById('editMessageId').value = messageId;
            document.getElementById('editMessageText').value = currentMessage;
            document.getElementById('editModal').classList.remove('hidden');
        }

        function closeEditModal() {
            document.getElementById('editModal').classList.add('hidden');
        }

        function deleteMessage(messageId) {
            if (confirm('Are you sure you want to delete this message?')) {
                const form = document.createElement('form');
                form.method = 'POST';
                form.style.display = 'none';
                
                const messageIdInput = document.createElement('input');
                messageIdInput.name = 'message_id';
                messageIdInput.value = messageId;
                form.appendChild(messageIdInput);
                
                const deleteInput = document.createElement('input');
                deleteInput.name = 'delete_message';
                deleteInput.value = '1';
                form.appendChild(deleteInput);

                // Add current conversation data
                const contactIdInput = document.createElement('input');
                contactIdInput.name = 'selected_contact_id';
                contactIdInput.value = '<?php echo $selected_contact_id; ?>';
                form.appendChild(contactIdInput);

                const typeInput = document.createElement('input');
                typeInput.name = 'selected_type';
                typeInput.value = '<?php echo $selected_type; ?>';
                form.appendChild(typeInput);
                
                document.body.appendChild(form);
                form.submit();
            }
        }

        // ========== IMAGE PREVIEW MODAL ==========
        function openImageModal(imageUrl, fileName) {
            document.getElementById('imageFileName').textContent = fileName;
            document.getElementById('modalImage').src = imageUrl;
            document.getElementById('imageModal').classList.remove('hidden');
        }

        function closeImageModal() {
            document.getElementById('imageModal').classList.add('hidden');
        }

        // Close modal when clicking outside the image
        document.getElementById('imageModal').addEventListener('click', function(e) {
            if (e.target.id === 'imageModal') {
                closeImageModal();
            }
        });

        // ========== RECIPIENT SEARCH ==========
        const searchInput = document.getElementById('searchRecipient');
        const recipientSelect = document.getElementById('recipientSelect');
        const receiverTypeInput = document.getElementById('receiverTypeInput');
        const suggestionsDiv = document.getElementById('searchSuggestions');

        if (searchInput) {
            searchInput.addEventListener('input', function() {
                const searchTerm = this.value.toLowerCase();
                const options = recipientSelect.options;
                suggestionsDiv.innerHTML = '';
                
                if (searchTerm.length > 0) {
                    for (let i = 0; i < options.length; i++) {
                        if (options[i].value && options[i].text.toLowerCase().includes(searchTerm)) {
                            const div = document.createElement('div');
                            div.className = 'search-suggestion-item';
                            div.textContent = options[i].text;
                            div.onclick = function() {
                                recipientSelect.value = options[i].value;
                                receiverTypeInput.value = options[i].getAttribute('data-type');
                                searchInput.value = options[i].getAttribute('data-display');
                                suggestionsDiv.style.display = 'none';
                            };
                            suggestionsDiv.appendChild(div);
                        }
                    }
                    suggestionsDiv.style.display = suggestionsDiv.children.length > 0 ? 'block' : 'none';
                } else {
                    suggestionsDiv.style.display = 'none';
                }
            });

            // Hide suggestions when clicking outside
            document.addEventListener('click', function(e) {
                if (!searchInput.contains(e.target) && !suggestionsDiv.contains(e.target)) {
                    suggestionsDiv.style.display = 'none';
                }
            });
        }

        // Set receiver type when recipient is selected
        if (recipientSelect) {
            recipientSelect.addEventListener('change', function() {
                const selectedOption = this.options[this.selectedIndex];
                if (selectedOption.value) {
                    receiverTypeInput.value = selectedOption.getAttribute('data-type');
                    searchInput.value = selectedOption.getAttribute('data-display');
                } else {
                    receiverTypeInput.value = '';
                    searchInput.value = '';
                }
            });
        }

        // Auto-scroll to bottom of chat
        const chatContainer = document.getElementById('chatContainer');
        if (chatContainer) {
            chatContainer.scrollTop = chatContainer.scrollHeight;
        }

        // Function to mark messages as read when conversation is viewed
        function markMessagesAsRead(contactId) {
            if (!contactId) return;
            
            fetch('mark_messages_read.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body: 'sender_id=' + contactId + '&teacher_id=<?php echo $teacher_id; ?>'
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    updateMessageBadge();
                }
            })
            .catch(error => {
                console.error('Error marking messages as read:', error);
            });
        }

        // Initialize - ensure attachment areas are hidden on page load
        document.addEventListener('DOMContentLoaded', function() {
            document.getElementById('attachmentArea').style.display = 'none';
            document.getElementById('chatAttachmentArea').style.display = 'none';
            
            // Auto-select the recipient if coming from my-students.php
            const urlParams = new URLSearchParams(window.location.search);
            const toParam = urlParams.get('to');
            
            if (toParam) {
                // The recipient should already be selected via PHP, but ensure the search input is populated
                const selectedOption = recipientSelect.querySelector(`option[value="${toParam}"]`);
                if (selectedOption) {
                    searchInput.value = selectedOption.getAttribute('data-display');
                }
                // Mark messages as read for this conversation
                markMessagesAsRead(toParam);
            }
            
            // Update message badge after messages are marked as read
            updateMessageBadge();
            
            // Also mark as read when clicking on conversation links
            document.querySelectorAll('a[href*="teacher-messages.php?to="]').forEach(link => {
                link.addEventListener('click', function(e) {
                    const href = this.getAttribute('href');
                    const match = href.match(/to=(\d+)/);
                    if (match && match[1]) {
                        markMessagesAsRead(match[1]);
                    }
                });
            });
        });

        // Function to update message badge count
        function updateMessageBadge() {
            fetch('teacher_get_notifications.php')
                .then(response => response.json())
                .then(data => {
                    const messagesCount = data.counts?.messages || 0;
                    
                    const messagesBadge = document.getElementById('messagesBadge');
                    if (messagesCount > 0) {
                        if (!messagesBadge) {
                            const messagesLink = document.querySelector('a[href="teacher-messages.php"]');
                            const badge = document.createElement('span');
                            badge.id = 'messagesBadge';
                            badge.className = 'ml-auto bg-gold text-navy text-xs px-2 py-1 rounded-full animate-pulse-slow';
                            messagesLink.appendChild(badge);
                        }
                        document.getElementById('messagesBadge').textContent = messagesCount;
                    } else if (messagesBadge) {
                        messagesBadge.remove();
                    }
                })
                .catch(error => {
                    console.error('Error updating message badge:', error);
                });
        }

        // Auto-refresh message badge every 30 seconds
        setInterval(updateMessageBadge, 30000);
    </script>
</body>
</html>