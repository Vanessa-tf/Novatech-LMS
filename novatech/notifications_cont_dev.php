<?php
// notifications_cont_dev.php - Universal notification page for both admins and content developers

require_once 'includes/config.php';
// Session already started in config.php - don't start again

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

// Use function-based approach (not class-based)
$filter = $_GET['filter'] ?? 'all';
$notifications = getNotifications($conn, $_SESSION['user_id'], 50, $filter);
$unreadCount = getUnreadNotificationCount($conn, $_SESSION['user_id']);

$user_name = ($_SESSION['first_name'] ?? 'User') . ' ' . ($_SESSION['last_name'] ?? '');
$user_type = $_SESSION['user_type'] ?? 'user';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Notifications - NovaTech FET College</title>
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
    </style>
</head>
<body class="bg-beige">
    <div class="max-w-6xl mx-auto p-6">
        <!-- Header -->
        <div class="bg-white rounded-lg shadow-md p-6 mb-6">
            <div class="flex justify-between items-center">
                <div>
                    <h1 class="text-2xl font-bold text-navy">
                        <i class="fas fa-bell text-gold mr-2"></i>
                        Notifications
                    </h1>
                    <p class="text-gray-600 mt-1">
                        <?php echo $unreadCount; ?> unread notification<?php echo $unreadCount !== 1 ? 's' : ''; ?>
                    </p>
                </div>
                <div class="flex space-x-3">
                    <button onclick="markAllAsRead()" class="bg-gold text-navy px-4 py-2 rounded-lg hover:bg-yellow-500 transition font-semibold">
                        <i class="fas fa-check-double mr-2"></i>Mark all as read
                    </button>
                    <button onclick="goBack()" class="bg-navy text-white px-4 py-2 rounded-lg hover:bg-opacity-90 transition font-semibold">
                        <i class="fas fa-arrow-left mr-2"></i>Back
                    </button>
                </div>
            </div>
            
            <!-- Filter Tabs -->
            <div class="flex space-x-4 mt-4 border-t pt-4">
                <a href="?filter=all" class="px-4 py-2 rounded-lg <?php echo $filter === 'all' ? 'bg-gold text-navy' : 'text-gray-600 hover:bg-gray-100'; ?> font-semibold">
                    All
                </a>
                <a href="?filter=unread" class="px-4 py-2 rounded-lg <?php echo $filter === 'unread' ? 'bg-gold text-navy' : 'text-gray-600 hover:bg-gray-100'; ?> font-semibold">
                    Unread (<?php echo $unreadCount; ?>)
                </a>
                <a href="?filter=read" class="px-4 py-2 rounded-lg <?php echo $filter === 'read' ? 'bg-gold text-navy' : 'text-gray-600 hover:bg-gray-100'; ?> font-semibold">
                    Read
                </a>
            </div>
        </div>

        <!-- Notifications List -->
        <div class="space-y-3">
            <?php if (empty($notifications)): ?>
                <div class="bg-white rounded-lg shadow-md p-8 text-center">
                    <i class="fas fa-inbox text-gray-400 text-5xl mb-4"></i>
                    <p class="text-gray-600 text-lg">No notifications to display</p>
                </div>
            <?php else: ?>
                <?php foreach ($notifications as $notification): ?>
                    <div class="bg-white rounded-lg shadow-md p-4 hover:shadow-lg transition <?php echo !$notification['is_read'] ? 'border-l-4 border-gold' : ''; ?>" 
                         id="notification-<?php echo $notification['id']; ?>">
                        <div class="flex items-start">
                            <!-- Icon based on type -->
                            <div class="flex-shrink-0 mr-4">
                                <?php
                                $iconClass = 'fa-bell';
                                $iconColor = 'text-gray-500';
                                $bgColor = 'bg-gray-100';
                                
                                switch ($notification['type']) {
                                    case 'content_upload':
                                    case 'material_upload':
                                        $iconClass = 'fa-upload';
                                        $iconColor = 'text-blue-600';
                                        $bgColor = 'bg-blue-100';
                                        break;
                                    case 'content_edit':
                                        $iconClass = 'fa-edit';
                                        $iconColor = 'text-yellow-600';
                                        $bgColor = 'bg-yellow-100';
                                        break;
                                    case 'content_delete':
                                        $iconClass = 'fa-trash';
                                        $iconColor = 'text-red-600';
                                        $bgColor = 'bg-red-100';
                                        break;
                                    case 'content_update':
                                        $iconClass = 'fa-sync';
                                        $iconColor = 'text-green-600';
                                        $bgColor = 'bg-green-100';
                                        break;
                                    case 'approval':
                                    case 'content_approved':
                                        $iconClass = 'fa-check-circle';
                                        $iconColor = 'text-green-600';
                                        $bgColor = 'bg-green-100';
                                        break;
                                    case 'content_rejected':
                                        $iconClass = 'fa-times-circle';
                                        $iconColor = 'text-red-600';
                                        $bgColor = 'bg-red-100';
                                        break;
                                    case 'student_activity':
                                        $iconClass = 'fa-users';
                                        $iconColor = 'text-indigo-600';
                                        $bgColor = 'bg-indigo-100';
                                        break;
                                    case 'upload':
                                        $iconClass = 'fa-upload';
                                        $iconColor = 'text-blue-600';
                                        $bgColor = 'bg-blue-100';
                                        break;
                                    case 'edit':
                                        $iconClass = 'fa-edit';
                                        $iconColor = 'text-yellow-600';
                                        $bgColor = 'bg-yellow-100';
                                        break;
                                    case 'delete':
                                        $iconClass = 'fa-trash';
                                        $iconColor = 'text-red-600';
                                        $bgColor = 'bg-red-100';
                                        break;
                                    case 'add':
                                        $iconClass = 'fa-plus-circle';
                                        $iconColor = 'text-green-600';
                                        $bgColor = 'bg-green-100';
                                        break;
                                }
                                ?>
                                <div class="w-12 h-12 <?php echo $bgColor; ?> rounded-full flex items-center justify-center">
                                    <i class="fas <?php echo $iconClass; ?> <?php echo $iconColor; ?> text-xl"></i>
                                </div>
                            </div>
                            
                            <!-- Notification Content -->
                            <div class="flex-1">
                                <p class="text-gray-800 <?php echo !$notification['is_read'] ? 'font-semibold' : ''; ?>">
                                    <?php echo htmlspecialchars($notification['message']); ?>
                                </p>
                                
                                <div class="flex items-center mt-2 text-sm text-gray-500">
                                    <i class="far fa-clock mr-1"></i>
                                    <?php 
                                    $timeAgo = time() - strtotime($notification['created_at']);
                                    if ($timeAgo < 60) {
                                        echo "Just now";
                                    } elseif ($timeAgo < 3600) {
                                        echo floor($timeAgo / 60) . " min ago";
                                    } elseif ($timeAgo < 86400) {
                                        echo floor($timeAgo / 3600) . " hours ago";
                                    } else {
                                        echo date('M j, Y g:i A', strtotime($notification['created_at']));
                                    }
                                    ?>
                                    
                                    <?php if (isset($notification['related_id']) && $notification['related_id']): ?>
                                        <span class="mx-2">•</span>
                                        <a href="view_content.php?id=<?php echo $notification['related_id']; ?>" 
                                           class="text-blue-600 hover:underline">
                                            View related content
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </div>
                            
                            <!-- Mark as Read Button -->
                            <?php if (!$notification['is_read']): ?>
                                <button onclick="markAsRead(<?php echo $notification['id']; ?>)" 
                                        class="flex-shrink-0 ml-4 text-gold hover:text-yellow-600 transition">
                                    <i class="fas fa-check text-xl"></i>
                                </button>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <script>
        function markAsRead(notificationId) {
            fetch('api/mark_notification_read.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({ notification_id: notificationId })
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    location.reload();
                }
            })
            .catch(error => console.error('Error:', error));
        }

        function markAllAsRead() {
            fetch('api/mark_all_notifications_read.php', {
                method: 'POST'
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    location.reload();
                }
            })
            .catch(error => console.error('Error:', error));
        }

        function goBack() {
            window.history.back();
        }

        // Auto-refresh unread count every 30 seconds
        setInterval(() => {
            fetch('api/get_notification_count.php')
                .then(response => response.json())
                .then(data => {
                    if (data.count > 0) {
                        document.title = `(${data.count}) Notifications - NovaTech`;
                    }
                });
        }, 30000);
    </script>
</body>
</html>