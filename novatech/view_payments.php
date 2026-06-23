<?php
// session_start(); // Commented out for now
include(__DIR__ . "/includes/db.php");
include(__DIR__ . "/includes/functions.php");

// Enable error display for debugging
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Hardcode admin_id for testing without login
$admin_id = 1;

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

// Get student_id from URL
$student_id = $_GET['student_id'] ?? 0;

if (!$student_id) {
    $error_message = "No student specified.";
}

// Fetch student details
$student = [];
try {
    $stmt = $pdo->prepare("SELECT id, first_name, surname, email, package_selected FROM students WHERE id = :id");
    $stmt->execute(['id' => $student_id]);
    $student = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$student) {
        $error_message = "Student not found.";
    }
} catch (Exception $e) {
    $error_message = "Error fetching student details: " . $e->getMessage();
}

// Handle POP upload
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'upload_pop') {
    $payment_id = $_POST['payment_id'] ?? 0;
    
    if ($payment_id && isset($_FILES['pop_file']) && $_FILES['pop_file']['error'] === UPLOAD_ERR_OK) {
        try {
            $upload_dir = $_SERVER['DOCUMENT_ROOT'] . '/novatech/novatech/uploads/pop_attachments/';
            
            // Create directory if it doesn't exist
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0755, true);
            }
            
            // Check if directory is writable
            if (!is_writable($upload_dir)) {
                throw new Exception("Upload directory is not writable");
            }
            
            $file_extension = pathinfo($_FILES['pop_file']['name'], PATHINFO_EXTENSION);
            $file_name = 'pop_' . $payment_id . '_' . time() . '.' . $file_extension;
            $file_path = $upload_dir . $file_name;
            
            if (move_uploaded_file($_FILES['pop_file']['tmp_name'], $file_path)) {
                // Update payment record with POP attachment
                $stmt = $pdo->prepare("UPDATE payments SET pop_attachment = :pop_attachment WHERE id = :id");
                $stmt->execute([
                    'pop_attachment' => $file_name,
                    'id' => $payment_id
                ]);
                
                $success_message = "Proof of Payment uploaded successfully!";
            } else {
                $error_message = "Failed to upload file. Please try again.";
            }
        } catch (Exception $e) {
            $error_message = "Error uploading file: " . $e->getMessage();
        }
    } else {
        $error_message = "Please select a valid file to upload.";
    }
}

// Handle new payment recording for student-initiated actions (upgrade/downgrade/renew)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && in_array($_POST['action'], ['upgrade_package', 'downgrade_package', 'renew_package'])) {
    try {
        $amount = floatval($_POST['amount']);
        $package = $_POST['package'];
        $status = $_POST['status'] ?? 'Completed';
        $transaction_id = 'STUDENT-' . strtoupper(uniqid());
        $payment_method = 'Credit Card'; // Set payment method to Credit Card for student-initiated actions
        
        // Insert new payment
        $stmt = $pdo->prepare("
            INSERT INTO payments (student_id, transaction_id, package, amount, payment_method, status, created_at)
            VALUES (:student_id, :transaction_id, :package, :amount, :payment_method, :status, NOW())
        ");
        $stmt->execute([
            'student_id' => $student_id,
            'transaction_id' => $transaction_id,
            'package' => $package,
            'amount' => $amount,
            'payment_method' => $payment_method,
            'status' => $status
        ]);
        
        $payment_id = $pdo->lastInsertId();
        
        // Send notification to student
        $action_type = $_POST['action'] === 'upgrade_package' ? 'upgrade' : ($_POST['action'] === 'downgrade_package' ? 'downgrade' : 'renewal');
        $message = "Your " . $action_type . " payment of R" . number_format($amount, 2) . " for the " . $package . " package has been recorded. Status: " . $status;
        sendStudentNotification($pdo, $student_id, 'payment', $message);
        
        $success_message = "Payment recorded successfully!";
        
    } catch (Exception $e) {
        $error_message = "Error recording payment: " . $e->getMessage();
    }
}

