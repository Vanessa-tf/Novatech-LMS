<?php
// api/admin/manage_content.php - Admin content management with notifications

require_once '../../includes/config.php';
require_once '../../includes/NotificationHelper.php';

session_start();

// Ensure only admins can access
if (!isset($_SESSION['user_id']) || $_SESSION['user_type'] !== 'admin') {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Admin access required']);
    exit;
}

header('Content-Type: application/json');

$notificationHelper = new NotificationHelper($db);
$action = $_GET['action'] ?? '';

try {
    switch ($action) {
        case 'edit_material':
            editStudyMaterial();
            break;
        case 'delete_material':
            deleteStudyMaterial();
            break;
        case 'add_material':
            addStudyMaterial();
            break;
        case 'edit_mock_exam':
            editMockExam();
            break;
        case 'delete_mock_exam':
            deleteMockExam();
            break;
        case 'edit_past_paper':
            editPastPaper();
            break;
        case 'delete_past_paper':
            deletePastPaper();
            break;
        case 'edit_live_lesson':
            editLiveLesson();
            break;
        case 'delete_live_lesson':
            deleteLiveLesson();
            break;
        default:
            throw new Exception('Invalid action');
    }
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

// Edit Study Material
function editStudyMaterial() {
    global $db, $notificationHelper;
    
    $materialId = $_POST['material_id'] ?? null;
    if (!$materialId) throw new Exception('Material ID required');
    
    // Get current material info
    $stmt = $db->prepare("
        SELECT sm.*, sm.title as current_title, sm.content_developer_id
        FROM study_materials sm
        WHERE sm.material_id = ?
    ");
    $stmt->execute([$materialId]);
    $material = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$material) throw new Exception('Material not found');
    
    // Update material
    $stmt = $db->prepare("
        UPDATE study_materials 
        SET title = ?, 
            description = ?,
            category = ?,
            course_id = ?
        WHERE material_id = ?
    ");
    
    $stmt->execute([
        $_POST['title'] ?? $material['title'],
        $_POST['description'] ?? $material['description'],
        $_POST['category'] ?? $material['category'],
        $_POST['course_id'] ?? $material['course_id'],
        $materialId
    ]);
    
    // Notify content developer
    $notificationHelper->notifyContentDeveloperEdit(
        $material['content_developer_id'],
        $_SESSION['user_id'],
        'study_material',
        $materialId,
        $_POST['title'] ?? $material['title']
    );
    
    echo json_encode([
        'success' => true,
        'message' => 'Study material updated successfully'
    ]);
}

// Delete Study Material
function deleteStudyMaterial() {
    global $db, $notificationHelper;
    
    $materialId = $_POST['material_id'] ?? null;
    if (!$materialId) throw new Exception('Material ID required');
    
    // Get material info before deletion
    $stmt = $db->prepare("
        SELECT title, content_developer_id, file_path
        FROM study_materials
        WHERE material_id = ?
    ");
    $stmt->execute([$materialId]);
    $material = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$material) throw new Exception('Material not found');
    
    // Delete file
    $filePath = '../../uploads/study_materials/' . $material['file_path'];
    if (file_exists($filePath)) {
        unlink($filePath);
    }
    
    // Delete from database
    $stmt = $db->prepare("DELETE FROM study_materials WHERE material_id = ?");
    $stmt->execute([$materialId]);
    
    // Notify content developer
    $notificationHelper->notifyContentDeveloperDelete(
        $material['content_developer_id'],
        $_SESSION['user_id'],
        'study_material',
        $material['title']
    );
    
    echo json_encode([
        'success' => true,
        'message' => 'Study material deleted successfully'
    ]);
}

// Add Study Material on behalf of Content Developer
function addStudyMaterial() {
    global $db, $notificationHelper;
    
    $contentDeveloperId = $_POST['content_developer_id'] ?? null;
    if (!$contentDeveloperId) throw new Exception('Content Developer ID required');
    
    // Validate file upload
    if (!isset($_FILES['material_file']) || $_FILES['material_file']['error'] !== UPLOAD_ERR_OK) {
        throw new Exception('File upload failed');
    }
    
    // File validation
    $allowedTypes = ['pdf', 'doc', 'docx', 'ppt', 'pptx', 'xls', 'xlsx'];
    $fileInfo = pathinfo($_FILES['material_file']['name']);
    $fileExtension = strtolower($fileInfo['extension'] ?? '');
    
    if (!in_array($fileExtension, $allowedTypes)) {
        throw new Exception('Invalid file type');
    }
    
    // Upload file
    $uploadDir = '../../uploads/study_materials/';
    if (!file_exists($uploadDir)) mkdir($uploadDir, 0777, true);
    
    $fileName = uniqid() . '_' . time() . '.' . $fileExtension;
    $filePath = $uploadDir . $fileName;
    
    if (!move_uploaded_file($_FILES['material_file']['tmp_name'], $filePath)) {
        throw new Exception('Failed to save file');
    }
    
    // Insert material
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
    
    // Notify content developer
    $notificationHelper->notifyContentDeveloperAdd(
        $contentDeveloperId,
        $_SESSION['user_id'],
        'study_material',
        $materialId,
        $_POST['title']
    );
    
    echo json_encode([
        'success' => true,
        'message' => 'Study material added successfully',
        'material_id' => $materialId
    ]);
}

// Similar functions for Mock Exams
function editMockExam() {
    global $db, $notificationHelper;
    
    $examId = $_POST['exam_id'] ?? null;
    if (!$examId) throw new Exception('Exam ID required');
    
    $stmt = $db->prepare("SELECT title, content_developer_id FROM mock_exams WHERE exam_id = ?");
    $stmt->execute([$examId]);
    $exam = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$exam) throw new Exception('Mock exam not found');
    
    $stmt = $db->prepare("
        UPDATE mock_exams 
        SET title = ?, description = ?, course_id = ?
        WHERE exam_id = ?
    ");
    
    $stmt->execute([
        $_POST['title'] ?? $exam['title'],
        $_POST['description'],
        $_POST['course_id'],
        $examId
    ]);
    
    $notificationHelper->notifyContentDeveloperEdit(
        $exam['content_developer_id'],
        $_SESSION['user_id'],
        'mock_exam',
        $examId,
        $_POST['title'] ?? $exam['title']
    );
    
    echo json_encode(['success' => true, 'message' => 'Mock exam updated']);
}

function deleteMockExam() {
    global $db, $notificationHelper;
    
    $examId = $_POST['exam_id'] ?? null;
    if (!$examId) throw new Exception('Exam ID required');
    
    $stmt = $db->prepare("SELECT title, content_developer_id FROM mock_exams WHERE exam_id = ?");
    $stmt->execute([$examId]);
    $exam = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$exam) throw new Exception('Mock exam not found');
    
    $stmt = $db->prepare("DELETE FROM mock_exams WHERE exam_id = ?");
    $stmt->execute([$examId]);
    
    $notificationHelper->notifyContentDeveloperDelete(
        $exam['content_developer_id'],
        $_SESSION['user_id'],
        'mock_exam',
        $exam['title']
    );
    
    echo json_encode(['success' => true, 'message' => 'Mock exam deleted']);
}

// Similar functions for Past Papers
function editPastPaper() {
    global $db, $notificationHelper;
    
    $paperId = $_POST['paper_id'] ?? null;
    if (!$paperId) throw new Exception('Paper ID required');
    
    $stmt = $db->prepare("SELECT title, content_developer_id FROM past_papers WHERE paper_id = ?");
    $stmt->execute([$paperId]);
    $paper = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$paper) throw new Exception('Past paper not found');
    
    $stmt = $db->prepare("
        UPDATE past_papers 
        SET title = ?, year = ?, course_id = ?
        WHERE paper_id = ?
    ");
    
    $stmt->execute([
        $_POST['title'] ?? $paper['title'],
        $_POST['year'],
        $_POST['course_id'],
        $paperId
    ]);
    
    $notificationHelper->notifyContentDeveloperEdit(
        $paper['content_developer_id'],
        $_SESSION['user_id'],
        'past_paper',
        $paperId,
        $_POST['title'] ?? $paper['title']
    );
    
    echo json_encode(['success' => true, 'message' => 'Past paper updated']);
}

function deletePastPaper() {
    global $db, $notificationHelper;
    
    $paperId = $_POST['paper_id'] ?? null;
    if (!$paperId) throw new Exception('Paper ID required');
    
    $stmt = $db->prepare("SELECT title, content_developer_id FROM past_papers WHERE paper_id = ?");
    $stmt->execute([$paperId]);
    $paper = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$paper) throw new Exception('Past paper not found');
    
    $stmt = $db->prepare("DELETE FROM past_papers WHERE paper_id = ?");
    $stmt->execute([$paperId]);
    
    $notificationHelper->notifyContentDeveloperDelete(
        $paper['content_developer_id'],
        $_SESSION['user_id'],
        'past_paper',
        $paper['title']
    );
    
    echo json_encode(['success' => true, 'message' => 'Past paper deleted']);
}

