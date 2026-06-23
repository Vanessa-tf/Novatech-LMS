<?php
// admin/content_approval_handler.php
require_once '../includes/config.php';
require_once '../includes/db.php';

// Check if admin is logged in
requireRole(ROLE_ADMIN);

header('Content-Type: application/json');

// Get action from POST data
$action = $_POST['action'] ?? '';
$materialId = $_POST['material_id'] ?? 0;
$adminId = $_SESSION['user_id'] ?? 0;

$response = ['success' => false, 'message' => ''];

try {
    $conn = getDatabaseConnection();
    
    switch($action) {
        case 'approve':
            // Update material status to published
            $stmt = $conn->prepare("
                UPDATE study_materials 
                SET status = 'published', 
                    updated_at = NOW() 
                WHERE id = ?
            ");
            $stmt->execute([$materialId]);
            
            // Get material details for notification
            $stmt = $conn->prepare("SELECT title, uploaded_by, course_id FROM study_materials WHERE id = ?");
            $stmt->execute([$materialId]);
            $material = $stmt->fetch();
            
            // Send notification to uploader
            if ($material) {
                try {
                    $notifStmt = $conn->prepare("
                        INSERT INTO notifications (user_id, type, message, created_at)
                        VALUES (?, 'general', ?, NOW())
                    ");
                    $notifStmt->execute([
                        $material['uploaded_by'],
                        "Your content '{$material['title']}' has been approved and published."
                    ]);
                } catch (PDOException $e) {
                    error_log("Notification error: " . $e->getMessage());
                }
            }
            
            // Log activity in admin_logs
            try {
                $logStmt = $conn->prepare("
                    INSERT INTO admin_logs (admin_id, action_type, target_type, target_id, details, created_at)
                    VALUES (?, 'approve', 'content', ?, ?, NOW())
                ");
                $logStmt->execute([
                    $adminId,
                    $materialId,
                    "Approved content: {$material['title']}"
                ]);
            } catch (PDOException $e) {
                error_log("Log error: " . $e->getMessage());
            }
            
            $response = [
                'success' => true, 
                'message' => 'Content approved successfully',
                'status' => 'published'
            ];
            break;
            
        case 'reject':
            $reason = $_POST['reason'] ?? 'Does not meet quality standards';
            
            // Update material status to archived
            $stmt = $conn->prepare("
                UPDATE study_materials 
                SET status = 'archived', 
                    updated_at = NOW() 
                WHERE id = ?
            ");
            $stmt->execute([$materialId]);
            
            // Get material details for notification
            $stmt = $conn->prepare("SELECT title, uploaded_by FROM study_materials WHERE id = ?");
            $stmt->execute([$materialId]);
            $material = $stmt->fetch();
            
            // Send notification to uploader with rejection reason
            if ($material) {
                try {
                    $notifStmt = $conn->prepare("
                        INSERT INTO notifications (user_id, type, message, created_at)
                        VALUES (?, 'general', ?, NOW())
                    ");
                    $notifStmt->execute([
                        $material['uploaded_by'],
                        "Your content '{$material['title']}' has been rejected. Reason: $reason"
                    ]);
                } catch (PDOException $e) {
                    error_log("Notification error: " . $e->getMessage());
                }
            }
            
            // Log activity with rejection reason
            try {
                $logStmt = $conn->prepare("
                    INSERT INTO admin_logs (admin_id, action_type, target_type, target_id, details, created_at)
                    VALUES (?, 'reject', 'content', ?, ?, NOW())
                ");
                $logStmt->execute([
                    $adminId,
                    $materialId,
                    "Rejected content: {$material['title']} - Reason: $reason"
                ]);
            } catch (PDOException $e) {
                error_log("Log error: " . $e->getMessage());
            }
            
            $response = [
                'success' => true, 
                'message' => 'Content rejected successfully',
                'status' => 'archived'
            ];
            break;
            
        case 'delete':
            // Get file path and details before deleting
            $stmt = $conn->prepare("SELECT file_path, title, uploaded_by FROM study_materials WHERE id = ?");
            $stmt->execute([$materialId]);
            $material = $stmt->fetch();
            
            if ($material) {
                // Delete physical file from server
                $fullPath = __DIR__ . '/../' . $material['file_path'];
                if (file_exists($fullPath)) {
                    unlink($fullPath);
                }
                
                // Delete record from database
                $stmt = $conn->prepare("DELETE FROM study_materials WHERE id = ?");
                $stmt->execute([$materialId]);
                
                // Send notification to uploader
                try {
                    $notifStmt = $conn->prepare("
                        INSERT INTO notifications (user_id, type, message, created_at)
                        VALUES (?, 'general', ?, NOW())
                    ");
                    $notifStmt->execute([
                        $material['uploaded_by'],
                        "Your content '{$material['title']}' has been deleted by an administrator."
                    ]);
                } catch (PDOException $e) {
                    error_log("Notification error: " . $e->getMessage());
                }
                
                // Log deletion activity
                try {
                    $logStmt = $conn->prepare("
                        INSERT INTO admin_logs (admin_id, action_type, target_type, target_id, details, created_at)
                        VALUES (?, 'delete', 'content', ?, ?, NOW())
                    ");
                    $logStmt->execute([
                        $adminId,
                        $materialId,
                        "Deleted content: {$material['title']}"
                    ]);
                } catch (PDOException $e) {
                    error_log("Log error: " . $e->getMessage());
                }
                
                $response = [
                    'success' => true, 
                    'message' => 'Content deleted successfully'
                ];
            } else {
                throw new Exception('Content not found');
            }
            break;
            
        case 'bulk_approve':
            $materialIds = json_decode($_POST['material_ids'] ?? '[]', true);
            
            if (empty($materialIds)) {
                throw new Exception('No materials selected');
            }
            
            // Bulk update status to published
            $placeholders = str_repeat('?,', count($materialIds) - 1) . '?';
            $stmt = $conn->prepare("
                UPDATE study_materials 
                SET status = 'published', 
                    updated_at = NOW() 
                WHERE id IN ($placeholders)
            ");
            $stmt->execute($materialIds);
            
            // Notify all uploaders
            foreach ($materialIds as $id) {
                $stmt = $conn->prepare("SELECT title, uploaded_by FROM study_materials WHERE id = ?");
                $stmt->execute([$id]);
                $material = $stmt->fetch();
                
                if ($material) {
                    try {
                        $notifStmt = $conn->prepare("
                            INSERT INTO notifications (user_id, type, message, created_at)
                            VALUES (?, 'general', ?, NOW())
                        ");
                        $notifStmt->execute([
                            $material['uploaded_by'],
                            "Your content '{$material['title']}' has been approved and published."
                        ]);
                    } catch (PDOException $e) {
                        error_log("Notification error: " . $e->getMessage());
                    }
                }
            }
            
            // Log bulk approval activity
            try {
                $logStmt = $conn->prepare("
                    INSERT INTO admin_logs (admin_id, action_type, target_type, target_id, details, created_at)
                    VALUES (?, 'bulk_approve', 'content', ?, ?, NOW())
                ");
                $logStmt->execute([
                    $adminId,
                    implode(',', $materialIds),
                    "Bulk approved " . count($materialIds) . " materials"
                ]);
            } catch (PDOException $e) {
                error_log("Log error: " . $e->getMessage());
            }
            
            $response = [
                'success' => true, 
                'message' => count($materialIds) . ' materials approved successfully'
            ];
            break;
            
        case 'bulk_reject':
            $materialIds = json_decode($_POST['material_ids'] ?? '[]', true);
            $reason = $_POST['reason'] ?? 'Does not meet quality standards';
            
            if (empty($materialIds)) {
                throw new Exception('No materials selected');
            }
            
            // Bulk update status to archived
            $placeholders = str_repeat('?,', count($materialIds) - 1) . '?';
            $stmt = $conn->prepare("
                UPDATE study_materials 
                SET status = 'archived', 
                    updated_at = NOW() 
                WHERE id IN ($placeholders)
            ");
            $stmt->execute($materialIds);
            
            // Notify all uploaders with rejection reason
            foreach ($materialIds as $id) {
                $stmt = $conn->prepare("SELECT title, uploaded_by FROM study_materials WHERE id = ?");
                $stmt->execute([$id]);
                $material = $stmt->fetch();
                
                if ($material) {
                    try {
                        $notifStmt = $conn->prepare("
                            INSERT INTO notifications (user_id, type, message, created_at)
                            VALUES (?, 'general', ?, NOW())
                        ");
                        $notifStmt->execute([
                            $material['uploaded_by'],
                            "Your content '{$material['title']}' has been rejected. Reason: $reason"
                        ]);
                    } catch (PDOException $e) {
                        error_log("Notification error: " . $e->getMessage());
                    }
                }
            }
            
            // Log bulk rejection activity
            try {
                $logStmt = $conn->prepare("
                    INSERT INTO admin_logs (admin_id, action_type, target_type, target_id, details, created_at)
                    VALUES (?, 'bulk_reject', 'content', ?, ?, NOW())
                ");
                $logStmt->execute([
                    $adminId,
                    implode(',', $materialIds),
                    "Bulk rejected " . count($materialIds) . " materials - Reason: $reason"
                ]);
            } catch (PDOException $e) {
                error_log("Log error: " . $e->getMessage());
            }
            
            $response = [
                'success' => true, 
                'message' => count($materialIds) . ' materials rejected successfully'
            ];
            break;
            
        case 'update_status':
            $status = $_POST['status'] ?? '';
            $validStatuses = ['published', 'draft', 'archived'];
            
            // Validate status
            if (!in_array($status, $validStatuses)) {
                throw new Exception('Invalid status');
            }
            
            // Update material status
            $stmt = $conn->prepare("
                UPDATE study_materials 
                SET status = ?, 
                    updated_at = NOW() 
                WHERE id = ?
            ");
            $stmt->execute([$status, $materialId]);
            
            // Get material details for notification
            $stmt = $conn->prepare("SELECT title, uploaded_by FROM study_materials WHERE id = ?");
            $stmt->execute([$materialId]);
            $material = $stmt->fetch();
            
            // Send notification about status change
            if ($material) {
                $statusText = ucfirst($status);
                try {
                    $notifStmt = $conn->prepare("
                        INSERT INTO notifications (user_id, type, message, created_at)
                        VALUES (?, 'general', ?, NOW())
                    ");
                    $notifStmt->execute([
                        $material['uploaded_by'],
                        "The status of your content '{$material['title']}' has been changed to: $statusText"
                    ]);
                } catch (PDOException $e) {
                    error_log("Notification error: " . $e->getMessage());
                }
            }
            
            // Log status update activity
            try {
                $logStmt = $conn->prepare("
                    INSERT INTO admin_logs (admin_id, action_type, target_type, target_id, details, created_at)
                    VALUES (?, 'status_update', 'content', ?, ?, NOW())
                ");
                $logStmt->execute([
                    $adminId,
                    $materialId,
                    "Updated status to: $status - {$material['title']}"
                ]);
            } catch (PDOException $e) {
                error_log("Log error: " . $e->getMessage());
            }
            
            $response = [
                'success' => true, 
                'message' => 'Status updated successfully',
                'status' => $status
            ];
            break;
            
        default:
            throw new Exception('Invalid action');
    }
    
} catch (Exception $e) {
    $response = [
        'success' => false,
        'message' => $e->getMessage()
    ];
    error_log("Content approval error: " . $e->getMessage());
}

echo json_encode($response);
exit();
?>