// Fetch payments for this student
$payments = [];
$payment_stats = [
    'total_paid' => 0,
    'total_payments' => 0,
    'last_payment' => null
];

try {
    $stmt = $pdo->prepare("
        SELECT 
            p.*,
            s.first_name,
            s.surname,
            s.email
        FROM payments p 
        LEFT JOIN students s ON p.student_id = s.id 
        WHERE p.student_id = :student_id 
        ORDER BY p.created_at DESC
    ");
    $stmt->execute(['student_id' => $student_id]);
    $payments = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Calculate statistics
    if ($payments) {
        $payment_stats['total_payments'] = count($payments);
        $payment_stats['last_payment'] = $payments[0]['created_at'];
        
        foreach ($payments as $payment) {
            if ($payment['status'] === 'Completed') {
                $payment_stats['total_paid'] += $payment['amount'];
            }
        }
    }
} catch (Exception $e) {
    $error_message = "Error fetching payments: " . $e->getMessage();
}

// Handle export functionality
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'export') {
    $export_format = $_POST['export_format'] ?? 'pdf';
    
    try {
        switch ($export_format) {
            case 'pdf':
                exportPaymentsPDF($student_id, $student, $pdo);
                break;
            case 'excel':
                exportPaymentsExcel($student_id, $student, $pdo);
                break;
        }
        exit;
    } catch (Exception $e) {
        $error_message = "Error exporting data: " . $e->getMessage();
    }
}