// Similar functions for Live Lessons
function editLiveLesson() {
    global $db, $notificationHelper;
    
    $lessonId = $_POST['lesson_id'] ?? null;
    if (!$lessonId) throw new Exception('Lesson ID required');
    
    $stmt = $db->prepare("SELECT title, content_developer_id FROM live_lessons WHERE lesson_id = ?");
    $stmt->execute([$lessonId]);
    $lesson = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$lesson) throw new Exception('Live lesson not found');
    
    $stmt = $db->prepare("
        UPDATE live_lessons 
        SET title = ?, description = ?, scheduled_at = ?, course_id = ?
        WHERE lesson_id = ?
    ");
    
    $stmt->execute([
        $_POST['title'] ?? $lesson['title'],
        $_POST['description'],
        $_POST['scheduled_at'],
        $_POST['course_id'],
        $lessonId
    ]);
    
    $notificationHelper->notifyContentDeveloperEdit(
        $lesson['content_developer_id'],
        $_SESSION['user_id'],
        'live_lesson',
        $lessonId,
        $_POST['title'] ?? $lesson['title']
    );
    
    echo json_encode(['success' => true, 'message' => 'Live lesson updated']);
}

function deleteLiveLesson() {
    global $db, $notificationHelper;
    
    $lessonId = $_POST['lesson_id'] ?? null;
    if (!$lessonId) throw new Exception('Lesson ID required');
    
    $stmt = $db->prepare("SELECT title, content_developer_id FROM live_lessons WHERE lesson_id = ?");
    $stmt->execute([$lessonId]);
    $lesson = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$lesson) throw new Exception('Live lesson not found');
    
    $stmt = $db->prepare("DELETE FROM live_lessons WHERE lesson_id = ?");
    $stmt->execute([$lessonId]);
    
    $notificationHelper->notifyContentDeveloperDelete(
        $lesson['content_developer_id'],
        $_SESSION['user_id'],
        'live_lesson',
        $lesson['title']
    );
    
    echo json_encode(['success' => true, 'message' => 'Live lesson deleted']);
}
?>