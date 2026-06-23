<?php
session_start();
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'parent') {
    header("Location: login.php");
    exit;
}

include(__DIR__ . "/includes/db.php");

$case_id = $_GET['id'] ?? 0;
$user_id = $_SESSION['user_id'];

// Get case details with parent verification
$stmt = $pdo->prepare("
    SELECT c.*, s.first_name, s.surname 
    FROM support_cases c 
    JOIN students s ON c.student_id = s.id 
    JOIN financiers f ON s.id = f.student_id 
    WHERE c.id = :id AND f.id = :parent_id AND c.logged_by_role = 'parent'
");
$stmt->execute([':id' => $case_id, ':parent_id' => $user_id]);
$case = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$case) {
    header("Location: parent_log_case.php");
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
            VALUES (:case_id, 'Student', :student_id, :message)
        ");
        
        $stmt->execute([
            ':case_id' => $case_id,
            ':student_id' => $case['student_id'],
            ':message' => $message
        ]);
        
        // Update case status back to Open when parent responds
        $stmt = $pdo->prepare("UPDATE support_cases SET status = 'Open', updated_at = NOW() WHERE id = :id");
        $stmt->execute([':id' => $case_id]);
        
        header("Location: parent_view_case.php?id=" . $case_id);
        exit;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Case <?= $case['case_number'] ?> - NovaTech</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        .student-message { background-color: #e3f2fd; border-left: 4px solid #2196f3; }
        .admin-message { background-color: #f3e5f5; border-left: 4px solid #9c27b0; }
        .message-container { max-height: 400px; overflow-y: auto; }
    </style>
</head>
<body>
    <div class="container py-4">
        <div class="row">
            <div class="col-md-10 mx-auto">
                <div class="d-flex justify-content-between align-items-center mb-4">
                    <h1>Case: <?= $case['case_number'] ?></h1>
                    <a href="parent_log_case.php" class="btn btn-secondary">← Back to Cases</a>
                </div>

                <!-- Case Details -->
                <div class="card mb-4">
                    <div class="card-header">
                        <h5 class="mb-0"><?= htmlspecialchars($case['subject']) ?></h5>
                    </div>
                    <div class="card-body">
                        <div class="row">
                            <div class="col-md-6">
                                <p><strong>Student:</strong> <?= htmlspecialchars($case['first_name'] . ' ' . $case['surname']) ?></p>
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
                                    <div class="p-3 mb-2 rounded <?= $response['user_type'] === 'Student' ? 'student-message' : 'admin-message' ?>">
                                        <div class="d-flex justify-content-between">
                                            <strong>
                                                <?= $response['user_type'] ?>
                                                <?php if ($response['user_type'] === 'Student'): ?>
                                                    (<?= htmlspecialchars($case['first_name']) ?>'s Parent)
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
                                    <label class="form-label">Add Message (as <?= htmlspecialchars($case['first_name']) ?>'s Parent)</label>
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
</body>
</html>