// PDF Export Function using FPDF
function exportPaymentsPDF($student_id, $student, $pdo) {
    // Include FPDF library
    require_once(__DIR__ . '/includes/libs/fpdf/fpdf.php');
    
    // Create PDF instance
    $pdf = new FPDF();
    $pdf->AddPage();
    
    // Set font
    $pdf->SetFont('Arial', 'B', 16);
    
    // Title
    $pdf->Cell(0, 10, 'Payment History Report', 0, 1, 'C');
    $pdf->Ln(5);
    
    // Student information
    $pdf->SetFont('Arial', '', 12);
    $pdf->Cell(0, 8, 'Student: ' . $student['first_name'] . ' ' . $student['surname'], 0, 1);
    $pdf->Cell(0, 8, 'Email: ' . $student['email'], 0, 1);
    $pdf->Cell(0, 8, 'Student ID: ' . $student_id, 0, 1);
    $pdf->Cell(0, 8, 'Current Package: ' . $student['package_selected'], 0, 1);
    $pdf->Cell(0, 8, 'Generated: ' . date('F j, Y g:i A'), 0, 1);
    $pdf->Ln(10);
    
    // Get payments data
    $stmt = $pdo->prepare("
        SELECT transaction_id, package, amount, payment_method, status, created_at 
        FROM payments 
        WHERE student_id = :student_id 
        ORDER BY created_at DESC
    ");
    $stmt->execute(['student_id' => $student_id]);
    $payments = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Table header
    $pdf->SetFont('Arial', 'B', 10);
    $pdf->SetFillColor(30, 58, 108); // Navy color
    $pdf->SetTextColor(255, 255, 255);
    $pdf->Cell(40, 8, 'Transaction ID', 1, 0, 'C', true);
    $pdf->Cell(25, 8, 'Package', 1, 0, 'C', true);
    $pdf->Cell(25, 8, 'Amount (R)', 1, 0, 'C', true);
    $pdf->Cell(35, 8, 'Payment Method', 1, 0, 'C', true);
    $pdf->Cell(25, 8, 'Status', 1, 0, 'C', true);
    $pdf->Cell(40, 8, 'Date', 1, 1, 'C', true);
    
    // Table rows
    $pdf->SetFont('Arial', '', 9);
    $pdf->SetTextColor(0, 0, 0);
    $pdf->SetFillColor(255, 255, 255);
    
    $total = 0;
    $fill = false;
    
    foreach ($payments as $payment) {
        $total += $payment['amount'];
        
        // Alternate row background
        if ($fill) {
            $pdf->SetFillColor(245, 245, 245);
        } else {
            $pdf->SetFillColor(255, 255, 255);
        }
        
        // Set text color for negative amounts
        if ($payment['amount'] < 0) {
            $pdf->SetTextColor(220, 38, 38); // Red color
        } else {
            $pdf->SetTextColor(0, 0, 0);
        }
        
        // Determine payment method display
        $payment_method = $payment['payment_method'];
        if ($payment['package'] === 'Basic') {
            $payment_method = 'Free';
        } elseif ($payment_method === 'Credit Card') {
            $payment_method = 'Credit Card';
        } elseif (empty($payment_method)) {
            $payment_method = 'Manual';
        } else {
            $payment_method = ucwords(str_replace('_', ' ', $payment_method));
        }
        
        $pdf->Cell(40, 8, $payment['transaction_id'], 1, 0, 'L', $fill);
        $pdf->Cell(25, 8, $payment['package'], 1, 0, 'L', $fill);
        $pdf->Cell(25, 8, number_format($payment['amount'], 2), 1, 0, 'R', $fill);
        $pdf->Cell(35, 8, $payment_method, 1, 0, 'L', $fill);
        $pdf->Cell(25, 8, $payment['status'], 1, 0, 'L', $fill);
        $pdf->Cell(40, 8, date('M j, Y H:i', strtotime($payment['created_at'])), 1, 1, 'L', $fill);
        
        $fill = !$fill;
        $pdf->SetTextColor(0, 0, 0); // Reset text color
    }
    
    // Total row
    $pdf->SetFont('Arial', 'B', 10);
    $pdf->SetFillColor(230, 243, 255);
    
    // Set text color for negative total
    if ($total < 0) {
        $pdf->SetTextColor(220, 38, 38);
    } else {
        $pdf->SetTextColor(0, 0, 0);
    }
    
    $pdf->Cell(65, 8, 'Total Amount:', 1, 0, 'R', true);
    $pdf->Cell(25, 8, 'R ' . number_format($total, 2), 1, 0, 'R', true);
    $pdf->Cell(100, 8, '', 1, 1, 'C', true);
    
    // Footer
    $pdf->Ln(10);
    $pdf->SetFont('Arial', 'I', 8);
    $pdf->SetTextColor(128, 128, 128);
    $pdf->Cell(0, 10, 'Generated by NovaTech FET College Admin System', 0, 1, 'C');
    
    // Output PDF
    $pdf->Output('D', 'payments_' . $student_id . '_' . date('Y-m-d') . '.pdf');
    exit;
}

// Excel Export Function (Simple CSV with .xls extension)
function exportPaymentsExcel($student_id, $student, $pdo) {
    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="payments_' . $student_id . '_' . date('Y-m-d') . '.xls"');
    
    echo "<html>";
    echo "<head>";
    echo "<meta charset='UTF-8'>";
    echo "<style>
        table { border-collapse: collapse; width: 100%; }
        th, td { border: 1px solid #000; padding: 8px; text-align: left; }
        th { background-color: #1e3a6c; color: white; font-weight: bold; }
        .total { font-weight: bold; background-color: #e6f3ff; }
        .negative { color: #dc2626; }
    </style>";
    echo "</head>";
    echo "<body>";
    
    // Title
    echo "<h2>Payment History Report - NovaTech FET College</h2>";
    echo "<p><strong>Student:</strong> " . $student['first_name'] . " " . $student['surname'] . "</p>";
    echo "<p><strong>Email:</strong> " . $student['email'] . "</p>";
    echo "<p><strong>Student ID:</strong> " . $student_id . "</p>";
    echo "<p><strong>Current Package:</strong> " . $student['package_selected'] . "</p>";
    echo "<p><strong>Generated:</strong> " . date('F j, Y g:i A') . "</p>";
    echo "<br>";
    
    // Get payments data
    $stmt = $pdo->prepare("
        SELECT transaction_id, package, amount, payment_method, status, created_at 
        FROM payments 
        WHERE student_id = :student_id 
        ORDER BY created_at DESC
    ");
    $stmt->execute(['student_id' => $student_id]);
    $payments = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Table
    echo "<table>";
    echo "<tr>
        <th>Transaction ID</th>
        <th>Package</th>
        <th>Amount (R)</th>
        <th>Payment Method</th>
        <th>Status</th>
        <th>Date</th>
    </tr>";
    
    $total = 0;
    foreach ($payments as $payment) {
        $amount_style = $payment['amount'] < 0 ? 'style="color: #dc2626;"' : '';
        $total += $payment['amount'];
        
        // Determine payment method display
        $payment_method = $payment['payment_method'];
        if ($payment['package'] === 'Basic') {
            $payment_method = 'Free';
        } elseif ($payment_method === 'Credit Card') {
            $payment_method = 'Credit Card';
        } elseif (empty($payment_method)) {
            $payment_method = 'Manual';
        } else {
            $payment_method = ucwords(str_replace('_', ' ', $payment_method));
        }
        
        echo "<tr>
            <td>" . $payment['transaction_id'] . "</td>
            <td>" . $payment['package'] . "</td>
            <td " . $amount_style . ">" . number_format($payment['amount'], 2) . "</td>
            <td>" . $payment_method . "</td>
            <td>" . $payment['status'] . "</td>
            <td>" . date('M j, Y g:i A', strtotime($payment['created_at'])) . "</td>
        </tr>";
    }
    
    $total_style = $total < 0 ? 'style="color: #dc2626;"' : '';
    echo "<tr class='total'>
        <td colspan='2'><strong>Total Amount:</strong></td>
        <td " . $total_style . "><strong>R " . number_format($total, 2) . "</strong></td>
        <td colspan='3'></td>
    </tr>";
    
    echo "</table>";
    
    echo "<br><br>";
    echo "<div style='font-size: 12px; color: #666;'>";
    echo "<p>Generated by NovaTech FET College Admin System</p>";
    echo "</div>";
    
    echo "</body>";
    echo "</html>";
    exit;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Payment History - NovaTech FET College</title>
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
        .status-completed { background-color: #dcfce7; color: #166534; }
        .status-pending { background-color: #fef3c7; color: #92400e; }
        .status-failed { background-color: #fee2e2; color: #991b1b; }
        .status-refunded { background-color: #dbeafe; color: #1e40af; }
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
                    <div class="w-10 h-10 bg-gold rounded-lg flex items-center justify-center mr-3">
                        <i class="fas fa-graduation-cap text-navy"></i>
                    </div>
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
                    <li><a href="admin_Course_Content.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10"><i class="fas fa-book mr-3"></i> Course & Content</a></li>
                    <li><a href="package_management.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10"><i class="fas fa-box mr-3"></i> Package Management</a></li>
                    <li><a href="view_payments.php" class="flex items-center p-2 rounded-lg active-nav-item"><i class="fas fa-credit-card mr-3"></i> Payment Monitoring</a></li>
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
                    <h1 class="text-xl font-bold text-navy">Payment History</h1>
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

            <!-- Student Information Card -->
            <?php if ($student): ?>
            <div class="bg-white rounded-xl shadow-lg p-6 mb-8">
                <div class="flex flex-col md:flex-row justify-between items-start md:items-center">
                    <div class="flex items-center mb-4 md:mb-0">
                        <div class="w-16 h-16 bg-gold rounded-full flex items-center justify-center mr-4">
                            <span class="text-navy font-bold text-xl">
                                <?php echo strtoupper(substr($student['first_name'] ?? '', 0, 1) . substr($student['surname'] ?? '', 0, 1)); ?>
                            </span>
                        </div>
                        <div>
                            <h2 class="text-2xl font-bold text-navy">
                                <?php echo htmlspecialchars($student['first_name'] . ' ' . $student['surname']); ?>
                            </h2>
                            <p class="text-gray-600"><?php echo htmlspecialchars($student['email']); ?></p>
                            <p class="text-sm text-gray-500">Student ID: <?php echo $student['id']; ?></p>
                        </div>
                    </div>
                    <div class="text-right">
                        <span class="px-4 py-2 inline-flex text-sm leading-5 font-semibold rounded-full 
                            <?php 
                            $package = $student['package_selected'] ?? '';
                            echo $package === 'Premium' ? 'bg-purple-100 text-purple-800' :
                                 ($package === 'Standard' ? 'bg-blue-100 text-blue-800' : 
                                 ($package === 'Basic' ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'));
                            ?>">
                            <i class="fas fa-<?php echo $package === 'Premium' ? 'crown' : ($package === 'Standard' ? 'star' : 'user'); ?> mr-2"></i>
                            <?php echo htmlspecialchars($package); ?> Package
                        </span>
                        <div class="mt-2">
                            <a href="package_management.php" class="text-navy hover:text-blue-800 text-sm">
                                <i class="fas fa-arrow-left mr-1"></i> Back to Package Management
                            </a>
                        </div>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Payment Statistics -->
            <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-8">
                <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-gray-500 text-sm">Total Paid</p>
                            <p class="text-2xl font-bold text-green-600">R <?php echo number_format($payment_stats['total_paid'], 2); ?></p>
                        </div>
                        <div class="w-12 h-12 bg-green-100 rounded-full flex items-center justify-center">
                            <i class="fas fa-money-bill-wave text-green-600"></i>
                        </div>
                    </div>
                </div>
                
                <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-gray-500 text-sm">Total Payments</p>
                            <p class="text-2xl font-bold text-blue-600"><?php echo $payment_stats['total_payments']; ?></p>
                        </div>
                        <div class="w-12 h-12 bg-blue-100 rounded-full flex items-center justify-center">
                            <i class="fas fa-receipt text-blue-600"></i>
                        </div>
                    </div>
                </div>
                
                <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-gray-500 text-sm">Last Payment</p>
                            <p class="text-lg font-bold text-purple-600">
                                <?php echo $payment_stats['last_payment'] ? date('M d, Y', strtotime($payment_stats['last_payment'])) : 'Never'; ?>
                            </p>
                        </div>
                        <div class="w-12 h-12 bg-purple-100 rounded-full flex items-center justify-center">
                            <i class="fas fa-calendar-check text-purple-600"></i>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Payment History -->
            <div class="bg-white rounded-xl shadow-lg overflow-hidden">
                <div class="px-6 py-4 border-b border-gray-200">
                    <h3 class="text-lg font-semibold text-navy">Payment History</h3>
                </div>
                
                <div class="overflow-x-auto">
                    <table class="w-full min-w-max">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Transaction ID</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Package</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Amount</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Payment Method</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Date</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">POP</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200">
                            <?php foreach ($payments as $payment): 
                                // Determine payment method display
                                $payment_method = $payment['payment_method'];
                                if ($payment['package'] === 'Basic') {
                                    $payment_method = 'Free';
                                } elseif ($payment_method === 'Credit Card') {
                                    $payment_method = 'Credit Card';
                                } elseif (empty($payment_method)) {
                                    $payment_method = 'Manual';
                                } else {
                                    $payment_method = ucwords(str_replace('_', ' ', $payment_method));
                                }
                                
                                // Check if this is a manual payment that needs POP
                                $needs_pop = ($payment_method !== 'Credit Card' && $payment_method !== 'Free' && empty($payment['pop_attachment']));
                            ?>
                            <tr class="hover:bg-gray-50">
                                <td class="px-6 py-4 whitespace-nowrap text-sm font-mono text-gray-900">
                                    <?php echo htmlspecialchars($payment['transaction_id'] ?? 'N/A'); ?>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <span class="px-2 py-1 inline-flex text-xs leading-5 font-semibold rounded-full 
                                        <?php 
                                        $package = $payment['package'] ?? '';
                                        echo $package === 'Premium' ? 'bg-purple-100 text-purple-800' :
                                             ($package === 'Standard' ? 'bg-blue-100 text-blue-800' : 
                                             ($package === 'Refund' ? 'bg-red-100 text-red-800' : 'bg-green-100 text-green-800'));
                                        ?>">
                                        <?php echo htmlspecialchars($package); ?>
                                    </span>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm font-medium 
                                    <?php echo ($payment['amount'] < 0) ? 'text-red-600' : 'text-gray-900'; ?>">
                                    R <?php echo number_format($payment['amount'], 2); ?>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                    <?php echo $payment_method; ?>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <span class="px-2 py-1 inline-flex text-xs leading-5 font-semibold rounded-full 
                                        status-<?php echo strtolower($payment['status'] ?? 'pending'); ?>">
                                        <?php echo htmlspecialchars($payment['status']); ?>
                                    </span>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                    <?php echo date('M d, Y H:i', strtotime($payment['created_at'])); ?>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                    <?php if (!empty($payment['pop_attachment'])): ?>
                                        <!-- View POP Attachment -->
                                        <a href="/novatech/novatech/uploads/pop_attachments/<?php echo $payment['pop_attachment']; ?>" 
                                           target="_blank" 
                                           class="text-green-600 hover:text-green-800 text-xs bg-green-50 px-2 py-1 rounded inline-flex items-center">
                                            <i class="fas fa-eye mr-1"></i> View POP
                                        </a>
                                    <?php elseif ($needs_pop): ?>
                                        <!-- Upload POP Form -->
                                        <form method="POST" enctype="multipart/form-data" class="inline">
                                            <input type="hidden" name="action" value="upload_pop">
                                            <input type="hidden" name="payment_id" value="<?php echo $payment['id']; ?>">
                                            <div class="flex items-center space-x-2">
                                                <input type="file" 
                                                       name="pop_file" 
                                                       accept=".pdf,.jpg,.jpeg,.png,.doc,.docx" 
                                                       class="text-xs border rounded px-2 py-1 w-24"
                                                       required>
                                                <button type="submit" 
                                                        class="text-blue-600 hover:text-blue-800 text-xs bg-blue-50 px-2 py-1 rounded inline-flex items-center">
                                                    <i class="fas fa-upload mr-1"></i> Upload
                                                </button>
                                            </div>
                                        </form>
                                    <?php else: ?>
                                        <span class="text-gray-400 text-xs">N/A</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (empty($payments)): ?>
                            <tr>
                                <td colspan="7" class="px-6 py-8 text-center text-gray-500">
                                    <i class="fas fa-credit-card text-4xl mb-4 text-gray-300"></i>
                                    <p class="text-lg">No payment history found</p>
                                    <p class="text-sm text-gray-400">This student hasn't made any payments yet</p>
                                </td>
                            </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Export Options -->
            <div class="mt-6 flex flex-col md:flex-row justify-between items-start md:items-center gap-4">
                <div class="text-sm text-gray-600">
                    <i class="fas fa-info-circle mr-1"></i>
                    Export payment history for record keeping or accounting purposes
                </div>
                <div class="flex space-x-3">
                    <form method="POST" class="inline">
                        <input type="hidden" name="action" value="export">
                        <input type="hidden" name="export_format" value="excel">
                        <button type="submit" class="bg-blue-600 text-white px-4 py-2 rounded-lg hover:bg-blue-700 transition flex items-center">
                            <i class="fas fa-file-excel mr-2"></i> Excel
                        </button>
                    </form>
                    
                    <form method="POST" class="inline">
                        <input type="hidden" name="action" value="export">
                        <input type="hidden" name="export_format" value="pdf">
                        <button type="submit" class="bg-red-600 text-white px-4 py-2 rounded-lg hover:bg-red-700 transition flex items-center">
                            <i class="fas fa-file-pdf mr-2"></i> PDF
                        </button>
                    </form>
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
                    setTimeout(() => msg.style.display = 'none', 500000);
                }
            });
        }, 5000000);
    </script>
</body>
</html>