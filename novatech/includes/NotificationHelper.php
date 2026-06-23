<?php
// includes/NotificationHelper.php
// Function-based helper for MySQLi

/**
 * Send notification to a specific user
 */
function sendNotification($conn, $user_id, $type, $message, $content_type = 'general', $content_id = null) {
    try {
        $stmt = $conn->prepare("
            INSERT INTO notifications (user_id, message, type, content_type, content_id, is_read, created_at) 
            VALUES (?, ?, ?, ?, ?, 0, NOW())
        ");
        $stmt->bind_param("isssi", $user_id, $message, $type, $content_type, $content_id);
        return $stmt->execute();
    } catch (Exception $e) {
        error_log("Notification Error: " . $e->getMessage());
        return false;
    }
}

/**
 * Notify all content developers (users with user_type = 'content_developer')
 */
function notifyAllContentDevelopers($conn, $type, $message, $content_type = 'general', $content_id = null) {
    try {
        // Get all content developers
        $result = $conn->query("SELECT user_id FROM users WHERE user_type = 'content_developer'");
        
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                sendNotification($conn, $row['user_id'], $type, $message, $content_type, $content_id);
            }
            return true;
        }
        return false;
    } catch (Exception $e) {
        error_log("Notification Error: " . $e->getMessage());
        return false;
    }
}

/**
 * Notify all admins
 */
function notifyAllAdmins($conn, $type, $message, $content_type = 'general', $content_id = null) {
    try {
        // Get all admins
        $result = $conn->query("SELECT user_id FROM users WHERE user_type = 'admin'");
        
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                sendNotification($conn, $row['user_id'], $type, $message, $content_type, $content_id);
            }
            return true;
        }
        return false;
    } catch (Exception $e) {
        error_log("Notification Error: " . $e->getMessage());
        return false;
    }
}

/**
 * Get unread notification count for a user
 */
function getUnreadNotificationCount($conn, $user_id) {
    try {
        $stmt = $conn->prepare("SELECT COUNT(*) as count FROM notifications WHERE user_id = ? AND is_read = 0");
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result->fetch_assoc();
        return $row['count'] ?? 0;
    } catch (Exception $e) {
        error_log("Notification Error: " . $e->getMessage());
        return 0;
    }
}

/**
 * Get notifications for a user
 */
function getNotifications($conn, $user_id, $limit = 50, $filter = 'all') {
    try {
        $query = "SELECT * FROM notifications WHERE user_id = ?";
        
        if ($filter === 'unread') {
            $query .= " AND is_read = 0";
        } elseif ($filter === 'read') {
            $query .= " AND is_read = 1";
        }
        
        $query .= " ORDER BY created_at DESC LIMIT ?";
        
        $stmt = $conn->prepare($query);
        $stmt->bind_param("ii", $user_id, $limit);
        $stmt->execute();
        $result = $stmt->get_result();
        
        $notifications = [];
        while ($row = $result->fetch_assoc()) {
            $notifications[] = $row;
        }
        return $notifications;
    } catch (Exception $e) {
        error_log("Notification Error: " . $e->getMessage());
        return [];
    }
}

/**
 * Mark notification as read
 */
function markNotificationAsRead($conn, $notification_id, $user_id) {
    try {
        $stmt = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE notification_id = ? AND user_id = ?");
        $stmt->bind_param("ii", $notification_id, $user_id);
        return $stmt->execute();
    } catch (Exception $e) {
        error_log("Notification Error: " . $e->getMessage());
        return false;
    }
}

/**
 * Mark all notifications as read for a user
 */
function markAllNotificationsAsRead($conn, $user_id) {
    try {
        $stmt = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0");
        $stmt->bind_param("i", $user_id);
        return $stmt->execute();
    } catch (Exception $e) {
        error_log("Notification Error: " . $e->getMessage());
        return false;
    }
}

/**
 * Get user details by ID
 */
function getUserDetails($conn, $user_id) {
    try {
        $stmt = $conn->prepare("SELECT first_name, last_name, email, user_type FROM users WHERE user_id = ?");
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $result = $stmt->get_result();
        return $result->fetch_assoc();
    } catch (Exception $e) {
        error_log("Get User Error: " . $e->getMessage());
        return null;
    }
}

/**
 * Notify content developer when admin edits their material
 */
function notifyContentDeveloperEdit($conn, $uploader_id, $admin_id, $content_type, $content_title, $content_id = null) {
    $admin = getUserDetails($conn, $admin_id);
    $admin_name = $admin ? $admin['first_name'] . ' ' . $admin['last_name'] : 'Admin';
    
    $message = "Admin {$admin_name} edited your {$content_type}: '{$content_title}'";
    return sendNotification($conn, $uploader_id, 'content_edit', $message, $content_type, $content_id);
}

/**
 * Notify content developer when admin deletes their material
 */
function notifyContentDeveloperDelete($conn, $uploader_id, $admin_id, $content_type, $content_title) {
    $admin = getUserDetails($conn, $admin_id);
    $admin_name = $admin ? $admin['first_name'] . ' ' . $admin['last_name'] : 'Admin';
    
    $message = "Admin {$admin_name} deleted your {$content_type}: '{$content_title}'";
    return sendNotification($conn, $uploader_id, 'content_delete', $message, $content_type, null);
}

/**
 * Notify admins when content developer uploads material
 */
function notifyAdminsUpload($conn, $uploader_id, $content_type, $content_title, $content_id = null) {
    $uploader = getUserDetails($conn, $uploader_id);
    $uploader_name = $uploader ? $uploader['first_name'] . ' ' . $uploader['last_name'] : 'Content Developer';
    
    $message = "{$uploader_name} uploaded new {$content_type}: '{$content_title}'";
    return notifyAllAdmins($conn, 'content_upload', $message, $content_type, $content_id);
}
?>