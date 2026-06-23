<?php
// session_start(); // Commented out for now
include(__DIR__ . "/includes/db.php");
include(__DIR__ . "/includes/functions.php");

// Enable error display for debugging
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Hardcode admin_id for testing without login
$admin_id = 1; // Assuming admin ID 1 exists; adjust as needed

$success_message = '';
$error_message = '';

// Function to send notifications to students
function sendStudentNotification($pdo, $student_id, $type, $message, $related_id = null) {
    try {
        $stmt = $pdo->prepare("INSERT INTO notifications (user_id, type, message, is_read, created_at) 
                              VALUES (:user_id, :type, :message, 0, NOW())");
        $stmt->execute([
            'user_id' => $student_id,
            'type' => $type,
            'message' => $message
        ]);
        return true;
    } catch (Exception $e) {
        error_log("Notification error: " . $e->getMessage());
        return false;
    }
}

// Handle export functionality
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'export_pdf') {
    exportPackageReportPDF($pdo);
    exit;
}

// PDF Export Function using FPDF
function exportPackageReportPDF($pdo) {
    // Include FPDF library
    require_once(__DIR__ . '/includes/libs/fpdf/fpdf.php');
    
    // Create PDF instance
    $pdf = new FPDF();
    $pdf->AddPage();
    
    // Set font
    $pdf->SetFont('Arial', 'B', 16);
    
    // Title
    $pdf->Cell(0, 10, 'Package Management Report', 0, 1, 'C');
    $pdf->Ln(5);
    
    // Report information
    $pdf->SetFont('Arial', '', 12);
    $pdf->Cell(0, 8, 'Generated: ' . date('F j, Y g:i A'), 0, 1);
    $pdf->Cell(0, 8, 'Report Type: Student Subscriptions Overview', 0, 1);
    $pdf->Ln(10);
    
    // Get statistics
    $stats_stmt = $pdo->query("
        SELECT 
            COUNT(*) as total_students,
            SUM(CASE WHEN subscription_status = 'active' THEN 1 ELSE 0 END) as active_subscriptions,
            SUM(CASE WHEN subscription_status = 'expired' THEN 1 ELSE 0 END) as expired_subscriptions,
            SUM(CASE WHEN subscription_status = 'cancelled' THEN 1 ELSE 0 END) as cancelled_subscriptions,
            SUM(CASE WHEN package_selected = 'Premium' THEN 1 ELSE 0 END) as premium_count,
            SUM(CASE WHEN package_selected = 'Standard' THEN 1 ELSE 0 END) as standard_count,
            SUM(CASE WHEN package_selected = 'Basic' THEN 1 ELSE 0 END) as basic_count
        FROM students
    ");
    $stats = $stats_stmt->fetch(PDO::FETCH_ASSOC);
    
    // Statistics section
    $pdf->SetFont('Arial', 'B', 14);
    $pdf->Cell(0, 10, 'Summary Statistics', 0, 1);
    $pdf->SetFont('Arial', '', 11);
    
    $pdf->Cell(95, 8, 'Total Students: ' . ($stats['total_students'] ?? 0), 1, 0);
    $pdf->Cell(95, 8, 'Active Subscriptions: ' . ($stats['active_subscriptions'] ?? 0), 1, 1);
    
    $pdf->Cell(95, 8, 'Premium Users: ' . ($stats['premium_count'] ?? 0), 1, 0);
    $pdf->Cell(95, 8, 'Standard Users: ' . ($stats['standard_count'] ?? 0), 1, 1);
    
    $pdf->Cell(95, 8, 'Basic Users: ' . ($stats['basic_count'] ?? 0), 1, 0);
    $pdf->Cell(95, 8, 'Expired Subscriptions: ' . ($stats['expired_subscriptions'] ?? 0), 1, 1);
    
    $pdf->Cell(95, 8, 'Cancelled Subscriptions: ' . ($stats['cancelled_subscriptions'] ?? 0), 1, 0);
    
// Get ACTUAL revenue for current month - SIMPLIFIED & ACCURATE
try {
    $revenue_stmt = $pdo->query("
        SELECT COALESCE(SUM(amount), 0) as revenue
        FROM payments 
        WHERE status = 'Completed' 
        AND MONTH(created_at) = MONTH(CURDATE()) 
        AND YEAR(created_at) = YEAR(CURDATE())
        AND amount > 0
    ");
    $revenue = $revenue_stmt->fetch(PDO::FETCH_ASSOC);
    $current_revenue = number_format($revenue['revenue'] ?? 0, 2);
} catch (Exception $e) {
    error_log("Revenue calculation error: " . $e->getMessage());
    $current_revenue = "0.00";
}
    
    $pdf->Cell(95, 8, 'Current Month Revenue: R ' . $current_revenue, 1, 1);
    
    $pdf->Ln(15);
    
    // Get all students data
    $students_stmt = $pdo->query("
        SELECT 
            s.id, s.first_name, s.surname, s.email, 
            s.package_selected, s.subscription_status, 
            s.subscription_start_date, s.subscription_end_date,
            s.created_at,
            (SELECT COUNT(*) FROM payments p WHERE p.student_id = s.id AND p.status = 'Completed') as payment_count,
            (SELECT SUM(amount) FROM payments p WHERE p.student_id = s.id AND p.status = 'Completed') as total_paid
        FROM students s 
        ORDER BY s.created_at DESC
    ");
    $students = $students_stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Students table header
    $pdf->SetFont('Arial', 'B', 14);
    $pdf->Cell(0, 10, 'Student Subscriptions Details', 0, 1);
    $pdf->Ln(5);
    
    $pdf->SetFont('Arial', 'B', 9);
    $pdf->SetFillColor(30, 58, 108); // Navy color
    $pdf->SetTextColor(255, 255, 255);
    
    // Table headers
    $pdf->Cell(15, 8, 'ID', 1, 0, 'C', true);
    $pdf->Cell(40, 8, 'Name', 1, 0, 'C', true);
    $pdf->Cell(25, 8, 'Package', 1, 0, 'C', true);
    $pdf->Cell(20, 8, 'Status', 1, 0, 'C', true);
    $pdf->Cell(25, 8, 'Start Date', 1, 0, 'C', true);
    $pdf->Cell(25, 8, 'End Date', 1, 0, 'C', true);
    $pdf->Cell(20, 8, 'Payments', 1, 0, 'C', true);
    $pdf->Cell(20, 8, 'Total Paid', 1, 1, 'C', true);
    
    // Table rows
    $pdf->SetFont('Arial', '', 8);
    $pdf->SetTextColor(0, 0, 0);
    
    $fill = false;
    $total_revenue = 0;
    
    foreach ($students as $student) {
        $total_revenue += $student['total_paid'] ?? 0;
        
        // Alternate row background
        if ($fill) {
            $pdf->SetFillColor(245, 245, 245);
        } else {
            $pdf->SetFillColor(255, 255, 255);
        }
        
        // Status color coding
        $status = $student['subscription_status'] ?? '';
        if ($status === 'active') {
            $pdf->SetTextColor(22, 101, 52); // Green
        } elseif ($status === 'expired') {
            $pdf->SetTextColor(153, 27, 27); // Red
        } elseif ($status === 'cancelled') {
            $pdf->SetTextColor(146, 64, 14); // Orange
        } else {
            $pdf->SetTextColor(0, 0, 0); // Black
        }
        
        $pdf->Cell(15, 8, $student['id'], 1, 0, 'C', $fill);
        $pdf->Cell(40, 8, substr($student['first_name'] . ' ' . $student['surname'], 0, 20), 1, 0, 'L', $fill);
        
        // Package color coding
        $package = $student['package_selected'] ?? '';
        if ($package === 'Premium') {
            $pdf->SetTextColor(107, 33, 168); // Purple
        } elseif ($package === 'Standard') {
            $pdf->SetTextColor(29, 78, 216); // Blue
        } else {
            $pdf->SetTextColor(22, 101, 52); // Green
        }
        $pdf->Cell(25, 8, $package, 1, 0, 'C', $fill);
        
        // Status
        if ($status === 'active') {
            $pdf->SetTextColor(22, 101, 52);
        } elseif ($status === 'expired') {
            $pdf->SetTextColor(153, 27, 27);
        } elseif ($status === 'cancelled') {
            $pdf->SetTextColor(146, 64, 14);
        } else {
            $pdf->SetTextColor(55, 48, 163);
        }
        $pdf->Cell(20, 8, ucfirst($status), 1, 0, 'C', $fill);
        
        // Dates
        $pdf->SetTextColor(0, 0, 0);
        $start_date = $student['subscription_start_date'] ? date('M j, Y', strtotime($student['subscription_start_date'])) : 'N/A';
        $end_date = $student['subscription_end_date'] ? date('M j, Y', strtotime($student['subscription_end_date'])) : 'N/A';
        
        $pdf->Cell(25, 8, $start_date, 1, 0, 'C', $fill);
        $pdf->Cell(25, 8, $end_date, 1, 0, 'C', $fill);
        
        // Payment info
        $pdf->Cell(20, 8, $student['payment_count'] ?? 0, 1, 0, 'C', $fill);
        $pdf->Cell(20, 8, 'R ' . number_format($student['total_paid'] ?? 0, 0), 1, 1, 'C', $fill);
        
        $fill = !$fill;
        $pdf->SetTextColor(0, 0, 0); // Reset text color
    }
    
    // Total row
    $pdf->SetFont('Arial', 'B', 9);
    $pdf->SetFillColor(230, 243, 255);
    $pdf->Cell(150, 8, 'Total Revenue:', 1, 0, 'R', true);
    $pdf->Cell(20, 8, 'R ' . number_format($total_revenue, 2), 1, 1, 'C', true);
    
    // Footer
    $pdf->Ln(10);
    $pdf->SetFont('Arial', 'I', 8);
    $pdf->SetTextColor(128, 128, 128);
    $pdf->Cell(0, 10, 'Generated by NovaTech FET College Admin System - Package Management Report', 0, 1, 'C');
    
    // Output PDF
    $pdf->Output('D', 'package_management_report_' . date('Y-m-d') . '.pdf');
    exit;
}

// Handle actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $student_id = $_POST['student_id'];
    $action = $_POST['action'];

    try {
        // Get student details for notification
        $student_stmt = $pdo->prepare("SELECT first_name, surname, email, package_selected FROM students WHERE id = :id");
        $student_stmt->execute(['id' => $student_id]);
        $student_data = $student_stmt->fetch(PDO::FETCH_ASSOC);

        switch ($action) {
            case 'change_package':
                $new_package = $_POST['new_package'];
                $old_package = $student_data['package_selected'];
                
                // Update student package
                $stmt = $pdo->prepare("UPDATE students SET package_selected = :package WHERE id = :id");
                $stmt->execute(['package' => $new_package, 'id' => $student_id]);
                
                // Handle subject updates based on package
                $allowed_subjects = 0;
                switch($new_package) {
                    case 'Basic':
                        $allowed_subjects = 1;
                        break;
                    case 'Standard':
                        $allowed_subjects = 2;
                        break;
                    case 'Premium':
                        $allowed_subjects = 4;
                        break;
                }
                
                // Get current enrollments
                $enrollment_stmt = $pdo->prepare("SELECT course_id FROM enrollments WHERE user_id = :user_id");
                $enrollment_stmt->execute(['user_id' => $student_id]);
                $current_enrollments = $enrollment_stmt->fetchAll(PDO::FETCH_COLUMN);
                
                // If student has more subjects than allowed by new package, keep the first ones
                if (count($current_enrollments) > $allowed_subjects) {
                    $subjects_to_keep = array_slice($current_enrollments, 0, $allowed_subjects);
                    
                    // Delete excess enrollments
                    $placeholders = str_repeat('?,', count($subjects_to_keep) - 1) . '?';
                    $delete_stmt = $pdo->prepare("DELETE FROM enrollments WHERE user_id = ? AND course_id NOT IN ($placeholders)");
                    $delete_stmt->execute(array_merge([$student_id], $subjects_to_keep));
                    
                    // Update subjects JSON in students table
                    $course_stmt = $pdo->prepare("SELECT course_name FROM courses WHERE id IN ($placeholders)");
                    $course_stmt->execute($subjects_to_keep);
                    $subject_names = $course_stmt->fetchAll(PDO::FETCH_COLUMN);
                    
                    $update_stmt = $pdo->prepare("UPDATE students SET subjects = :subjects WHERE id = :id");
                    $update_stmt->execute([
                        'subjects' => json_encode($subject_names),
                        'id' => $student_id
                    ]);
                }
                
                // Log the package change in payments table
                $stmt = $pdo->prepare("INSERT INTO payments (student_id, package, amount, payment_method, status, transaction_id) 
                                      VALUES (:student_id, :package, 0.00, 'admin_change', 'Completed', :transaction_id)");
                $transaction_id = 'ADMIN-PKG-' . time() . '-' . $student_id;
                $stmt->execute([
                    'student_id' => $student_id,
                    'package' => $new_package,
                    'transaction_id' => $transaction_id
                ]);
                
                // Send notification to student
                $notification_message = "Your package has been changed from " . $old_package . " to " . $new_package . " by administrator.";
                sendStudentNotification($pdo, $student_id, 'general', $notification_message);
                
                $success_message = "Package updated to " . $new_package . " successfully! Student has been notified.";
                break;

            case 'change_package_with_subjects':
                $new_package = $_POST['new_package'];
                $selected_subjects = $_POST['selected_subjects'] ?? [];
                $old_package = $student_data['package_selected'];
                
                // Validate subject count based on package
                $max_subjects = $new_package === 'Basic' ? 1 : ($new_package === 'Standard' ? 2 : 4);
                
                if (count($selected_subjects) > $max_subjects) {
                    $error_message = "Too many subjects selected for $new_package package. Maximum allowed: $max_subjects";
                    break;
                }
                
                // Update package
                $stmt = $pdo->prepare("UPDATE students SET package_selected = :package WHERE id = :id");
                $stmt->execute(['package' => $new_package, 'id' => $student_id]);
                
                // Update enrollments
                $pdo->prepare("DELETE FROM enrollments WHERE user_id = :user_id")->execute(['user_id' => $student_id]);
                
                foreach($selected_subjects as $course_id) {
                    $course_stmt = $pdo->prepare("SELECT course_name FROM courses WHERE id = :id");
                    $course_stmt->execute(['id' => $course_id]);
                    $course_name = $course_stmt->fetchColumn();
                    
                    $enroll_stmt = $pdo->prepare("INSERT INTO enrollments (user_id, course_id, course_name) VALUES (:user_id, :course_id, :course_name)");
                    $enroll_stmt->execute([
                        'user_id' => $student_id,
                        'course_id' => $course_id,
                        'course_name' => $course_name
                    ]);
                }
                
                // Update subjects JSON
                $subject_names = [];
                foreach($selected_subjects as $course_id) {
                    $course_stmt = $pdo->prepare("SELECT course_name FROM courses WHERE id = :id");
                    $course_stmt->execute(['id' => $course_id]);
                    $subject_names[] = $course_stmt->fetchColumn();
                }
                
                $update_stmt = $pdo->prepare("UPDATE students SET subjects = :subjects WHERE id = :id");
                $update_stmt->execute([
                    'subjects' => json_encode($subject_names),
                    'id' => $student_id
                ]);
                
                // Log the package change in payments table
                $stmt = $pdo->prepare("INSERT INTO payments (student_id, package, amount, payment_method, status, transaction_id) 
                                      VALUES (:student_id, :package, 0.00, 'admin_change', 'Completed', :transaction_id)");
                $transaction_id = 'ADMIN-PKG-' . time() . '-' . $student_id;
                $stmt->execute([
                    'student_id' => $student_id,
                    'package' => $new_package,
                    'transaction_id' => $transaction_id
                ]);
                
                // Send notification to student
                $notification_message = "Your package has been changed from " . $old_package . " to " . $new_package . " by administrator with updated subject selections.";
                sendStudentNotification($pdo, $student_id, 'general', $notification_message);
                
                $success_message = "Package updated to " . $new_package . " with selected subjects successfully! Student has been notified.";
                break;

            case 'renew':
                // Get current subscription details
                $stmt = $pdo->prepare("SELECT subscription_end_date, subscription_status, package_selected FROM students WHERE id = :id");
                $stmt->execute(['id' => $student_id]);
                $sub = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($sub) {
                    $current_end = new DateTime($sub['subscription_end_date'] ?? date('Y-m-d'));
                    $now = new DateTime();
                    
                    // Calculate new end date
                    if ($current_end < $now || $sub['subscription_status'] === 'expired') {
                        $new_end = (clone $now)->modify('+30 days');
                    } else {
                        $new_end = (clone $current_end)->modify('+30 days');
                    }

                    // Update subscription
                    $stmt = $pdo->prepare("UPDATE students SET 
                        subscription_start_date = IF(subscription_status IN ('expired', 'cancelled'), CURDATE(), subscription_start_date),
                        subscription_end_date = :new_end,
                        subscription_status = 'active',
                        cancellation_requested_at = NULL
                        WHERE id = :id");
                    $stmt->execute([
                        'new_end' => $new_end->format('Y-m-d'),
                        'id' => $student_id
                    ]);
                    
                    // Log renewal in payments
                    $package_prices = [
                        'Basic' => 0.00,
                        'Standard' => 699.00,
                        'Premium' => 1199.00
                    ];
                    
                    $amount = $package_prices[$sub['package_selected']] ?? 0.00;
                    
                    $stmt = $pdo->prepare("INSERT INTO payments (student_id, package, amount, payment_method, status, transaction_id) 
                                          VALUES (:student_id, :package, :amount, 'admin_renewal', 'Completed', :transaction_id)");
                    $transaction_id = 'ADMIN-RENEW-' . time() . '-' . $student_id;
                    $stmt->execute([
                        'student_id' => $student_id,
                        'package' => $sub['package_selected'],
                        'amount' => $amount,
                        'transaction_id' => $transaction_id
                    ]);
                    
                    // Send notification to student
                    $notification_message = "Your " . $sub['package_selected'] . " subscription has been renewed until " . $new_end->format('M d, Y') . " by administrator.";
                    sendStudentNotification($pdo, $student_id, 'general', $notification_message);
                    
                    $success_message = "Subscription renewed successfully until " . $new_end->format('M d, Y') . "! Student has been notified.";
                } else {
                    $error_message = "Student not found.";
                }
                break;

            case 'cancel':
                $stmt = $pdo->prepare("UPDATE students SET 
                    subscription_status = 'cancelled', 
                    cancellation_requested_at = NOW() 
                    WHERE id = :id");
                $stmt->execute(['id' => $student_id]);
                
                // Log cancellation
                $stmt = $pdo->prepare("INSERT INTO payments (student_id, package, amount, payment_method, status, transaction_id) 
                                      VALUES (:student_id, 'Cancelled', 0.00, 'admin_cancellation', 'Completed', :transaction_id)");
                $transaction_id = 'ADMIN-CANCEL-' . time() . '-' . $student_id;
                $stmt->execute([
                    'student_id' => $student_id,
                    'transaction_id' => $transaction_id
                ]);
                
                // Send notification to student
                $notification_message = "Your subscription has been cancelled by administrator. You will retain access until your current subscription period ends.";
                sendStudentNotification($pdo, $student_id, 'general', $notification_message);
                
                $success_message = "Subscription cancelled successfully! Student has been notified.";
                break;

            case 'extend':
                $extension_days = $_POST['extension_days'] ?? 30;
                $stmt = $pdo->prepare("SELECT subscription_end_date, package_selected FROM students WHERE id = :id");
                $stmt->execute(['id' => $student_id]);
                $student = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($student) {
                    $current_end = new DateTime($student['subscription_end_date']);
                    $new_end = $current_end->modify("+$extension_days days");
                    
                    $stmt = $pdo->prepare("UPDATE students SET subscription_end_date = :new_end WHERE id = :id");
                    $stmt->execute([
                        'new_end' => $new_end->format('Y-m-d'),
                        'id' => $student_id
                    ]);
                    
                    // Send notification to student
                    $notification_message = "Your subscription has been extended by " . $extension_days . " days. New end date: " . $new_end->format('M d, Y') . ".";
                    sendStudentNotification($pdo, $student_id, 'general', $notification_message);
                    
                    $success_message = "Subscription extended by $extension_days days until " . $new_end->format('M d, Y') . "! Student has been notified.";
                }
                break;

            case 'delete':
                try {
                    // Get student name for confirmation message
                    $student_stmt = $pdo->prepare("SELECT first_name, surname FROM students WHERE id = :id");
                    $student_stmt->execute(['id' => $student_id]);
                    $student_data = $student_stmt->fetch(PDO::FETCH_ASSOC);
                    $student_name = $student_data ? $student_data['first_name'] . ' ' . $student_data['surname'] : 'Unknown Student';

                    // Send notification before deletion
                    $notification_message = "Your account has been permanently deleted from the NovaTech system by administrator.";
                    sendStudentNotification($pdo, $student_id, 'general', $notification_message);
                    
                    // Define tables and their foreign key columns
                    $related_tables = [
                        'payments' => 'student_id',
                        'enrollments' => 'user_id',
                        'student_learning_styles' => 'student_id',
                        'support_cases' => 'student_id',
                        'tutor_requests' => 'student_id',
                        'group_members' => 'user_id',
                        'notifications' => 'user_id',
                        'direct_messages' => 'sender_id',
                        'direct_messages' => 'receiver_id'
                    ];
                    
                    // Delete related records first (maintain referential integrity)
                    foreach ($related_tables as $table => $column) {
                        try {
                            $delete_stmt = $pdo->prepare("DELETE FROM $table WHERE $column = :id");
                            $delete_stmt->execute(['id' => $student_id]);
                        } catch (Exception $e) {
                            // Log error but continue with other deletions
                            error_log("Error deleting from $table: " . $e->getMessage());
                            // Continue with next table
                        }
                    }
                    
                    // Finally delete the student
                    $stmt = $pdo->prepare("DELETE FROM students WHERE id = :id");
                    $stmt->execute(['id' => $student_id]);
                    
                    // Check if student was actually deleted
                    if ($stmt->rowCount() > 0) {
                        $success_message = "Student '$student_name' permanently deleted successfully!";
                    } else {
                        $error_message = "Student not found or already deleted.";
                    }
                    
                } catch (Exception $e) {
                    $error_message = "Error deleting student: " . $e->getMessage();
                    error_log("Delete student error: " . $e->getMessage());
                }
                break;

            case 'force_active':
                $stmt = $pdo->prepare("UPDATE students SET 
                    subscription_status = 'active',
                    subscription_start_date = CURDATE(),
                    subscription_end_date = DATE_ADD(CURDATE(), INTERVAL 30 DAY),
                    cancellation_requested_at = NULL
                    WHERE id = :id");
                $stmt->execute(['id' => $student_id]);
                
                // Send notification to student
                $notification_message = "Your subscription has been activated for 30 days by administrator. New end date: " . date('M d, Y', strtotime('+30 days')) . ".";
                sendStudentNotification($pdo, $student_id, 'general', $notification_message);
                
                $success_message = "Subscription force-activated for 30 days! Student has been notified.";
                break;
        }
    } catch (Exception $e) {
        $error_message = "Error performing action: " . $e->getMessage();
    }
}

// Handle search and filters
$search = $_GET['search'] ?? '';
$package_filter = $_GET['package_filter'] ?? '';
$status_filter = $_GET['status_filter'] ?? '';

// Build query with filters
$query = "SELECT 
    s.id, s.first_name, s.surname, s.email, 
    s.package_selected, s.subscription_status, 
    s.subscription_start_date, s.subscription_end_date,
    s.created_at,
    (SELECT COUNT(*) FROM payments p WHERE p.student_id = s.id AND p.status = 'Completed') as payment_count,
    (SELECT SUM(amount) FROM payments p WHERE p.student_id = s.id AND p.status = 'Completed') as total_paid
FROM students s 
WHERE 1=1";

$params = [];

if (!empty($search)) {
    $query .= " AND (s.first_name LIKE :search OR s.surname LIKE :search OR s.email LIKE :search)";
    $params['search'] = "%$search%";
}

if (!empty($package_filter) && $package_filter !== 'all') {
    $query .= " AND s.package_selected = :package";
    $params['package'] = $package_filter;
}

if (!empty($status_filter) && $status_filter !== 'all') {
    $query .= " AND s.subscription_status = :status";
    $params['status'] = $status_filter;
}

$query .= " ORDER BY s.created_at DESC";

// Fetch students with filters
$students = [];
try {
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $students = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $error_message = "Error fetching students: " . $e->getMessage();
}

// Get statistics for dashboard
try {
    $stats_stmt = $pdo->query("
        SELECT 
            COUNT(*) as total_students,
            SUM(CASE WHEN subscription_status = 'active' THEN 1 ELSE 0 END) as active_subscriptions,
            SUM(CASE WHEN subscription_status = 'expired' THEN 1 ELSE 0 END) as expired_subscriptions,
            SUM(CASE WHEN subscription_status = 'cancelled' THEN 1 ELSE 0 END) as cancelled_subscriptions,
            SUM(CASE WHEN package_selected = 'Premium' THEN 1 ELSE 0 END) as premium_count,
            SUM(CASE WHEN package_selected = 'Standard' THEN 1 ELSE 0 END) as standard_count,
            SUM(CASE WHEN package_selected = 'Basic' THEN 1 ELSE 0 END) as basic_count
        FROM students
    ");
    $stats = $stats_stmt->fetch(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $stats = [];
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Packages - NovaTech FET College</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/3.9.1/chart.min.js"></script>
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
        .dashboard-card { 
            transition: transform 0.3s ease, box-shadow 0.3s ease; 
            backdrop-filter: blur(10px);
        }
        .dashboard-card:hover { 
            transform: translateY(-5px); 
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.15); 
        }
        .sidebar { transition: all 0.3s ease; }
        .stat-card {
            background: linear-gradient(135deg, rgba(255,255,255,0.1), rgba(255,255,255,0.05));
            border: 1px solid rgba(255,255,255,0.1);
            backdrop-filter: blur(10px);
        }
        .metric-trend { animation: pulse 2s infinite; }
        @keyframes pulse {
            0%, 100% { opacity: 1; }
            50% { opacity: 0.7; }
        }
        @media (max-width: 768px) {
            .sidebar { position: fixed; left: -300px; z-index: 1000; height: 100vh; }
            .sidebar.active { left: 0; }
            .overlay { display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background-color: rgba(0, 0, 0, 0.5); z-index: 999; }
            .overlay.active { display: block; }
        }
        .notification-dot {
            animation: bounce 1s infinite;
        }
        @keyframes bounce {
            0%, 20%, 50%, 80%, 100% { transform: translateY(0); }
            40% { transform: translateY(-10px); }
            60% { transform: translateY(-5px); }
        }
        .active-nav-item {
            background-color: var(--gold) !important;
            color: var(--navy) !important;
        }
        .status-active { background-color: #dcfce7; color: #166534; }
        .status-expired { background-color: #fee2e2; color: #991b1b; }
        .status-cancelled { background-color: #fef3c7; color: #92400e; }
        .status-pending { background-color: #e0e7ff; color: #3730a3; }
    </style>
</head>
<body class="bg-beige">
    <!-- Overlay for mobile sidebar -->
    <div class="overlay" id="overlay"></div>
    
    <!-- Sidebar -->
    <div class="sidebar bg-navy text-white w-64 fixed h-screen overflow-y-auto" id="sidebar">
        <div class="p-6">
            <div class="flex items-center justify-between mb-10">
                <div class="flex items-center">
                    <img src="Images/ChatGPT Image Sep 15, 2025, 08_43_22 PM.png" alt="NovaTech Logo" class="h-10 w-auto"/>
                    <span class="ml-3 text-xl font-bold">NovaTech FET <span class="text-gold">College</span></span>
                </div>
                <button class="text-white md:hidden" id="closeSidebar">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            
            <!-- Admin Profile -->
            <div class="mb-8 p-4 bg-white bg-opacity-10 rounded-lg">
                <div class="flex items-center">
                    <div class="w-12 h-12 bg-gold rounded-full flex items-center justify-center mr-3">
                        <span class="text-navy font-bold">AD</span>
                    </div>
                    <div>
                        <h3 class="font-semibold">Admin Panel</h3>
                        <p class="text-sm mt-1 text-gold">System Administrator</p>
                    </div>
                </div>
            </div>
            
            <!-- ADMIN SIDEBAR NAVIGATION -->
            <nav>
                <ul class="space-y-2">
                    <li><a href="admin_dashboard.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10"><i class="fas fa-tachometer-alt mr-3"></i> Dashboard</a></li>
                    <li><a href="user_management.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10"><i class="fas fa-users mr-3"></i> User Management</a></li>
					<li><a href="master-timetable.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10"><i class="fas fa-calendar-alt mr-3"></i> Master Timetable</a></li>
                    <li><a href="admin_Course_Content.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10"><i class="fas fa-book mr-3"></i> Course & Content</a></li>
                    <li><a href="package_management.php" class="flex items-center p-2 rounded-lg active-nav-item"><i class="fas fa-box mr-3"></i> Package Management</a></li>
					<li><a href="admin_support_cases.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10"><i class="fas fa-headset mr-3"></i> Support Cases</a></li>
                    <li><a href="admin_communications.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10"><i class="fas fa-chart-line mr-3"></i> NovaTechMail</a></li>
                    <li><a href="admin_analytics.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10"><i class="fas fa-server mr-3"></i> Analytics & Reports</a></li>
                    <li><a href="admin_announcements.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10"><i class="fas fa-bullhorn mr-3"></i> Announcements</a></li>
                    <li><a href="admin_settings.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10"><i class="fas fa-cog mr-3"></i> Settings</a></li>
                    <li><a href="logout.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10"><i class="fas fa-sign-out-alt mr-3"></i> Logout</a></li>
                </ul>
            </nav>
        </div>
    </div>

    <!-- Main Content -->
    <div class="md:ml-64">
        <!-- Top Navigation -->
        <header class="bg-white shadow-md relative z-50">
            <div class="container mx-auto px-6 py-4">
                <div class="flex items-center justify-between">
                    <button class="text-navy md:hidden" id="menuButton">
                        <i class="fas fa-bars"></i>
                    </button>
                    <h1 class="text-xl font-bold text-navy">Manage Packages</h1>
                    <div class="flex items-center space-x-4">
                        
                   
                        <!-- Admin Profile -->
                        <div class="hidden md:block">
                            <div class="flex items-center">
                                <div class="w-8 h-8 bg-gold rounded-full flex items-center justify-center mr-2">
                                    <span class="text-navy font-bold text-sm">AD</span>
                                </div>
                                <span class="text-navy">System Admin</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </header>

        <!-- Main Content Area -->
        <main class="container mx-auto px-6 py-8">
            <?php if ($error_message): ?>
                <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-6">
                    <?php echo $error_message; ?>
                </div>
            <?php endif; ?>
            <?php if ($success_message): ?>
                <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded mb-6">
                    <?php echo $success_message; ?>
                </div>
            <?php endif; ?>

            <!-- Statistics Cards -->
            <div class="grid grid-cols-1 md:grid-cols-4 gap-6 mb-8">
                <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-gray-500 text-sm">Total Students</p>
                            <p class="text-2xl font-bold text-navy"><?php echo $stats['total_students'] ?? 0; ?></p>
                        </div>
                        <div class="w-12 h-12 bg-blue-100 rounded-full flex items-center justify-center">
                            <i class="fas fa-users text-blue-600"></i>
                        </div>
                    </div>
                </div>
                
                <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-gray-500 text-sm">Active Subscriptions</p>
                            <p class="text-2xl font-bold text-green-600"><?php echo $stats['active_subscriptions'] ?? 0; ?></p>
                        </div>
                        <div class="w-12 h-12 bg-green-100 rounded-full flex items-center justify-center">
                            <i class="fas fa-check-circle text-green-600"></i>
                        </div>
                    </div>
                </div>
                
                <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-gray-500 text-sm">Premium Users</p>
                            <p class="text-2xl font-bold text-purple-600"><?php echo $stats['premium_count'] ?? 0; ?></p>
                        </div>
                        <div class="w-12 h-12 bg-purple-100 rounded-full flex items-center justify-center">
                            <i class="fas fa-crown text-purple-600"></i>
                        </div>
                    </div>
                </div>
                
                <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-gray-500 text-sm">Revenue (This Month)</p>
<p class="text-2xl font-bold text-gold">R 
    <?php 
    // Get ACTUAL revenue for current month - SIMPLIFIED & ACCURATE
    try {
        $revenue_stmt = $pdo->query("
            SELECT COALESCE(SUM(amount), 0) as revenue
            FROM payments 
            WHERE status = 'Completed' 
            AND MONTH(created_at) = MONTH(CURDATE()) 
            AND YEAR(created_at) = YEAR(CURDATE())
            AND amount > 0
        ");
        $revenue = $revenue_stmt->fetch(PDO::FETCH_ASSOC);
        echo number_format($revenue['revenue'] ?? 0, 2);
    } catch (Exception $e) {
        echo "0.00";
    }
    ?>
</p>
                        </div>
                        <div class="w-12 h-12 bg-yellow-100 rounded-full flex items-center justify-center">
                            <i class="fas fa-credit-card text-yellow-600"></i>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Search and Filters -->
            <div class="bg-white rounded-xl shadow-lg p-6 mb-8">
                <div class="flex flex-col md:flex-row justify-between items-start md:items-center gap-4">
                    <h2 class="text-xl font-bold text-navy">Student Subscriptions</h2>
                    <form method="GET" class="flex flex-col md:flex-row gap-3 w-full md:w-auto items-stretch md:items-center">
                        <input type="text" name="search" placeholder="Search students..." 
                               value="<?php echo htmlspecialchars($search); ?>"
                               class="border rounded-lg px-4 py-2 w-full md:w-64 text-sm">
                        <select name="package_filter" class="border rounded-lg px-3 py-2 text-sm">
                            <option value="all" <?php echo $package_filter === 'all' ? 'selected' : ''; ?>>All Packages</option>
                            <option value="Basic" <?php echo $package_filter === 'Basic' ? 'selected' : ''; ?>>Basic</option>
                            <option value="Standard" <?php echo $package_filter === 'Standard' ? 'selected' : ''; ?>>Standard</option>
                            <option value="Premium" <?php echo $package_filter === 'Premium' ? 'selected' : ''; ?>>Premium</option>
                        </select>
                        <select name="status_filter" class="border rounded-lg px-3 py-2 text-sm">
                            <option value="all" <?php echo $status_filter === 'all' ? 'selected' : ''; ?>>All Status</option>
                            <option value="active" <?php echo $status_filter === 'active' ? 'selected' : ''; ?>>Active</option>
                            <option value="expired" <?php echo $status_filter === 'expired' ? 'selected' : ''; ?>>Expired</option>
                            <option value="cancelled" <?php echo $status_filter === 'cancelled' ? 'selected' : ''; ?>>Cancelled</option>
                            <option value="pending" <?php echo $status_filter === 'pending' ? 'selected' : ''; ?>>Pending</option>
                        </select>
                        <div class="flex gap-2">
                            <button type="submit" class="bg-navy text-white px-4 py-2 rounded-lg hover:bg-blue-800 transition text-sm whitespace-nowrap">
                                <i class="fas fa-search mr-1"></i>Filter
                            </button>
                            <a href="package_management.php" class="bg-gray-500 text-white px-4 py-2 rounded-lg hover:bg-gray-600 transition text-sm whitespace-nowrap text-center">
                                <i class="fas fa-refresh mr-1"></i>Reset
                            </a>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Subscriptions Table -->
            <div class="bg-white rounded-xl shadow-lg overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="w-full min-w-max">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Student</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Contact</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Package</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Subscription Period</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Payments</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200">
                            <?php foreach ($students as $student): 
                                $days_remaining = 0;
                                if ($student['subscription_end_date']) {
                                    $end_date = new DateTime($student['subscription_end_date']);
                                    $today = new DateTime();
                                    $days_remaining = $today->diff($end_date)->days;
                                    $days_remaining = $end_date > $today ? $days_remaining : -$days_remaining;
                                }
                            ?>
                            <tr class="hover:bg-gray-50">
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <div class="flex items-center">
                                        <div class="w-10 h-10 bg-gold rounded-full flex items-center justify-center mr-3">
                                            <span class="text-navy font-bold text-sm">
                                                <?php echo strtoupper(substr($student['first_name'] ?? '', 0, 1) . substr($student['surname'] ?? '', 0, 1)); ?>
                                            </span>
                                        </div>
                                        <div>
                                            <div class="text-sm font-medium text-navy">
                                                <?php echo htmlspecialchars(($student['first_name'] ?? '') . ' ' . ($student['surname'] ?? '')); ?>
                                            </div>
                                            <div class="text-xs text-gray-500">ID: <?php echo $student['id']; ?></div>
                                        </div>
                                    </div>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <div class="text-sm text-gray-900"><?php echo htmlspecialchars($student['email']); ?></div>
                                    <div class="text-xs text-gray-500">Joined: <?php echo date('M d, Y', strtotime($student['created_at'])); ?></div>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <span class="px-3 py-1 inline-flex text-sm leading-5 font-semibold rounded-full 
                                        <?php 
                                        $package = $student['package_selected'] ?? '';
                                        echo $package === 'Premium' ? 'bg-purple-100 text-purple-800' :
                                             ($package === 'Standard' ? 'bg-blue-100 text-blue-800' : 'bg-green-100 text-green-800');
                                        ?>">
                                        <i class="fas 
                                            <?php 
                                            if ($package === 'Premium') {
                                                echo 'fa-crown';
                                            } elseif ($package === 'Standard') {
                                                echo 'fa-star';
                                            } else {
                                                echo 'fa-user';
                                            }
                                            ?> 
                                            mr-1"></i>
                                        <?php echo htmlspecialchars($package); ?>
                                    </span>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <div class="flex flex-col gap-1">
                                        <span class="px-3 py-1 inline-flex text-sm leading-5 font-semibold rounded-full 
                                            status-<?php echo $student['subscription_status'] ?? 'pending'; ?>">
                                            <?php echo htmlspecialchars(ucfirst($student['subscription_status'] ?? 'N/A')); ?>
                                        </span>
                                        <?php if ($student['subscription_status'] === 'active' && $days_remaining >= 0): ?>
                                            <span class="text-xs text-gray-500">
                                                <?php echo $days_remaining; ?> days remaining
                                            </span>
                                        <?php elseif ($student['subscription_status'] === 'expired'): ?>
                                            <span class="text-xs text-red-500">
                                                Expired <?php echo abs($days_remaining); ?> days ago
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                    <div class="flex flex-col">
                                        <span>Start: <?php echo $student['subscription_start_date'] ? date('M d, Y', strtotime($student['subscription_start_date'])) : 'N/A'; ?></span>
                                        <span>End: <?php echo $student['subscription_end_date'] ? date('M d, Y', strtotime($student['subscription_end_date'])) : 'N/A'; ?></span>
                                    </div>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                    <div class="flex flex-col">
                                        <span>Count: <?php echo $student['payment_count'] ?? 0; ?></span>
                                        <span>Total: R<?php echo number_format($student['total_paid'] ?? 0, 2); ?></span>
                                    </div>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                    <div class="flex flex-col space-y-2">
<!-- Change Package with Subject Selection -->
<div class="mb-2">
    <form method="POST" class="inline">
        <input type="hidden" name="action" value="change_package_with_subjects">
        <input type="hidden" name="student_id" value="<?php echo $student['id']; ?>">
        
        <select name="new_package" class="border rounded px-2 py-1 text-xs w-full mb-1" onchange="toggleSubjectSelection(this)">
            <option disabled selected>Change Package</option>
            <option value="Basic">Basic (1 Subject)</option>
            <option value="Standard">Standard (2 Subjects)</option>
            <option value="Premium">Premium (4 Subjects)</option>
        </select>
        
        <div id="subject-selection-<?php echo $student['id']; ?>" class="hidden mt-1">
            <label class="text-xs text-gray-600 mb-1 block">Select Subjects:</label>
            <div class="grid grid-cols-2 gap-1 mb-2">
                <?php
                $available_courses = [
                    1 => 'CAT',
                    2 => 'English', 
                    3 => 'Physical Science',
                    4 => 'Mathematics'
                ];
                
                foreach($available_courses as $id => $name): ?>
                    <label class="flex items-center">
                        <input type="checkbox" name="selected_subjects[]" value="<?php echo $id; ?>" 
                               class="rounded border-gray-300 text-navy focus:ring-navy h-3 w-3">
                        <span class="ml-1 text-xs whitespace-nowrap"><?php echo $name; ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
            
            <button type="submit" class="bg-navy text-white px-3 py-1.5 rounded text-xs w-full hover:bg-blue-800 transition-colors flex items-center justify-center">
                <i class="fas fa-save mr-1.5 text-xs"></i>Update Package
            </button>
        </div>
    </form>
</div>
                                        
                                        <!-- Action Buttons -->
                                        <div class="flex space-x-1 flex-wrap gap-1">
                                            <?php if ($student['subscription_status'] !== 'active'): ?>
                                                <form method="POST" class="inline">
                                                    <input type="hidden" name="action" value="force_active">
                                                    <input type="hidden" name="student_id" value="<?php echo $student['id']; ?>">
                                                    <button type="submit" class="text-green-600 hover:text-green-900 text-xs bg-green-50 px-2 py-1 rounded">
                                                        <i class="fas fa-play mr-1"></i>Activate
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                            
                                            <form method="POST" class="inline">
                                                <input type="hidden" name="action" value="renew">
                                                <input type="hidden" name="student_id" value="<?php echo $student['id']; ?>">
                                                <button type="submit" class="text-blue-600 hover:text-blue-900 text-xs bg-blue-50 px-2 py-1 rounded">
                                                    <i class="fas fa-sync mr-1"></i>Renew
                                                </button>
                                            </form>
                                            
                                            <?php if ($student['subscription_status'] === 'active'): ?>
                                                <form method="POST" class="inline">
                                                    <input type="hidden" name="action" value="cancel">
                                                    <input type="hidden" name="student_id" value="<?php echo $student['id']; ?>">
                                                    <button type="submit" class="text-yellow-600 hover:text-yellow-900 text-xs bg-yellow-50 px-2 py-1 rounded">
                                                        <i class="fas fa-pause mr-1"></i>Cancel
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                            
                                            <!-- Extend Subscription -->
                                            <form method="POST" class="inline">
                                                <input type="hidden" name="action" value="extend">
                                                <input type="hidden" name="student_id" value="<?php echo $student['id']; ?>">
                                                <select name="extension_days" onchange="this.form.submit()" class="text-xs border rounded px-1 py-1">
                                                    <option disabled selected>Extend</option>
                                                    <option value="7">+7 days</option>
                                                    <option value="30">+30 days</option>
                                                    <option value="90">+90 days</option>
                                                    <option value="365">+1 year</option>
                                                </select>
                                            </form>
                                            
                                            <!-- View Payments -->
                                            <a href="view_payments.php?student_id=<?php echo $student['id']; ?>" 
                                               class="text-purple-600 hover:text-purple-900 text-xs bg-purple-50 px-2 py-1 rounded inline-block">
                                                <i class="fas fa-credit-card mr-1"></i>Payments
                                            </a>
                                            
                                            <!-- Delete Student -->
                                            <form method="POST" class="inline">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="student_id" value="<?php echo $student['id']; ?>">
                                                <button type="submit" 
                                                        onclick="return confirm('WARNING: This will PERMANENTLY delete student <?php echo htmlspecialchars($student['first_name'] . ' ' . $student['surname']); ?> and all their data. This action cannot be undone! Are you sure you want to proceed?');" 
                                                        class="text-red-600 hover:text-red-900 text-xs bg-red-50 px-2 py-1 rounded">
                                                    <i class="fas fa-trash mr-1"></i>Delete
                                                </button>
                                            </form>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (empty($students)): ?>
                            <tr>
                                <td colspan="7" class="px-6 py-8 text-center text-gray-500">
                                    <i class="fas fa-users text-4xl mb-4 text-gray-300"></i>
                                    <p class="text-lg">No students found</p>
                                    <p class="text-sm text-gray-400">Try adjusting your search filters</p>
                                </td>
                            </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                
                <!-- Pagination with Export Button -->
                <div class="bg-white px-4 py-3 flex items-center justify-between border-t border-gray-200 sm:px-6">
                    <div class="flex-1 flex justify-between items-center">
                        <div>
                            <p class="text-sm text-gray-700">
                                Showing <span class="font-medium"><?php echo count($students); ?></span> students
                            </p>
                        </div>
                        <div class="flex space-x-3">
                            <form method="POST" class="inline">
                                <input type="hidden" name="action" value="export_pdf">
                                <button type="submit" class="bg-red-600 text-white px-4 py-2 rounded-lg hover:bg-red-700 transition flex items-center">
                                    <i class="fas fa-file-pdf mr-2"></i> Export PDF Report
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </main>
    </div>

    <script>
        // Mobile sidebar toggle
        const menuButton = document.getElementById('menuButton');
        const sidebar = document.getElementById('sidebar');
        const overlay = document.getElementById('overlay');
        const closeSidebar = document.getElementById('closeSidebar');

        if (menuButton && sidebar && overlay) {
            menuButton.addEventListener('click', () => {
                sidebar.classList.add('active');
                overlay.classList.add('active');
            });
            
            overlay.addEventListener('click', () => {
                sidebar.classList.remove('active');
                overlay.classList.remove('active');
            });
            
            closeSidebar.addEventListener('click', () => {
                sidebar.classList.remove('active');
                overlay.classList.remove('active');
            });
        }

        // Auto-hide messages
        setTimeout(() => {
            const messages = document.querySelectorAll('.bg-red-100, .bg-green-100');
            messages.forEach(msg => {
                if (msg.style.display !== 'none') {
                    msg.style.opacity = '0';
                    setTimeout(() => msg.style.display = 'none', 50000);
                }
            });
        }, 500000);

        // Confirm destructive actions
        document.addEventListener('DOMContentLoaded', function() {
            const deleteForms = document.querySelectorAll('form[action="delete"]');
            deleteForms.forEach(form => {
                form.addEventListener('submit', function(e) {
                    const studentName = this.closest('tr').querySelector('.text-navy').textContent.trim();
                    if (!confirm(`WARNING: This will PERMANENTLY delete student "${studentName}" and all their data. This action cannot be undone! Are you sure you want to proceed?`)) {
                        e.preventDefault();
                    }
                });
            });
        });

        // Toggle subject selection based on package
        function toggleSubjectSelection(selectElement) {
            const studentId = selectElement.form.querySelector('input[name="student_id"]').value;
            const subjectDiv = document.getElementById('subject-selection-' + studentId);
            
            if (selectElement.value) {
                subjectDiv.classList.remove('hidden');
                
                // Limit checkboxes based on package
                const maxSubjects = selectElement.value === 'Basic' ? 1 : 
                                   selectElement.value === 'Standard' ? 2 : 4;
                
                const checkboxes = subjectDiv.querySelectorAll('input[type="checkbox"]');
                checkboxes.forEach(checkbox => {
                    checkbox.onchange = function() {
                        const checked = subjectDiv.querySelectorAll('input[type="checkbox"]:checked');
                        if (checked.length > maxSubjects) {
                            this.checked = false;
                            alert(`Maximum ${maxSubjects} subject(s) allowed for ${selectElement.value} package`);
                        }
                    };
                });
            } else {
                subjectDiv.classList.add('hidden');
            }
        }
    </script>
</body>
</html>