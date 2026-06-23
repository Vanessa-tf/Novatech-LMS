<?php
session_start();
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
    header("Location: login.php");
    exit;
}

include(__DIR__ . "/includes/db.php");

$case_id = $_GET['id'] ?? 0;
$user_id = $_SESSION['user_id'];

// Get case details with teacher verification
$stmt = $pdo->prepare("
    SELECT c.* 
    FROM support_cases c 
    WHERE c.id = :id AND c.teacher_id = :teacher_id AND c.logged_by_role = 'teacher'
");
$stmt->execute([':id' => $case_id, ':teacher_id' => $user_id]);
$case = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$case) {
    header("Location: teacher_log_case.php");
    exit;
}

// Get case responses
$stmt = $pdo->prepare("
    SELECT * FROM case_responses 
    WHERE case_id = :case_id 
    ORDER BY created_at ASC
");
$stmt->execute([':case_id' => $case_id]);
$responses = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Handle new response
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['message'])) {
    $message = trim($_POST['message']);
    
    if (!empty($message)) {
        $stmt = $pdo->prepare("
            INSERT INTO case_responses (case_id, user_type, user_id, message) 
            VALUES (:case_id, 'Teacher', :teacher_id, :message)
        ");
        
        $stmt->execute([
            ':case_id' => $case_id,
            ':teacher_id' => $user_id,
            ':message' => $message
        ]);
        
        // Update case status back to Open when teacher responds
        $stmt = $pdo->prepare("UPDATE support_cases SET status = 'Open', updated_at = NOW() WHERE id = :id");
        $stmt->execute([':id' => $case_id]);
        
        header("Location: teacher_view_case.php?id=" . $case_id);
        exit;
    }
}

// Mark case as viewed by teacher when page is loaded
$stmt = $pdo->prepare("
    UPDATE support_cases 
    SET last_viewed_by_teacher = NOW() 
    WHERE id = :id AND teacher_id = :teacher_id
");
$stmt->execute([':id' => $case_id, ':teacher_id' => $user_id]);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Case <?= $case['case_number'] ?> - NovaTech</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        .teacher-message { background-color: #e3f2fd; border-left: 4px solid #2196f3; }
        .admin-message { background-color: #f3e5f5; border-left: 4px solid #9c27b0; }
        .message-container { max-height: 400px; overflow-y: auto; }
        .status-open { color: #dc3545; font-weight: bold; }
        .status-in-progress { color: #ffc107; font-weight: bold; }
        .status-resolved { color: #28a745; font-weight: bold; }
        .status-closed { color: #6c757d; font-weight: bold; }
    </style>
</head>
<body>
    <div class="container py-4">
        <div class="row">
            <div class="col-md-10 mx-auto">
                <div class="d-flex justify-content-between align-items-center mb-4">
                    <h1>Case: <?= $case['case_number'] ?></h1>
                    <a href="teacher_log_case.php" class="btn btn-secondary">← Back to Cases</a>
                </div>

                <!-- Case Details -->
                <div class="card mb-4">
                    <div class="card-header">
                        <h5 class="mb-0"><?= htmlspecialchars($case['subject']) ?></h5>
                    </div>
                    <div class="card-body">
                        <div class="row">
                            <div class="col-md-6">
                                <p><strong>Category:</strong> <?= $case['category'] ?></p>
                                <p><strong>Priority:</strong> 
                                    <span class="badge bg-<?= $case['priority'] === 'Urgent' ? 'danger' : ($case['priority'] === 'High' ? 'warning' : 'info') ?>">
                                        <?= $case['priority'] ?>
                                    </span>
                                </p>
                            </div>
                            <div class="col-md-6">
                                <p><strong>Status:</strong> 
                                    <span class="status-<?= strtolower(str_replace(' ', '-', $case['status'])) ?>">
                                        <?= $case['status'] ?>
                                    </span>
                                </p>
                                <p><strong>Created:</strong> <?= date('F j, Y g:i A', strtotime($case['created_at'])) ?></p>
                                <p><strong>Last Updated:</strong> <?= date('F j, Y g:i A', strtotime($case['updated_at'])) ?></p>
                            </div>
                        </div>
                        <hr>
                        <p><strong>Description:</strong></p>
                        <p><?= nl2br(htmlspecialchars($case['description'])) ?></p>
                    </div>
                </div>

                <!-- Messages -->
                <div class="card">
                    <div class="card-header">
                        <h5 class="mb-0">Case Discussion</h5>
                    </div>
                    <div class="card-body">
                        <div class="message-container mb-3">
                            <?php if (empty($responses)): ?>
                                <p class="text-muted">No messages yet.</p>
                            <?php else: ?>
                                <?php foreach ($responses as $response): ?>
                                    <div class="p-3 mb-2 rounded <?= $response['user_type'] === 'Teacher' ? 'teacher-message' : 'admin-message' ?>">
                                        <div class="d-flex justify-content-between">
                                            <strong>
                                                <?= $response['user_type'] ?>
                                                <?php if ($response['user_type'] === 'Teacher'): ?>
                                                    (You)
                                                <?php endif; ?>
                                            </strong>
                                            <small><?= date('M j, g:i A', strtotime($response['created_at'])) ?></small>
                                        </div>
                                        <p class="mb-0"><?= nl2br(htmlspecialchars($response['message'])) ?></p>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>

                        <!-- Response Form -->
                        <?php if ($case['status'] !== 'Closed' && $case['status'] !== 'Resolved'): ?>
                            <form method="POST">
                                <div class="mb-3">
                                    <label class="form-label">Add Message (as Teacher)</label>
                                    <textarea class="form-control" name="message" rows="3" 
                                              placeholder="Type your message here..." required></textarea>
                                </div>
                                <button type="submit" class="btn btn-primary">Send Message</button>
                            </form>
                        <?php else: ?>
                            <div class="alert alert-info">This case is <?= strtolower($case['status']) ?>. No further messages can be added.</div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
        // Mark case as viewed when page loads
        document.addEventListener('DOMContentLoaded', function() {
            const caseId = <?php echo $case_id; ?>;
            markCaseAsViewed(caseId);
        });

        function markCaseAsViewed(caseId) {
            fetch('mark_case_viewed.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body: 'case_id=' + caseId
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    // Update notification badges
                    updateNotifications();
                }
            })
            .catch(error => {
                console.error('Error marking case as viewed:', error);
            });
        }

        function updateNotifications() {
            fetch('teacher_get_notifications.php')
                .then(response => response.json())
                .then(data => {
                    // This will update the notification badges throughout the system
                    console.log('Notifications updated after viewing case');
                })
                .catch(error => {
                    console.error('Error updating notifications:', error);
                });
        }
    </script>
</body>
</html>