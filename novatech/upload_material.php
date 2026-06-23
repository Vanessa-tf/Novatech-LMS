<?php
// api/upload_material.php - Study Material Upload with Notifications

include(__DIR__ . "/includes/db.php");
include(__DIR__ . "/includes/functions.php");

session_start();

// Ensure only logged-in content developers can upload
if (!isset($_SESSION['user_id']) || $_SESSION['user_type'] !== 'content_developer') {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Access denied. Content developer role required.']);
    exit;
}

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

try {
    // Validate required fields
    $requiredFields = ['title', 'course_id', 'category', 'description'];
    foreach ($requiredFields as $field) {
        if (empty($_POST[$field])) {
            throw new Exception("Field '{$field}' is required");
        }
    }
    
    // Validate file upload
    if (!isset($_FILES['material_file']) || $_FILES['material_file']['error'] !== UPLOAD_ERR_OK) {
        throw new Exception('File upload failed');
    }
    
    // Validate file type and size
    $allowedTypes = ['pdf', 'doc', 'docx', 'ppt', 'pptx', 'xls', 'xlsx', 'txt', 'zip'];
    $maxSize = 50 * 1024 * 1024; // 50MB
    
    $fileInfo = pathinfo($_FILES['material_file']['name']);
    $fileExtension = strtolower($fileInfo['extension'] ?? '');
    
    if (!in_array($fileExtension, $allowedTypes)) {
        throw new Exception('Invalid file type. Allowed: PDF, DOC, DOCX, PPT, PPTX, XLS, XLSX, TXT, ZIP');
    }
    
    if ($_FILES['material_file']['size'] > $maxSize) {
        throw new Exception('File too large. Maximum size: 50MB');
    }
    
    // Create upload directory if it doesn't exist
    $uploadDir = '../uploads/study_materials/';
    if (!file_exists($uploadDir)) {
        mkdir($uploadDir, 0777, true);
    }
    
    // Generate unique filename
    $fileName = uniqid() . '_' . time() . '.' . $fileExtension;
    $filePath = $uploadDir . $fileName;
    
    // Move uploaded file
    if (!move_uploaded_file($_FILES['material_file']['tmp_name'], $filePath)) {
        throw new Exception('Failed to save uploaded file');
    }
    
    // Get content developer ID
    $stmt = $db->prepare("
        SELECT content_developer_id 
        FROM content_developer 
        WHERE user_id = ?
    ");
    $stmt->execute([$_SESSION['user_id']]);
    $contentDeveloper = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$contentDeveloper) {
        throw new Exception('Content developer profile not found');
    }
    
    $contentDeveloperId = $contentDeveloper['content_developer_id'];
    
    // Insert study material into database
    $stmt = $db->prepare("
        INSERT INTO study_materials 
        (title, course_id, category, description, file_path, file_type, file_size, content_developer_id, uploaded_at) 
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
    ");
    
    $stmt->execute([
        $_POST['title'],
        $_POST['course_id'],
        $_POST['category'],
        $_POST['description'],
        $fileName,
        $fileExtension,
        $_FILES['material_file']['size'],
        $contentDeveloperId
    ]);
    
    $materialId = $db->lastInsertId();
    
    // Send notification to all admins
    $notificationHelper = new NotificationHelper($db);
    $notificationHelper->notifyAdminContentUpload(
        $contentDeveloperId,
        'study_material',
        $materialId,
        $_POST['title']
    );
    
    echo json_encode([
        'success' => true,
        'message' => 'Study material uploaded successfully',
        'material_id' => $materialId
    ]);
    
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
?>