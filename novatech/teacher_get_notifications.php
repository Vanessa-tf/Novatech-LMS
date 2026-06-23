<?php
// Session configuration must come before session_start()
ini_set('session.cookie_lifetime', 86400); // 24 hours
ini_set('session.gc_maxlifetime', 86400);

session_start();
include(__DIR__ . "/includes/db.php");

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$teacher_id = $_SESSION['user_id'];

header('Content-Type: application/json');

try {
    // Get unread messages count - only count messages from existing users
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
    $message_result = $stmt->fetch(PDO::FETCH_ASSOC);
    
    // Get unread support case updates count - FIXED: Only count cases that actually have new updates
    $stmt = $pdo->prepare("
        SELECT COUNT(*) as unread_count 
        FROM support_cases 
        WHERE teacher_id = ? 
        AND status != 'Open'
        AND id IN (
            SELECT DISTINCT sc.id
            FROM support_cases sc
            LEFT JOIN case_responses cr ON sc.id = cr.case_id
            WHERE sc.teacher_id = ?
            AND (
                -- Case has admin responses that teacher hasn't seen
                (cr.user_type = 'Admin' AND cr.created_at > COALESCE(sc.last_viewed_by_teacher, sc.created_at))
                OR
                -- Case status was updated after teacher last viewed it
                (sc.updated_at > COALESCE(sc.last_viewed_by_teacher, sc.created_at) AND sc.updated_at != sc.created_at)
            )
        )
    ");
    $stmt->execute([$teacher_id, $teacher_id]);
    $case_result = $stmt->fetch(PDO::FETCH_ASSOC);
    
    // Get pending tutor requests count
    $stmt = $pdo->prepare("
        SELECT COUNT(*) as pending_count 
        FROM tutor_requests 
        WHERE assigned_tutor_id = ? 
        AND status = 'pending'
    ");
    $stmt->execute([$teacher_id]);
    $tutor_result = $stmt->fetch(PDO::FETCH_ASSOC);
    
    // Get pending marking count
    $stmt = $pdo->prepare("
        SELECT COUNT(DISTINCT mea.id) as pending_count
        FROM mock_exams me
        JOIN courses c ON me.course_id = c.id
        JOIN mock_exam_attempts mea ON me.id = mea.exam_id AND mea.completed_at IS NOT NULL
        WHERE me.marking_type = 'teacher'
        AND me.is_active = 1
        AND mea.marking_status = 'pending'
        AND me.course_id IN (
            SELECT DISTINCT course_id FROM student_teacher_assignments WHERE teacher_id = ?
        )
    ");
    $stmt->execute([$teacher_id]);
    $marking_result = $stmt->fetch(PDO::FETCH_ASSOC);
    
    // Calculate total notifications for dashboard
    $total_notifications = 0;
    $total_notifications += $message_result['unread_count'] ?? 0;
    $total_notifications += $case_result['unread_count'] ?? 0;
    
    // Prepare response with all notification data
    $response = [
        'counts' => [
            'messages' => $message_result['unread_count'] ?? 0,
            'support_cases' => $case_result['unread_count'] ?? 0,
            'tutor_requests' => $tutor_result['pending_count'] ?? 0,
            'marking' => $marking_result['pending_count'] ?? 0,
            'total' => $total_notifications
        ]
    ];
    
    echo json_encode($response);
    
} catch (PDOException $e) {
    error_log("Error fetching notifications: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Failed to fetch notifications']);
}
?>