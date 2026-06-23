<?php
session_start();
header('Content-Type: application/json');

// Connect to database
$host = 'localhost';
$dbname = 'novatech_db';
$username = 'root';
$password = '';
try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    echo json_encode(['success' => false, 'message' => 'Database connection failed']);
    exit;
}

$data = json_decode(file_get_contents('php://input'), true);
if (!isset($data['username']) || !isset($data['password'])) {
    echo json_encode(['success' => false, 'message' => 'Missing login credentials']);
    exit;
}

$username = trim($data['username']);
$password = $data['password'];

// Check for ADMIN login from admins table FIRST
if (filter_var($username, FILTER_VALIDATE_EMAIL)) {
    // Check by email
    $stmt = $pdo->prepare("SELECT id, first_name, surname, username, password, status FROM admins WHERE email = :email");
    $stmt->execute([':email' => $username]);
    $admin = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($admin && $admin['status'] === 'active' && password_verify($password, $admin['password'])) {
        $_SESSION['user_id'] = $admin['id'];
        $_SESSION['role'] = 'admin';
        $_SESSION['first_name'] = $admin['first_name'];
        $_SESSION['last_name'] = $admin['surname'];
        $_SESSION['username'] = $admin['username'];
        echo json_encode([
            'success' => true,
            'user_type' => 'admin',
            'user_id' => $admin['id'],
            'user_name' => $admin['first_name'] . ' ' . $admin['surname']
        ]);
        exit;
    }
} else {
    // Check by username
    $stmt = $pdo->prepare("SELECT id, first_name, surname, username, password, status FROM admins WHERE username = :username");
    $stmt->execute([':username' => $username]);
    $admin = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($admin && $admin['status'] === 'active' && password_verify($password, $admin['password'])) {
        $_SESSION['user_id'] = $admin['id'];
        $_SESSION['role'] = 'admin';
        $_SESSION['first_name'] = $admin['first_name'];
        $_SESSION['last_name'] = $admin['surname'];
        $_SESSION['username'] = $admin['username'];
        echo json_encode([
            'success' => true,
            'user_type' => 'admin',
            'user_id' => $admin['id'],
            'user_name' => $admin['first_name'] . ' ' . $admin['surname']
        ]);
        exit;
    }
}

// Check for CONTENT DEVELOPER
try {
    $stmt = $pdo->prepare("SELECT id, email, first_name, last_name, username, password, status FROM content_developers WHERE (username = :username OR email = :email) AND status = 'active'");
    $stmt->execute([':username' => $username, ':email' => $username]);
    $contentDev = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($contentDev && password_verify($password, $contentDev['password'])) {
        $_SESSION['user_id'] = $contentDev['id'];
        $_SESSION['role'] = 'content';
        $_SESSION['first_name'] = $contentDev['first_name'];
        $_SESSION['last_name'] = $contentDev['last_name'];
        echo json_encode([
            'success' => true,
            'user_type' => 'content',
            'user_id' => $contentDev['id'],
            'user_name' => $contentDev['first_name'] . ' ' . $contentDev['last_name']
        ]);
        exit;
    }
} catch (Exception $e) {}

// Check for TEACHER by username
if (!filter_var($username, FILTER_VALIDATE_EMAIL)) {
    $stmt = $pdo->prepare("SELECT id, first_name, last_name, username, password, status FROM users WHERE username = :username AND role = 'teacher'");
    $stmt->execute([':username' => $username]);
    $teacher = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($teacher && $teacher['status'] === 'active' && password_verify($password, $teacher['password'])) {
        $_SESSION['user_id'] = $teacher['id'];
        $_SESSION['role'] = 'teacher';
        $_SESSION['first_name'] = $teacher['first_name'];
        $_SESSION['last_name'] = $teacher['last_name'];
        echo json_encode([
            'success' => true,
            'user_type' => 'teacher',
            'user_id' => $teacher['id'],
            'user_name' => $teacher['first_name'] . ' ' . $teacher['last_name']
        ]);
        exit;
    }
}

// Check for STUDENT
if (filter_var($username, FILTER_VALIDATE_EMAIL)) {
    $stmt = $pdo->prepare("SELECT id, email, first_name, surname, password, package_selected FROM students WHERE email = :email AND enrollment_confirmed = 1");
    $stmt->execute([':email' => $username]);
    $student = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($student && password_verify($password, $student['password'])) {
        $_SESSION['user_id'] = $student['id'];
        $_SESSION['role'] = 'student';
        $_SESSION['package_selected'] = $student['package_selected'];
        echo json_encode([
            'success' => true,
            'user_type' => 'student',
            'user_id' => $student['id'],
            'user_name' => $student['first_name'] . ' ' . $student['surname']
        ]);
        exit;
    }
}

// Check for PARENT
if (!filter_var($username, FILTER_VALIDATE_EMAIL)) {
    $stmt = $pdo->prepare("
        SELECT f.id, f.student_id, f.email, f.password, s.first_name, s.surname  
        FROM financiers f 
        JOIN students s ON f.student_id = s.id 
        WHERE s.matric_exam_number = :matric_number AND f.role = 'Parent'
    ");
    $stmt->execute([':matric_number' => $username]);
    $parent = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($parent && password_verify($password, $parent['password'])) {
        $_SESSION['user_id'] = $parent['id'];
        $_SESSION['role'] = 'parent';
        echo json_encode([
            'success' => true,
            'user_type' => 'parent',
            'user_id' => $parent['id'],
            'user_name' => $parent['first_name'] . ' ' . $parent['surname'] . ' (Parent)'
        ]);
        exit;
    }
}

echo json_encode([
    'success' => false,
    'message' => 'Invalid username or password. Please try again.'
]);
?>