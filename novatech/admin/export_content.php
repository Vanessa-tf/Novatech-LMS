<?php
// admin/export_content.php
require_once '../includes/config.php';
require_once '../includes/db.php';

// Suppress any output before headers
ob_start();

// Check if admin is logged in
requireRole(ROLE_ADMIN);

$conn = getDatabaseConnection();

// Get filter parameters (same as course_management.php)
$statusFilter = $_GET['status'] ?? 'all';
$categoryFilter = $_GET['category'] ?? 'all';
$courseFilter = $_GET['course'] ?? 'all';
$searchQuery = $_GET['search'] ?? '';

// Build query
$sql = "SELECT sm.*, c.course_name, 
        sm.uploaded_by as uploader_id
        FROM study_materials sm
        LEFT JOIN courses c ON sm.course_id = c.id
        WHERE 1=1";

$params = [];

if ($statusFilter !== 'all') {
    $sql .= " AND sm.status = ?";
    $params[] = $statusFilter;
}

if ($categoryFilter !== 'all') {
    $sql .= " AND sm.category = ?";
    $params[] = $categoryFilter;
}

if ($courseFilter !== 'all') {
    $sql .= " AND sm.course_id = ?";
    $params[] = $courseFilter;
}

if (!empty($searchQuery)) {
    $sql .= " AND (sm.title LIKE ? OR sm.description LIKE ?)";
    $params[] = "%$searchQuery%";
    $params[] = "%$searchQuery%";
}

$sql .= " ORDER BY sm.created_at DESC";

$stmt = $conn->prepare($sql);
$stmt->execute($params);
$materials = $stmt->fetchAll();

// Set headers for CSV download
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="novatech_content_export_' . date('Y-m-d_His') . '.csv"');
header('Pragma: no-cache');
header('Expires: 0');

// Create file pointer connected to output stream
$output = fopen('php://output', 'w');

// Output UTF-8 BOM for Excel compatibility
fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));

// Output column headers
fputcsv($output, [
    'ID',
    'Title',
    'Description',
    'Course',
    'Category',
    'Target Audience',
    'File Name',
    'File Type',
    'File Size (KB)',
    'Downloads',
    'Views',
    'Status',
    'Uploaded By (ID)',
    'Created Date',
    'Last Updated',
    'File Path'
]);

// Output data rows
foreach ($materials as $material) {
    fputcsv($output, [
        $material['id'],
        $material['title'],
        $material['description'] ?? '',
        $material['course_name'],
        ucwords(str_replace('_', ' ', $material['category'])),
        ucfirst($material['target_audience']),
        $material['file_name'],
        strtoupper($material['file_type']),
        number_format($material['file_size'] / 1024, 2),
        $material['download_count'],
        $material['view_count'],
        ucfirst($material['status']),
        $material['uploader_id'],
        date('Y-m-d H:i:s', strtotime($material['created_at'])),
        date('Y-m-d H:i:s', strtotime($material['updated_at'])),
        $material['file_path']
    ]);
}

// Close file pointer
fclose($output);

// Log the export action
try {
    $logStmt = $conn->prepare("
        INSERT INTO admin_logs (admin_id, action_type, target_type, target_id, details, created_at)
        VALUES (?, 'export', 'content', ?, ?, NOW())
    ");
    $logStmt->execute([
        $_SESSION['user_id'],
        count($materials),
        "Exported " . count($materials) . " content items with filters: status=$statusFilter, category=$categoryFilter, course=$courseFilter"
    ]);
} catch (PDOException $e) {
    error_log("Export log error: " . $e->getMessage());
}

exit();
?>