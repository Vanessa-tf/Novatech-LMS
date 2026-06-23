<?php
session_start();
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'parent') {
    header("Location: login.php");
    exit;
}

include(__DIR__ . "/includes/db.php");

$user_id = $_SESSION['user_id'];
$case_id = $_POST['case_id'] ?? 0;
$resolution_notes = $_POST['resolution_notes'] ?? '';

if (!$case_id) {
    header("Location: parent_support.php");
    exit;
}

// Verify the case belongs to the parent and update status
try {
    $stmt = $pdo->prepare("
        UPDATE support_cases sc
        JOIN students s ON sc.student_id = s.id 
        JOIN financiers f ON s.id = f.student_id 
        SET sc.status = 'Resolved', 
            sc.admin_notes = CONCAT(COALESCE(sc.admin_notes, ''), '\n\nParent marked as resolved: ', :notes),
            sc.updated_at = NOW()
        WHERE sc.id = :case_id AND f.id = :parent_id AND sc.logged_by_role = 'parent'
    ");
    
    $stmt->execute([
        ':case_id' => $case_id,
        ':parent_id' => $user_id,
        ':notes' => $resolution_notes
    ]);
    
    // Add a resolution message
    $message_stmt = $pdo->prepare("
        INSERT INTO case_responses (case_id, user_type, user_id, message) 
        VALUES (:case_id, 'Student', 
               (SELECT student_id FROM support_cases WHERE id = :case_id), 
               'Case marked as resolved by parent." . ($resolution_notes ? " Notes: " . $resolution_notes : "") . "')
    ");
    $message_stmt->execute([':case_id' => $case_id]);
    
    header("Location: view_case.php?id=" . $case_id);
    exit;
    
} catch (Exception $e) {
    // Log error and redirect
    error_log("Error resolving case: " . $e->getMessage());
    header("Location: view_case.php?id=" . $case_id . "&error=1");
    exit;
}
?>