<?php
// parent-messages.php - One-on-one messaging for parents
session_start();
include(__DIR__ . "/includes/db.php");
include(__DIR__ . "/includes/functions.php");

// Check if user is logged in and has 'parent' role
check_session();
if ($_SESSION['role'] !== 'parent') {
    header("Location: login.php");
    exit;
}

date_default_timezone_set('UTC');

// Get parent details
$parent_id = $_SESSION['user_id'];
$parent_name = "Parent";
$initials = "P";
$parent_role = "Parent Portal";

// Initialize variables to avoid undefined warnings
$selected_contact_id = 0;
$selected_type = '';
$errors = [];
$success = '';

try {
    // Get parent name and relationship from students table via financiers
    $stmt = $pdo->prepare("
        SELECT 
            COALESCE(s.financier_name, CONCAT('Parent of ', s.first_name, ' ', s.surname)) AS full_name,
            CASE 
                WHEN s.financier_relationship IS NOT NULL AND s.financier_relationship != '' THEN s.financier_relationship
                ELSE 'Parent'
            END AS relationship,
            s.first_name AS student_first_name,
            s.surname AS student_surname
        FROM financiers f
        INNER JOIN students s ON f.student_id = s.id
        WHERE f.id = :parent_id
    ");
    $stmt->execute(['parent_id' => $parent_id]);
    $parent = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($parent) {
        $parent_name = $parent['full_name'];
        $parent_role = $parent['relationship'];
        $initials = strtoupper(substr($parent_name, 0, 1));
        
        // Store student info for later use
        $student_first_name = $parent['student_first_name'];
        $student_surname = $parent['student_surname'];
    }

    // Get student(s) for this parent
    $stmt = $pdo->prepare("
        SELECT s.id, CONCAT(s.first_name, ' ', s.surname) AS full_name, 'student' as role
        FROM students s
        INNER JOIN financiers f ON s.id = f.student_id
        WHERE f.id = :parent_id
        ORDER BY s.first_name, s.surname
    ");
    $stmt->execute(['parent_id' => $parent_id]);
    $students = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get teachers of the student(s) - only teachers assigned to this parent's student via student_teacher_assignments
    $stmt = $pdo->prepare("
        SELECT DISTINCT u.id, CONCAT(u.first_name, ' ', u.last_name) AS full_name, 'teacher' as role
        FROM users u
        INNER JOIN student_teacher_assignments sta ON u.id = sta.teacher_id
        INNER JOIN financiers f ON sta.student_id = f.student_id
        WHERE f.id = :parent_id AND u.role = 'teacher'
        ORDER BY u.first_name, u.last_name
    ");
    $stmt->execute(['parent_id' => $parent_id]);
    $teachers = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get admins
    $stmt = $pdo->prepare("
        SELECT id, CONCAT(first_name, ' ', last_name) AS full_name, role
        FROM users 
        WHERE role = 'admin'
        ORDER BY first_name, last_name
    ");
    $stmt->execute();
    $admins = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Combine all contacts
    $contacts = array_merge($students, $teachers, $admins);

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

        if (!$receiver_id || !in_array($receiver_type, ['student', 'teacher', 'admin'])) {
            $errors[] = "Invalid recipient.";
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
                $stmt->execute([-$parent_id, $receiver_id, $message]);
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
                    header("Location: parent-messages.php?to=$receiver_id&type=$receiver_type&success=1");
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
                $stmt->execute([$message_id, -$parent_id]);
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
                        header("Location: parent-messages.php?to=$current_contact_id&type=$current_type&success=1");
                        exit;
                    } else {
                        header("Location: parent-messages.php?success=1");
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
                $stmt->execute([$message_id, -$parent_id]);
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
                        header("Location: parent-messages.php?to=$current_contact_id&type=$current_type&success=1");
                        exit;
                    } else {
                        header("Location: parent-messages.php?success=1");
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

// Fetch conversations (recent unique recipients)
$conversations = [];
try {
    $stmt = $pdo->prepare("
        SELECT DISTINCT 
            CASE 
                WHEN sender_id = ? THEN receiver_id
                ELSE sender_id
            END as contact_id,
            MAX(created_at) as last_active
        FROM direct_messages
        WHERE sender_id = ? OR receiver_id = ?
        GROUP BY contact_id
        ORDER BY last_active DESC
        LIMIT 50
    ");
    $stmt->execute([-$parent_id, -$parent_id, -$parent_id]);
    $conversations = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error loading conversations: " . $e->getMessage());
}

// Load messages for selected conversation
$messages = [];
$selected_contact_id = isset($_GET['to']) ? (int)$_GET['to'] : 0;
$selected_type = $_GET['type'] ?? '';

if ($selected_contact_id) {
    try {
        $stmt = $pdo->prepare("
            SELECT dm.*, 
                CASE 
                    WHEN u.id IS NOT NULL THEN CONCAT(u.first_name, ' ', u.last_name)
                    WHEN s.id IS NOT NULL THEN CONCAT(s.first_name, ' ', s.surname)
                    WHEN f.id IS NOT NULL THEN COALESCE(s_parent.financier_name, CONCAT('Parent of ', s_parent.first_name, ' ', s_parent.surname))
                    ELSE 'Unknown'
                END as sender_name,
                CASE 
                    WHEN u.id IS NOT NULL THEN 'teacher'
                    WHEN s.id IS NOT NULL THEN 'student'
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
            LEFT JOIN financiers f ON dm.sender_id = -f.id  -- Negative ID for parents
            LEFT JOIN students s_parent ON f.student_id = s_parent.id
            LEFT JOIN message_uploads mu ON dm.id = mu.message_id
            WHERE (dm.sender_id = ? AND dm.receiver_id = ?) OR (dm.sender_id = ? AND dm.receiver_id = ?)
            ORDER BY dm.created_at ASC
        ");
        $stmt->execute([-$parent_id, $selected_contact_id, $selected_contact_id, -$parent_id]);
        $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Mark messages as read
        if (!empty($messages)) {
            $stmt = $pdo->prepare("
                UPDATE direct_messages
                SET is_read = 1
                WHERE receiver_id = ? AND sender_id = ?
            ");
            $stmt->execute([-$parent_id, $selected_contact_id]);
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
    <title>Parent Messages - NovaTech FET College</title>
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
                        <h3 class="font-semibold"><?php echo htmlspecialchars($parent_name); ?></h3>
                        <p class="text-gold text-sm"><?php echo htmlspecialchars($parent_role); ?></p>
                    </div>
                </div>
            </div>
            <nav class="space-y-2">
                <a href="parent_dashboard.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'parent-dashboard.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-home mr-3"></i><span>Dashboard</span>
				</a>
                <a href="child-progress.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'child-progress.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-chart-line mr-3"></i><span>Child's Progress</span>
                </a>
                <a href="child-courses.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'child-courses.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-book-open mr-3"></i><span>Enrolled Subjects</span>
                </a>
                <a href="child-timetable.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'child-timetable.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-calendar-alt mr-3"></i><span>Class Timetable</span>
                </a>
                <a href="exam-results.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'exam-results.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-clipboard-check mr-3"></i><span>Exam Results</span>
                </a>
				<a href="parent-messages.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'parent-messages.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-envelope mr-3"></i><span>Messages</span>
                </a>
                <a href="parent_log_case.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'attendance.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-user-check mr-3"></i><span>Log Cases</span>
                </a>
                
                <a href="package-info.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'package-info.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-box mr-3"></i><span>Package Details</span>
                </a>
                <a href="parent_settings.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'parent-settings.php' ? 'border-b-2 border-gold' : ''; ?>">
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
                    <h1 class="text-xl font-bold text-navy">Parent Messages</h1>
                    <div class="hidden md:flex items-center">
                        <div class="w-8 h-8 bg-gold rounded-full flex items-center justify-center mr-2">
                            <span class="text-navy font-bold text-sm"><?php echo $initials; ?></span>
                        </div>
                        <span class="text-navy font-medium"><?php echo htmlspecialchars($parent_name); ?></span>
                    </div>
                </div>
            </div>
        </header>

        <main class="container mx-auto px-6 py-8">
            <div class="grid grid-cols-1 lg:grid-cols-4 gap-6">
                <!-- New Message + Conversations -->
                <div class="lg:col-span-1 bg-white rounded-xl shadow-lg p-6 dashboard-card">
                    <h2 class="text-xl font-bold text-navy mb-4">New Message</h2>

                    <?php if (!empty($errors)): ?>
                        <div class="bg-red-100 text-red-700 p-3 rounded mb-4">
                            <?php foreach ($errors as $err): ?>
                                <div><?php echo htmlspecialchars($err); ?></div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <?php if ($success): ?>
                        <div class="bg-green-100 text-green-700 p-3 rounded mb-4">
                            <?php echo htmlspecialchars($success); ?>
                        </div>
                    <?php endif; ?>

                    <form method="POST" enctype="multipart/form-data" class="space-y-3" id="messageForm">
                        <input type="hidden" name="send_message" value="1">
                        <div class="relative">
                            <label class="block text-sm font-medium text-navy">Search Contact</label>
                            <input type="text" id="searchRecipient" placeholder="Type to search..." class="w-full p-2 border rounded mt-1">
                            <div id="searchSuggestions" class="search-suggestions"></div>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-navy">To</label>
                            <select name="receiver_id" required class="w-full p-2 border rounded" id="recipientSelect">
                                <option value="">Select contact</option>
                                <?php foreach ($contacts as $c): ?>
                                    <option value="<?php echo $c['id']; ?>"
                                        data-type="<?php echo $c['role']; ?>"
                                        data-display="<?php echo htmlspecialchars($c['full_name'] . ' (' . ucfirst($c['role']) . ')'); ?>"
                                        <?php echo ($selected_contact_id == $c['id']) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($c['full_name'] . ' (' . ucfirst($c['role']) . ')'); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <input type="hidden" name="receiver_type" id="receiverTypeInput">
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

                                if ($contact_id == -$parent_id) continue;

                                // Student (positive ID)
                                if ($contact_id > 0) {
                                    // Check if student
                                    $stmt = $pdo->prepare("SELECT CONCAT(first_name, ' ', surname) AS full_name FROM students WHERE id = ?");
                                    $stmt->execute([$contact_id]);
                                    $user = $stmt->fetch();
                                    if ($user) {
                                        $name = $user['full_name'];
                                        $contact_type = 'student';
                                    } else {
                                        // Check if teacher/admin
                                        $stmt = $pdo->prepare("SELECT CONCAT(first_name, ' ', last_name) AS full_name, role FROM users WHERE id = ?");
                                        $stmt->execute([$contact_id]);
                                        $user = $stmt->fetch();
                                        if ($user) {
                                            $name = $user['full_name'];
                                            $contact_type = $user['role'];
                                        }
                                    }
                                } else {
                                    // Parent (negative ID)
                                    $parent_id_other = abs($contact_id);
                                    $stmt = $pdo->prepare("
                                        SELECT COALESCE(s.financier_name, CONCAT('Parent of ', s.first_name, ' ', s.surname)) AS full_name
                                        FROM financiers f
                                        INNER JOIN students s ON f.student_id = s.id
                                        WHERE f.id = ?
                                    ");
                                    $stmt->execute([$parent_id_other]);
                                    $parent = $stmt->fetch();
                                    if ($parent) {
                                        $name = $parent['full_name'];
                                        $contact_type = 'parent';
                                    }
                                }
                                ?>
                                <a href="parent-messages.php?to=<?php echo $contact_id; ?>&type=<?php echo $contact_type; ?>"
                                   class="block p-2 hover:bg-gray-100 rounded <?php echo ($selected_contact_id == $contact_id) ? 'bg-gold' : ''; ?>">
                                    <?php echo htmlspecialchars($name . ' (' . ucfirst($contact_type) . ')'); ?>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Chat Area -->
                <div class="lg:col-span-3 bg-white rounded-xl shadow-lg p-6 dashboard-card">
                    <?php if ($selected_contact_id): ?>
                        <h2 class="text-xl font-bold text-navy mb-4">
                            Conversation with 
                            <?php
                            $name = "Unknown";
                            $type = "User";

                            if ($selected_contact_id > 0) {
                                // Student or staff
                                $stmt = $pdo->prepare("SELECT CONCAT(first_name, ' ', surname) AS full_name FROM students WHERE id = ?");
                                $stmt->execute([$selected_contact_id]);
                                $user = $stmt->fetch();
                                if ($user) {
                                    $name = $user['full_name'];
                                    $type = 'Student';
                                } else {
                                    $stmt = $pdo->prepare("SELECT CONCAT(first_name, ' ', last_name) AS full_name, role FROM users WHERE id = ?");
                                    $stmt->execute([$selected_contact_id]);
                                    $user = $stmt->fetch();
                                    if ($user) {
                                        $name = $user['full_name'];
                                        $type = ucfirst($user['role']);
                                    }
                                }
                            } else {
                                // Parent
                                $parent_id_other = abs($selected_contact_id);
                                $stmt = $pdo->prepare("
                                    SELECT COALESCE(s.financier_name, CONCAT('Parent of ', s.first_name, ' ', s.surname)) AS full_name
                                    FROM financiers f
                                    INNER JOIN students s ON f.student_id = s.id
                                    WHERE f.id = ?
                                ");
                                $stmt->execute([$parent_id_other]);
                                $parent = $stmt->fetch();
                                if ($parent) {
                                    $name = $parent['full_name'];
                                    $type = 'Parent';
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
                                    <div class="message <?php echo ($msg['sender_id'] == -$parent_id) ? 'sent' : 'received'; ?>" id="message-<?php echo $msg['id']; ?>" data-message-id="<?php echo $msg['id']; ?>" data-sender-id="<?php echo $msg['sender_id']; ?>">
                                        <!-- Edit/Delete Actions for user's own messages -->
                                        <?php if ($msg['sender_id'] == -$parent_id): ?>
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

        // Initialize - ensure attachment areas are hidden on page load
        document.addEventListener('DOMContentLoaded', function() {
            document.getElementById('attachmentArea').style.display = 'none';
            document.getElementById('chatAttachmentArea').style.display = 'none';
        });
    </script>
</body>
</html>