<?php
session_start();
require_once 'send-email.php';

$servername = "localhost";
$username = "root";
$password = "";
$dbname = "novatech_db";

$conn = new mysqli($servername, $username, $password, $dbname);
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

// Fetch courses
$subjects = [];
$subj_result = $conn->query("SELECT id, course_name FROM courses");
if ($subj_result) {
    while ($row = $subj_result->fetch_assoc()) {
        $subjects[] = $row;
    }
}
$subjectNameToId = [];
foreach ($subjects as $s) {
    $subjectNameToId[$s['course_name']] = $s['id'];
}

// Retroactive assignment sync
function retroactiveAssignUnassignedStudents($conn, $subjectNameToId) {
    $students = $conn->query("SELECT id, subjects FROM students WHERE enrollment_confirmed = 1");
    if (!$students) return;
    while ($student = $students->fetch_assoc()) {
        $student_id = $student['id'];
        $student_subjects = json_decode($student['subjects'], true) ?: [];
        foreach ($student_subjects as $subj) {
            if (!isset($subjectNameToId[$subj])) continue;
            $course_id = $subjectNameToId[$subj];
            $assigned = $conn->query("SELECT 1 FROM student_teacher_assignments WHERE student_id = $student_id AND course_id = $course_id");
            if ($assigned->num_rows > 0) continue;
            $stmt = $conn->prepare("SELECT id FROM users WHERE role = 'teacher' AND status = 'active' AND JSON_CONTAINS(tutor_subjects, JSON_QUOTE(?))");
            $stmt->bind_param("s", $subj);
            $stmt->execute();
            $teachers = $stmt->get_result();
            if ($teacher = $teachers->fetch_assoc()) {
                $assign_stmt = $conn->prepare("INSERT INTO student_teacher_assignments (student_id, teacher_id, course_id) VALUES (?, ?, ?)");
                if ($assign_stmt) {
                    $assign_stmt->bind_param("iii", $student_id, $teacher['id'], $course_id);
                    $assign_stmt->execute();
                    $assign_stmt->close();
                }
            }
            $stmt->close();
        }
    }
}
retroactiveAssignUnassignedStudents($conn, $subjectNameToId);

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['save_user'])) {
        $user_id = $_POST['user_id'] ?? null;
        $first_name = trim($_POST['first_name']);
        $last_name = trim($_POST['last_name']);
        $email = trim($_POST['email']);
        $phone = trim($_POST['phone'] ?? '');
        $role = $_POST['role'];
        $status = $_POST['status'] ?? 'pending';

        if (!$user_id) {
            // Check email uniqueness across all user tables
            $tables = ['users', 'students', 'content_developers', 'admins'];
            $emailExists = false;
            foreach ($tables as $table) {
                $check = $conn->prepare("SELECT id FROM $table WHERE email = ?");
                $check->bind_param("s", $email);
                $check->execute();
                if ($check->get_result()->num_rows > 0) {
                    $emailExists = true;
                    break;
                }
            }
            if ($emailExists) {
                $error_message = "Email already exists.";
            }
        }

        if (!isset($error_message)) {
            if ($user_id) {
                $error_message = "Editing admins is not supported in this version.";
            } else {
                // Generate secure password and username
                $temp_password = generateSecurePassword(10);
                $hashed_password = password_hash($temp_password, PASSWORD_DEFAULT);
                $random_digits = str_pad(rand(0, 99999), 5, '0', STR_PAD_LEFT);

                if ($role === 'admin') {
                    $username_gen = 'admin' . $random_digits;
                    $stmt = $conn->prepare("INSERT INTO admins (first_name, surname, phone, email, username, password, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())");
                    $stmt->bind_param("sssssss", $first_name, $last_name, $phone, $email, $username_gen, $hashed_password, $status);
                } elseif ($role === 'teacher') {
                    $subjects_json = !empty($_POST['subjects']) ? json_encode($_POST['subjects']) : 'null';
                    $username_gen = 'nova' . $random_digits;
                    $stmt = $conn->prepare("INSERT INTO users (first_name, last_name, email, username, password, phone, role, status, join_date, tutor_subjects) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $join_date = date('Y-m-d');
                    $stmt->bind_param("ssssssssss", $first_name, $last_name, $email, $username_gen, $hashed_password, $phone, $role, $status, $join_date, $subjects_json);
                } elseif ($role === 'student') {
                    $subjects_json = !empty($_POST['subjects']) ? json_encode($_POST['subjects']) : 'null';
                    $stmt = $conn->prepare("INSERT INTO students (email, phone, password, first_name, surname, subjects, enrollment_confirmed, created_at) VALUES (?, ?, ?, ?, ?, ?, 1, NOW())");
                    $stmt->bind_param("sssssss", $email, $phone, $hashed_password, $first_name, $last_name, $subjects_json);
                } elseif ($role === 'content') {
                    $username_gen = 'novacont' . $random_digits;
                    $stmt = $conn->prepare("INSERT INTO content_developers (email, first_name, last_name, username, password, phone, role, status, created_at) VALUES (?, ?, ?, ?, ?, ?, 'content', ?, NOW())");
                    $stmt->bind_param("ssssssss", $email, $first_name, $last_name, $username_gen, $hashed_password, $phone, $status);
                } else {
                    $error_message = "Invalid role.";
                }

                if (isset($stmt) && $stmt->execute()) {
                    $login_username = ($role === 'admin' || $role === 'teacher' || $role === 'content') ? $username_gen : $email;
                    if (sendRegistrationEmail($email, $first_name, $last_name, $role, $temp_password, $login_username)) {
                        $success_message = "User added and email sent successfully!";
                    } else {
                        $success_message = "User added, but email failed to send.";
                    }
                    header("Location: " . $_SERVER['PHP_SELF'] . "?success=" . urlencode($success_message));
                    exit;
                } else {
                    $error_message = "Database error: " . $conn->error;
                }
            }
        }
    }

    // Manual student assignment
    if (isset($_POST['assign_student'])) {
        $student_id = $_POST['student_id'];
        $teacher_id = $_POST['teacher_id'];
        $course_id = $_POST['course_id'];
        $teacher = $conn->query("SELECT tutor_subjects FROM users WHERE id = $teacher_id AND role = 'teacher'")->fetch_assoc();
        if (!$teacher) {
            $error_message = "Invalid teacher.";
        } else {
            $teacher_subjects = json_decode($teacher['tutor_subjects'], true) ?: [];
            $subj_name = '';
            foreach ($subjects as $s) {
                if ($s['id'] == $course_id) {
                    $subj_name = $s['course_name'];
                    break;
                }
            }
            if (!in_array($subj_name, $teacher_subjects)) {
                $error_message = "Teacher does not teach this subject.";
            } else {
                $exists = $conn->query("SELECT 1 FROM student_teacher_assignments WHERE student_id = $student_id AND course_id = $course_id");
                if ($exists->num_rows > 0) {
                    $error_message = "Student already assigned to this subject.";
                } else {
                    $assign = $conn->prepare("INSERT INTO student_teacher_assignments (student_id, teacher_id, course_id) VALUES (?, ?, ?)");
                    $assign->bind_param("iii", $student_id, $teacher_id, $course_id);
                    if ($assign->execute()) {
                        $success_message = "Student assigned successfully!";
                        header("Location: " . $_SERVER['PHP_SELF'] . "?success=" . urlencode($success_message));
                        exit;
                    } else {
                        $error_message = "Assignment failed: " . $conn->error;
                    }
                }
            }
        }
    }

    // Delete user
    if (isset($_POST['delete_user'])) {
        $user_id = $_POST['user_id'];
        $user_type = $_POST['user_type'];
        if ($user_type === 'student') {
            $stmt = $conn->prepare("DELETE FROM students WHERE id=?");
        } elseif ($user_type === 'content') {
            $stmt = $conn->prepare("DELETE FROM content_developers WHERE id=?");
        } elseif ($user_type === 'admin') {
            $stmt = $conn->prepare("DELETE FROM admins WHERE id=?");
        } else {
            $stmt = $conn->prepare("DELETE FROM users WHERE id=?");
        }
        $stmt->bind_param("i", $user_id);
        if ($stmt->execute()) {
            $success_message = "User deleted successfully!";
            header("Location: " . $_SERVER['PHP_SELF'] . "?success=" . urlencode($success_message));
            exit;
        } else {
            $error_message = "Error deleting user: " . $conn->error;
        }
    }

    // Save schedule
    if (isset($_POST['save_schedule'])) {
        $intake_name = $_POST['intake_name'];
        $intake_year = $_POST['intake_year'];
        $exam_start = $_POST['exam_start'];
        $exam_end = $_POST['exam_end'];
        $reg_deadline = $_POST['reg_deadline'];
        $results_date = $_POST['results_date'];
        $check_stmt = $conn->prepare("SELECT id FROM intake_schedules WHERE id = 1");
        $check_stmt->execute();
        $result = $check_stmt->get_result();
        if ($result->num_rows > 0) {
            $stmt = $conn->prepare("UPDATE intake_schedules SET intake_name=?, intake_year=?, exam_start_date=?, exam_end_date=?, registration_deadline=?, results_date=? WHERE id=1");
            $stmt->bind_param("sissss", $intake_name, $intake_year, $exam_start, $exam_end, $reg_deadline, $results_date);
        } else {
            $stmt = $conn->prepare("INSERT INTO intake_schedules (id, intake_name, intake_year, exam_start_date, exam_end_date, registration_deadline, results_date) VALUES (1, ?, ?, ?, ?, ?, ?)");
            $stmt->bind_param("sissss", $intake_name, $intake_year, $exam_start, $exam_end, $reg_deadline, $results_date);
        }
        if ($stmt->execute()) {
            $success_message = "Schedule updated successfully!";
            updateIntakeStatus($conn);
            header("Location: " . $_SERVER['PHP_SELF'] . "?success=" . urlencode($success_message));
            exit;
        } else {
            $error_message = "Error updating schedule: " . $conn->error;
        }
    }
}

// Check for success message in URL
if (isset($_GET['success'])) {
    $success_message = $_GET['success'];
}

function updateIntakeStatus($conn) {
    $today = date('Y-m-d');
    $result = $conn->query("SELECT * FROM intake_schedules WHERE id = 1");
    if ($result->num_rows > 0) {
        $intake = $result->fetch_assoc();
        $status = 'upcoming';
        if ($today >= $intake['exam_start_date'] && $today <= $intake['exam_end_date']) {
            $status = 'current';
        } elseif ($today < $intake['registration_deadline']) {
            $status = 'next';
        } elseif ($today > $intake['exam_end_date']) {
            $status = 'completed';
        }
        $conn->query("UPDATE intake_schedules SET status='$status' WHERE id=1");
    }
}

// Auto-assign existing students to a new teacher
function autoAssignStudentsToTeacher($conn, $new_teacher_id, $subjectNameToId) {
    $teacher_row = $conn->query("SELECT tutor_subjects FROM users WHERE id = $new_teacher_id AND role = 'teacher'")->fetch_assoc();
    if (!$teacher_row) return;
    $teacher_subjects = json_decode($teacher_row['tutor_subjects'], true) ?: [];
    $students = $conn->query("SELECT id, subjects FROM students WHERE enrollment_confirmed = 1");
    while ($student = $students->fetch_assoc()) {
        $student_subjects = json_decode($student['subjects'], true) ?: [];
        foreach ($student_subjects as $subj) {
            if (in_array($subj, $teacher_subjects) && isset($subjectNameToId[$subj])) {
                $cid = $subjectNameToId[$subj];
                $exists = $conn->query("SELECT 1 FROM student_teacher_assignments WHERE student_id = {$student['id']} AND course_id = $cid AND teacher_id = $new_teacher_id");
                if ($exists->num_rows == 0) {
                    $stmt = $conn->prepare("INSERT INTO student_teacher_assignments (student_id, teacher_id, course_id) VALUES (?, ?, ?)");
                    if ($stmt) {
                        $stmt->bind_param("iii", $student['id'], $new_teacher_id, $cid);
                        $stmt->execute();
                        $stmt->close();
                    }
                }
            }
        }
    }
}

// Auto-assign existing teachers to a new student
function autoAssignTeachersToStudent($conn, $new_student_id, $subjectNameToId) {
    $student_row = $conn->query("SELECT subjects FROM students WHERE id = $new_student_id AND enrollment_confirmed = 1")->fetch_assoc();
    if (!$student_row) return;
    $student_subjects = json_decode($student_row['subjects'], true) ?: [];
    foreach ($student_subjects as $subj) {
        if (!isset($subjectNameToId[$subj])) continue;
        $cid = $subjectNameToId[$subj];
        $stmt = $conn->prepare("
            SELECT id FROM users 
            WHERE role = 'teacher' 
            AND status = 'active' 
            AND JSON_CONTAINS(tutor_subjects, JSON_QUOTE(?))
        ");
        $stmt->bind_param("s", $subj);
        $stmt->execute();
        $teachers = $stmt->get_result();
        while ($teacher = $teachers->fetch_assoc()) {
            $exists = $conn->query("SELECT 1 FROM student_teacher_assignments WHERE student_id = $new_student_id AND course_id = $cid AND teacher_id = {$teacher['id']}");
            if ($exists->num_rows == 0) {
                $assign_stmt = $conn->prepare("INSERT INTO student_teacher_assignments (student_id, teacher_id, course_id) VALUES (?, ?, ?)");
                if ($assign_stmt) {
                    $assign_stmt->bind_param("iii", $new_student_id, $teacher['id'], $cid);
                    $assign_stmt->execute();
                    $assign_stmt->close();
                }
            }
        }
        $stmt->close();
    }
}

// Fetch data
$intake_schedule = $conn->query("SELECT * FROM intake_schedules WHERE id = 1")->fetch_assoc() ?: [
    'intake_name' => 'May/June', 'intake_year' => 2025, 'exam_start_date' => '2025-05-08',
    'exam_end_date' => '2025-06-06', 'registration_deadline' => '2025-02-21',
    'results_date' => '2025-08-05', 'status' => 'current'
];

// Fetch users from different tables
$users = [];
$teachers_admins = [];
$content_developers = [];
$admins_list = [];

// Fetch teachers and admins from users table
$result = $conn->query("SELECT * FROM users WHERE role IN ('teacher', 'admin')");
if ($result) {
    while ($row = $result->fetch_assoc()) {
        if ($row['role'] === 'teacher' && !empty($row['tutor_subjects'])) {
            $subjects_list = json_decode($row['tutor_subjects'], true) ?: [];
            $row['subjects_list'] = implode(', ', $subjects_list);
        }
        $teachers_admins[] = $row;
    }
}

// Fetch content developers
$content_result = $conn->query("SELECT * FROM content_developers");
if ($content_result) {
    while ($row = $content_result->fetch_assoc()) {
        $row['role'] = 'content';
        $row['status'] = $row['status'] ?? 'active';
        $row['username'] = $row['username'] ?? $row['email'];
        $content_developers[] = $row;
    }
}

// Fetch admins from new table
$admin_result = $conn->query("SELECT *, 'admin' as role FROM admins");
if ($admin_result) {
    while ($row = $admin_result->fetch_assoc()) {
        $admins_list[] = $row;
    }
}

$users = array_merge($teachers_admins, $content_developers, $admins_list);

// Fetch ALL students
$all_students = [];
$students_result = $conn->query("SELECT id, first_name, surname AS last_name, email, subjects, package_selected FROM students");
if ($students_result) {
    while ($row = $students_result->fetch_assoc()) {
        $row['subjects_array'] = json_decode($row['subjects'], true) ?: [];
        $all_students[] = $row;
    }
}

// Fetch ALL parents
$parents = [];
$parents_result = $conn->query("
    SELECT 
        s.id as student_id,
        s.first_name as student_first_name,
        s.surname as student_last_name,
        s.financier_name,
        s.financier_email,
        s.financier_phone,
        s.financier_relationship,
        s.financier_id_passport,
        s.financier_address
    FROM students s 
    WHERE s.financier_type = 'Parent/Guardian' 
    AND s.financier_name IS NOT NULL 
    AND s.financier_name != ''
");
if ($parents_result) {
    while ($row = $parents_result->fetch_assoc()) {
        $parents[] = $row;
    }
}

// Fetch assignments
$assignments = [];
$assign_result = $conn->query("
    SELECT sta.*, 
        u.first_name as t_first, u.last_name as t_last,
        s.first_name as s_first, s.surname as s_last,
        c.course_name as subject_name
    FROM student_teacher_assignments sta
    JOIN users u ON sta.teacher_id = u.id
    JOIN students s ON sta.student_id = s.id
    JOIN courses c ON sta.course_id = c.id
");
if ($assign_result) {
    while ($row = $assign_result->fetch_assoc()) {
        $assignments[] = $row;
    }
}

// Build student subject maps
$assigned_students = [];
$unassigned_students = [];
$processed_student_ids = [];
foreach ($all_students as $student) {
    if (in_array($student['id'], $processed_student_ids)) continue;
    $processed_student_ids[] = $student['id'];
    $assigned_subjects = [];
    $unassigned_subjects = [];
    foreach ($student['subjects_array'] as $subj) {
        $found = false;
        foreach ($assignments as $a) {
            if ($a['student_id'] == $student['id'] && $a['subject_name'] == $subj) {
                $assigned_subjects[] = $subj;
                $found = true;
                break;
            }
        }
        if (!$found) {
            $unassigned_subjects[] = $subj;
        }
    }
    $student_with_assignments = $student;
    if (!empty($assigned_subjects)) {
        $student_with_assignments['assigned_subjects'] = $assigned_subjects;
        $assigned_students[] = $student_with_assignments;
    }
    if (!empty($unassigned_subjects)) {
        $student_with_assignments['unassigned_subjects'] = $unassigned_subjects;
        $unassigned_students[] = $student_with_assignments;
    }
}

// Build teacher registers
$teacher_registers = [];
foreach ($users as $u) {
    if ($u['role'] === 'teacher') {
        $teacher_registers[$u['id']] = [
            'teacher' => $u,
            'subjects' => []
        ];
        if (!empty($u['tutor_subjects'])) {
            $subjects_taught = json_decode($u['tutor_subjects'], true) ?: [];
            foreach ($subjects_taught as $subj) {
                $teacher_registers[$u['id']]['subjects'][$subj] = [];
            }
        }
    }
}
foreach ($assignments as $a) {
    if (isset($teacher_registers[$a['teacher_id']])) {
        if (!isset($teacher_registers[$a['teacher_id']]['subjects'][$a['subject_name']])) {
            $teacher_registers[$a['teacher_id']]['subjects'][$a['subject_name']] = [];
        }
        $teacher_registers[$a['teacher_id']]['subjects'][$a['subject_name']][] = $a;
    }
}

// Helper functions
function getStatusClass($status) {
    return match($status) {
        'active' => 'bg-green-100 text-green-800',
        'inactive' => 'bg-red-100 text-red-800',
        'pending' => 'bg-yellow-100 text-yellow-800',
        default => 'bg-gray-100 text-gray-800'
    };
}
function getRoleClass($role) {
    return match($role) {
        'student' => 'user-role-student',
        'teacher' => 'user-role-teacher',
        'parent' => 'user-role-parent',
        'content' => 'user-role-content',
        'admin' => 'user-role-admin',
        default => 'bg-gray-100 text-gray-800'
    };
}
function getIntakeStatusClass($status) {
    return match($status) {
        'current' => 'status-current',
        'next' => 'status-next',
        'pending' => 'status-pending',
        'completed' => 'status-complete',
        default => 'bg-gray-100 text-gray-800'
    };
}

// Pagination setup
$items_per_page = 10;
$current_page_all_users = isset($_GET['page_all_users']) ? max(1, intval($_GET['page_all_users'])) : 1;
$current_page_students = isset($_GET['page_students']) ? max(1, intval($_GET['page_students'])) : 1;
$current_page_teachers_tab = isset($_GET['page_teachers_tab']) ? max(1, intval($_GET['page_teachers_tab'])) : 1;
$current_page_parents = isset($_GET['page_parents']) ? max(1, intval($_GET['page_parents'])) : 1;
$current_page_content = isset($_GET['page_content']) ? max(1, intval($_GET['page_content'])) : 1;
$current_page_assigned = isset($_GET['page_assigned']) ? max(1, intval($_GET['page_assigned'])) : 1;
$current_page_unassigned = isset($_GET['page_unassigned']) ? max(1, intval($_GET['page_unassigned'])) : 1;
$current_page_teachers = isset($_GET['page_teachers']) ? max(1, intval($_GET['page_teachers'])) : 1;

// Calculate pagination for all users
$all_users = array_merge($users, $all_students);
foreach ($parents as $parent) {
    $parent_user = [
        'id' => 'parent_' . $parent['student_id'],
        'first_name' => $parent['financier_name'],
        'last_name' => '',
        'email' => $parent['financier_email'] ?? 'N/A',
        'role' => 'parent',
        'status' => 'active'
    ];
    $all_users[] = $parent_user;
}
$total_all_users = count($all_users);
$total_pages_all_users = ceil($total_all_users / $items_per_page);
$start_index_all_users = ($current_page_all_users - 1) * $items_per_page;
$paginated_all_users = array_slice($all_users, $start_index_all_users, $items_per_page);

// Students tab
$total_students = count($all_students);
$total_pages_students = ceil($total_students / $items_per_page);
$start_index_students = ($current_page_students - 1) * $items_per_page;
$paginated_students = array_slice($all_students, $start_index_students, $items_per_page);

// Teachers tab
$teachers_only = array_filter($users, function($u) { return $u['role'] === 'teacher'; });
$total_teachers_tab = count($teachers_only);
$total_pages_teachers_tab = ceil($total_teachers_tab / $items_per_page);
$start_index_teachers_tab = ($current_page_teachers_tab - 1) * $items_per_page;
$paginated_teachers_tab = array_slice($teachers_only, $start_index_teachers_tab, $items_per_page);

// Parents tab
$total_parents = count($parents);
$total_pages_parents = ceil($total_parents / $items_per_page);
$start_index_parents = ($current_page_parents - 1) * $items_per_page;
$paginated_parents = array_slice($parents, $start_index_parents, $items_per_page);

// Content developers tab
$content_only = array_filter($users, function($u) { return $u['role'] === 'content'; });
$total_content = count($content_only);
$total_pages_content = ceil($total_content / $items_per_page);
$start_index_content = ($current_page_content - 1) * $items_per_page;
$paginated_content = array_slice($content_only, $start_index_content, $items_per_page);

// Assigned students
$total_assigned = count($assigned_students);
$total_pages_assigned = ceil($total_assigned / $items_per_page);
$start_index_assigned = ($current_page_assigned - 1) * $items_per_page;
$paginated_assigned = array_slice($assigned_students, $start_index_assigned, $items_per_page);

// Unassigned students
$total_unassigned = count($unassigned_students);
$total_pages_unassigned = ceil($total_unassigned / $items_per_page);
$start_index_unassigned = ($current_page_unassigned - 1) * $items_per_page;
$paginated_unassigned = array_slice($unassigned_students, $start_index_unassigned, $items_per_page);

// Teacher registers
$total_teachers = count($teacher_registers);
$total_pages_teachers = ceil($total_teachers / $items_per_page);
$start_index_teachers = ($current_page_teachers - 1) * $items_per_page;
$paginated_teachers = array_slice($teacher_registers, $start_index_teachers, $items_per_page, true);

$conn->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User Management - NovaTech FET College</title>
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
        .dashboard-card { transition: transform 0.3s ease, box-shadow 0.3s ease; backdrop-filter: blur(10px); }
        .dashboard-card:hover { transform: translateY(-5px); box-shadow: 0 20px 40px rgba(0, 0, 0, 0.15); }
        .sidebar { transition: all 0.3s ease; }
        @media (max-width: 768px) {
            .sidebar { position: fixed; left: -300px; z-index: 1000; height: 100vh; }
            .sidebar.active { left: 0; }
            .overlay { display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background-color: rgba(0, 0, 0, 0.5); z-index: 999; }
            .overlay.active { display: block; }
        }
        .active-nav-item { background-color: var(--gold) !important; color: var(--navy) !important; }
        .user-role-student { background-color: #dbeafe; color: #1e40af; }
        .user-role-teacher { background-color: #dcfce7; color: #166534; }
        .user-role-parent { background-color: #fef3c7; color: #92400e; }
        .user-role-content { background-color: #f3f4f6; color: #374151; }
        .user-role-admin { background-color: #fecaca; color: #991b1b; }
        .tab-content { display: none; }
        .tab-content.active { display: block; }
        .modal {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.5);
            z-index: 1000;
            align-items: center;
            justify-content: center;
        }
        .modal.active { display: flex; }
        .status-current { background-color: #3b82f6; color: white; }
        .status-next { background-color: #8b5cf6; color: white; }
        .status-pending { background-color: #f59e0b; color: white; }
        .status-complete { background-color: #10b981; color: white; }
        .tab-button {
            cursor: pointer;
            padding: 1rem 1.5rem;
            font-weight: 600;
            border-bottom: 3px solid transparent;
            transition: all 0.2s ease;
        }
        .tab-button.active {
            border-bottom-color: var(--gold);
            color: var(--gold);
        }
        .tab-button:hover:not(.active) {
            border-bottom-color: #ddd;
        }
        .modal-content {
            background: white;
            border-radius: 0.5rem;
            width: 100%;
            max-width: 32rem;
            max-height: 90vh;
            overflow-y: auto;
        }
        .pagination-btn {
            padding: 0.5rem 1rem;
            margin: 0 0.25rem;
            border: 1px solid #d1d5db;
            border-radius: 0.375rem;
            background-color: white;
            color: #374151;
            cursor: pointer;
        }
        .pagination-btn:hover {
            background-color: #f3f4f6;
        }
        .pagination-btn.active {
            background-color: #1e3a6c;
            color: white;
            border-color: #1e3a6c;
        }
    </style>
</head>
<body class="bg-beige">
<div class="overlay" id="overlay"></div>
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
        <nav>
            <ul class="space-y-2">
                <li><a href="admin_dashboard.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10"><i class="fas fa-tachometer-alt mr-3"></i> Dashboard</a></li>
                <li><a href="user_management.php" class="flex items-center p-2 rounded-lg active-nav-item"><i class="fas fa-users mr-3"></i> User Management</a></li>
				<li><a href="master-timetable.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10"><i class="fas fa-calendar-alt mr-3"></i> Master Timetable</a></li>
                <li><a href="admin_Course_Content.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10" onclick="showSection('courses', this)"><i class="fas fa-book mr-3"></i> Course & Content</a></li>
    <li><a href="package_management.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10" onclick="showSection('packages', this)"><i class="fas fa-box mr-3"></i> Package Management</a></li>
    <li><a href="admin_support_cases.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10" onclick="showSection('support', this)"><i class="fas fa-headset mr-3"></i> Support Cases</a></li>
	<li><a href="admin_communications.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10" onclick="showSection('communications', this)"><i class="fas fa-envelope mr-3"></i> NovaTechMail</a></li>
    <li><a href="admin_analytics.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10" onclick="showSection('analytics', this)"><i class="fas fa-chart-line mr-3"></i> Analytics & Reports</a></li>
    <li><a href="admin_announcements.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10" onclick="showSection('announcements', this)"><i class="fas fa-bullhorn mr-3"></i> Announcements</a></li>
    <li><a href="admin_settings.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10"><i class="fas fa-cog mr-3"></i> Settings</a></li>
    <li><a href="logout.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10"><i class="fas fa-sign-out-alt mr-3"></i> Logout</a></li>
            </ul>
        </nav>
    </div>
</div>
<div class="md:ml-64">
    <header class="bg-white shadow-md relative z-50">
        <div class="container mx-auto px-6 py-4">
            <div class="flex items-center justify-between">
                <button class="text-navy md:hidden" id="menuButton"><i class="fas fa-bars"></i></button>
                <h1 class="text-xl font-bold text-navy">User Management</h1>
                <div class="flex items-center space-x-4">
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
    <main class="container mx-auto px-6 py-8">
        <?php if (isset($success_message)) : ?>
        <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded relative mb-6" role="alert">
            <span class="block sm:inline"><?= htmlspecialchars($success_message) ?></span>
        </div>
        <?php endif; ?>
        <?php if (isset($error_message)) : ?>
        <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded relative mb-6" role="alert">
            <span class="block sm:inline"><?= htmlspecialchars($error_message) ?></span>
        </div>
        <?php endif; ?>
        <div class="flex flex-col lg:flex-row justify-between items-start lg:items-center mb-8 space-y-4 lg:space-y-0">
            <div>
                <h1 class="text-3xl font-bold text-navy mb-2">User Management System</h1>
                <p class="text-gray-600">Manage all users: teachers, content developers, students, parents and admins</p>
            </div>
            <button class="bg-gold text-navy font-bold py-3 px-6 rounded-lg hover:bg-yellow-500 transition" onclick="openUserModal()">
                <i class="fas fa-user-plus mr-2"></i>Add New User
            </button>
        </div>
        <div class="bg-white rounded-xl shadow-lg overflow-hidden mb-8">
            <div class="border-b border-gray-200">
                <div class="flex overflow-x-auto">
                    <div class="tab-button active" onclick="openTab('all-users')">All Users</div>
                    <div class="tab-button" onclick="openTab('students')">Students</div>
                    <div class="tab-button" onclick="openTab('teachers')">Teachers</div>
                    <div class="tab-button" onclick="openTab('parents')">Parents</div>
                    <div class="tab-button" onclick="openTab('content')">Content Developers</div>
                    <div class="tab-button" onclick="openTab('assignments')">Assignments</div>
                    <div class="tab-button" onclick="openTab('registers')">Teacher Registers</div>
                    <div class="tab-button" onclick="openTab('schedule')">Intake Schedule</div>
                </div>
            </div>
            <div class="p-6">
                <!-- All Users Tab -->
                <div id="all-users" class="tab-content active">
                    <h2 class="text-2xl font-bold text-navy mb-6">All Users</h2>
                    <div class="overflow-x-auto">
                        <table class="min-w-full bg-white">
                            <thead>
                                <tr class="bg-gray-100 text-gray-600 uppercase text-sm leading-normal">
                                    <th class="py-3 px-6 text-left">Name</th>
                                    <th class="py-3 px-6 text-left">Email</th>
                                    <th class="py-3 px-6 text-left">Role</th>
                                    <th class="py-3 px-6 text-left">Status</th>
                                    <th class="py-3 px-6 text-center">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="text-gray-600 text-sm font-light">
                                <?php if (empty($paginated_all_users)) : ?>
                                <tr><td colspan="5" class="py-4 px-6 text-center">No users found</td></tr>
                                <?php else : ?>
                                <?php foreach ($paginated_all_users as $user) : ?>
                                <tr class="border-b border-gray-200 hover:bg-gray-50">
                                    <td class="py-3 px-6 text-left whitespace-nowrap">
                                        <div class="flex items-center">
                                            <div class="mr-2">
                                                <div class="w-8 h-8 rounded-full flex items-center justify-center <?= getRoleClass($user['role'] ?? 'student') ?>">
                                                    <span class="text-xs font-bold"><?= substr(($user['first_name'] ?? '') . ($user['last_name'] ?? $user['surname'] ?? ''), 0, 1) ?></span>
                                                </div>
                                            </div>
                                            <span><?= htmlspecialchars(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? $user['surname'] ?? '')) ?></span>
                                        </div>
                                    </td>
                                    <td class="py-3 px-6 text-left"><?= htmlspecialchars($user['email']) ?></td>
                                    <td class="py-3 px-6 text-left">
                                        <span class="px-3 py-1 rounded-full text-xs <?= getRoleClass($user['role'] ?? 'student') ?>">
                                            <?= ucfirst($user['role'] ?? 'student') ?>
                                        </span>
                                    </td>
                                    <td class="py-3 px-6 text-left">
                                        <span class="px-3 py-1 rounded-full text-xs <?= getStatusClass($user['status'] ?? 'active') ?>">
                                            <?= ucfirst($user['status'] ?? 'active') ?>
                                        </span>
                                    </td>
                                    <td class="py-3 px-6 text-center">
                                        <div class="flex item-center justify-center">
                                            <?php if (strpos($user['id'], 'parent_') === false) : ?>
                                            <button class="w-4 mr-2 transform hover:text-purple-500 hover:scale-110" onclick='editUser(<?= htmlspecialchars(json_encode($user)) ?>, "<?= $user['role'] ?? 'student' ?>")'>
                                                <i class="fas fa-edit"></i>
                                            </button>
                                            <button class="w-4 mr-2 transform hover:text-red-500 hover:scale-110" onclick='confirmDelete(<?= strpos($user['id'], 'parent_') === false ? $user['id'] : 0 ?>, "<?= $user['role'] ?? 'student' ?>")'>
                                                <i class="fas fa-trash-alt"></i>
                                            </button>
                                            <?php else : ?>
                                            <span class="text-gray-400 text-xs">No actions</span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($total_pages_all_users > 1) : ?>
                    <div class="flex justify-center mt-6">
                        <div class="flex space-x-2">
                            <?php if ($current_page_all_users > 1) : ?>
                            <a href="?page_all_users=<?= $current_page_all_users - 1 ?>" class="pagination-btn">&laquo; Prev</a>
                            <?php endif; ?>
                            <?php for ($i = 1; $i <= $total_pages_all_users; $i++) : ?>
                            <a href="?page_all_users=<?= $i ?>" class="pagination-btn <?= $i == $current_page_all_users ? 'active' : '' ?>"><?= $i ?></a>
                            <?php endfor; ?>
                            <?php if ($current_page_all_users < $total_pages_all_users) : ?>
                            <a href="?page_all_users=<?= $current_page_all_users + 1 ?>" class="pagination-btn">Next &raquo;</a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Students Tab -->
                <div id="students" class="tab-content">
                    <h2 class="text-2xl font-bold text-navy mb-6">Students</h2>
                    <div class="overflow-x-auto">
                        <table class="min-w-full bg-white">
                            <thead>
                                <tr class="bg-gray-100 text-gray-600 uppercase text-sm leading-normal">
                                    <th class="py-3 px-6 text-left">Name</th>
                                    <th class="py-3 px-6 text-left">Email</th>
                                    <th class="py-3 px-6 text-left">Subjects</th>
                                    <th class="py-3 px-6 text-left">Package</th>
                                    <th class="py-3 px-6 text-center">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="text-gray-600 text-sm font-light">
                                <?php if (empty($paginated_students)) : ?>
                                <tr><td colspan="5" class="py-4 px-6 text-center">No students found</td></tr>
                                <?php else : ?>
                                <?php foreach ($paginated_students as $student) : ?>
                                <tr class="border-b border-gray-200 hover:bg-gray-50">
                                    <td class="py-3 px-6 text-left whitespace-nowrap">
                                        <div class="flex items-center">
                                            <div class="mr-2">
                                                <div class="w-8 h-8 rounded-full flex items-center justify-center user-role-student">
                                                    <span class="text-xs font-bold"><?= substr($student['first_name'], 0, 1) ?></span>
                                                </div>
                                            </div>
                                            <span><?= htmlspecialchars($student['first_name'] . ' ' . $student['last_name']) ?></span>
                                        </div>
                                    </td>
                                    <td class="py-3 px-6 text-left"><?= htmlspecialchars($student['email']) ?></td>
                                    <td class="py-3 px-6 text-left">
                                        <?php if (!empty($student['subjects_array'])) : ?>
                                        <div class="flex flex-wrap gap-1">
                                            <?php foreach ($student['subjects_array'] as $subject) : ?>
                                            <span class="px-2 py-1 bg-blue-100 text-blue-800 text-xs rounded"><?= htmlspecialchars($subject) ?></span>
                                            <?php endforeach; ?>
                                        </div>
                                        <?php else : ?>
                                        <span class="text-gray-400">No subjects</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="py-3 px-6 text-left">
                                        <span class="px-2 py-1 bg-purple-100 text-purple-800 text-xs rounded">
                                            <?= htmlspecialchars($student['package_selected'] ?? 'Not selected') ?>
                                        </span>
                                    </td>
                                    <td class="py-3 px-6 text-center">
                                        <div class="flex item-center justify-center">
                                            <button class="w-4 mr-2 transform hover:text-purple-500 hover:scale-110" onclick='editUser(<?= htmlspecialchars(json_encode($student)) ?>, "student")'>
                                                <i class="fas fa-edit"></i>
                                            </button>
                                            <button class="w-4 mr-2 transform hover:text-red-500 hover:scale-110" onclick='confirmDelete(<?= $student['id'] ?>, "student")'>
                                                <i class="fas fa-trash-alt"></i>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($total_pages_students > 1) : ?>
                    <div class="flex justify-center mt-6">
                        <div class="flex space-x-2">
                            <?php if ($current_page_students > 1) : ?>
                            <a href="?page_students=<?= $current_page_students - 1 ?>" class="pagination-btn">&laquo; Prev</a>
                            <?php endif; ?>
                            <?php for ($i = 1; $i <= $total_pages_students; $i++) : ?>
                            <a href="?page_students=<?= $i ?>" class="pagination-btn <?= $i == $current_page_students ? 'active' : '' ?>"><?= $i ?></a>
                            <?php endfor; ?>
                            <?php if ($current_page_students < $total_pages_students) : ?>
                            <a href="?page_students=<?= $current_page_students + 1 ?>" class="pagination-btn">Next &raquo;</a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Teachers Tab -->
                <div id="teachers" class="tab-content">
                    <h2 class="text-2xl font-bold text-navy mb-6">Teachers</h2>
                    <div class="overflow-x-auto">
                        <table class="min-w-full bg-white">
                            <thead>
                                <tr class="bg-gray-100 text-gray-600 uppercase text-sm leading-normal">
                                    <th class="py-3 px-6 text-left">Name</th>
                                    <th class="py-3 px-6 text-left">Email</th>
                                    <th class="py-3 px-6 text-left">Subjects</th>
                                    <th class="py-3 px-6 text-left">Status</th>
                                    <th class="py-3 px-6 text-center">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="text-gray-600 text-sm font-light">
                                <?php if (empty($paginated_teachers_tab)) : ?>
                                <tr><td colspan="5" class="py-4 px-6 text-center">No teachers found</td></tr>
                                <?php else : ?>
                                <?php foreach ($paginated_teachers_tab as $teacher) : ?>
                                <tr class="border-b border-gray-200 hover:bg-gray-50">
                                    <td class="py-3 px-6 text-left whitespace-nowrap">
                                        <div class="flex items-center">
                                            <div class="mr-2">
                                                <div class="w-8 h-8 rounded-full flex items-center justify-center user-role-teacher">
                                                    <span class="text-xs font-bold"><?= substr($teacher['first_name'], 0, 1) ?></span>
                                                </div>
                                            </div>
                                            <span><?= htmlspecialchars($teacher['first_name'] . ' ' . $teacher['last_name']) ?></span>
                                        </div>
                                    </td>
                                    <td class="py-3 px-6 text-left"><?= htmlspecialchars($teacher['email']) ?></td>
                                    <td class="py-3 px-6 text-left">
                                        <?php if (!empty($teacher['subjects_list'])) : ?>
                                        <div class="flex flex-wrap gap-1">
                                            <?php  
                                            $subjects_list = explode(', ', $teacher['subjects_list']);
                                            foreach ($subjects_list as $subject): 
                                            ?>
                                            <span class="px-2 py-1 bg-green-100 text-green-800 text-xs rounded"><?= htmlspecialchars($subject) ?></span>
                                            <?php endforeach; ?>
                                        </div>
                                        <?php else : ?>
                                        <span class="text-gray-400">No subjects assigned</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="py-3 px-6 text-left">
                                        <span class="px-3 py-1 rounded-full text-xs <?= getStatusClass($teacher['status']) ?>">
                                            <?= ucfirst($teacher['status']) ?>
                                        </span>
                                    </td>
                                    <td class="py-3 px-6 text-center">
                                        <div class="flex item-center justify-center">
                                            <button class="w-4 mr-2 transform hover:text-purple-500 hover:scale-110" onclick='editUser(<?= htmlspecialchars(json_encode($teacher)) ?>, "teacher")'>
                                                <i class="fas fa-edit"></i>
                                            </button>
                                            <button class="w-4 mr-2 transform hover:text-red-500 hover:scale-110" onclick='confirmDelete(<?= $teacher['id'] ?>, "teacher")'>
                                                <i class="fas fa-trash-alt"></i>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($total_pages_teachers_tab > 1) : ?>
                    <div class="flex justify-center mt-6">
                        <div class="flex space-x-2">
                            <?php if ($current_page_teachers_tab > 1) : ?>
                            <a href="?page_teachers_tab=<?= $current_page_teachers_tab - 1 ?>" class="pagination-btn">&laquo; Prev</a>
                            <?php endif; ?>
                            <?php for ($i = 1; $i <= $total_pages_teachers_tab; $i++) : ?>
                            <a href="?page_teachers_tab=<?= $i ?>" class="pagination-btn <?= $i == $current_page_teachers_tab ? 'active' : '' ?>"><?= $i ?></a>
                            <?php endfor; ?>
                            <?php if ($current_page_teachers_tab < $total_pages_teachers_tab) : ?>
                            <a href="?page_teachers_tab=<?= $current_page_teachers_tab + 1 ?>" class="pagination-btn">Next &raquo;</a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Parents Tab -->
                <div id="parents" class="tab-content">
                    <h2 class="text-2xl font-bold text-navy mb-6">Parents</h2>
                    <div class="overflow-x-auto">
                        <table class="min-w-full bg-white">
                            <thead>
                                <tr class="bg-gray-100 text-gray-600 uppercase text-sm leading-normal">
                                    <th class="py-3 px-6 text-left">Parent Name</th>
                                    <th class="py-3 px-6 text-left">Student Name</th>
                                    <th class="py-3 px-6 text-left">Email</th>
                                    <th class="py-3 px-6 text-left">Phone</th>
                                    <th class="py-3 px-6 text-left">Relationship</th>
                                </tr>
                            </thead>
                            <tbody class="text-gray-600 text-sm font-light">
                                <?php if (empty($paginated_parents)) : ?>
                                <tr><td colspan="5" class="py-4 px-6 text-center">No parents found</td></tr>
                                <?php else : ?>
                                <?php foreach ($paginated_parents as $parent) : ?>
                                <tr class="border-b border-gray-200 hover:bg-gray-50">
                                    <td class="py-3 px-6 text-left whitespace-nowrap">
                                        <div class="flex items-center">
                                            <div class="mr-2">
                                                <div class="w-8 h-8 rounded-full flex items-center justify-center user-role-parent">
                                                    <span class="text-xs font-bold"><?= substr($parent['financier_name'], 0, 1) ?></span>
                                                </div>
                                            </div>
                                            <span><?= htmlspecialchars($parent['financier_name']) ?></span>
                                        </div>
                                    </td>
                                    <td class="py-3 px-6 text-left">
                                        <?= htmlspecialchars($parent['student_first_name'] . ' ' . $parent['student_last_name']) ?>
                                    </td>
                                    <td class="py-3 px-6 text-left"><?= htmlspecialchars($parent['financier_email'] ?? 'N/A') ?></td>
                                    <td class="py-3 px-6 text-left"><?= htmlspecialchars($parent['financier_phone'] ?? 'N/A') ?></td>
                                    <td class="py-3 px-6 text-left">
                                        <span class="px-2 py-1 bg-yellow-100 text-yellow-800 text-xs rounded">
                                            <?= htmlspecialchars($parent['financier_relationship'] ?? 'Parent') ?>
                                        </span>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($total_pages_parents > 1) : ?>
                    <div class="flex justify-center mt-6">
                        <div class="flex space-x-2">
                            <?php if ($current_page_parents > 1) : ?>
                            <a href="?page_parents=<?= $current_page_parents - 1 ?>" class="pagination-btn">&laquo; Prev</a>
                            <?php endif; ?>
                            <?php for ($i = 1; $i <= $total_pages_parents; $i++) : ?>
                            <a href="?page_parents=<?= $i ?>" class="pagination-btn <?= $i == $current_page_parents ? 'active' : '' ?>"><?= $i ?></a>
                            <?php endfor; ?>
                            <?php if ($current_page_parents < $total_pages_parents) : ?>
                            <a href="?page_parents=<?= $current_page_parents + 1 ?>" class="pagination-btn">Next &raquo;</a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Content Developers Tab -->
                <div id="content" class="tab-content">
                    <h2 class="text-2xl font-bold text-navy mb-6">Content Developers</h2>
                    <div class="overflow-x-auto">
                        <table class="min-w-full bg-white">
                            <thead>
                                <tr class="bg-gray-100 text-gray-600 uppercase text-sm leading-normal">
                                    <th class="py-3 px-6 text-left">Name</th>
                                    <th class="py-3 px-6 text-left">Email</th>
                                    <th class="py-3 px-6 text-left">Username</th>
                                    <th class="py-3 px-6 text-left">Phone</th>
                                    <th class="py-3 px-6 text-left">Status</th>
                                    <th class="py-3 px-6 text-center">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="text-gray-600 text-sm font-light">
                                <?php if (empty($paginated_content)) : ?>
                                <tr><td colspan="6" class="py-4 px-6 text-center">No content developers found</td></tr>
                                <?php else : ?>
                                <?php foreach ($paginated_content as $content_dev) : ?>
                                <tr class="border-b border-gray-200 hover:bg-gray-50">
                                    <td class="py-3 px-6 text-left whitespace-nowrap">
                                        <div class="flex items-center">
                                            <div class="mr-2">
                                                <div class="w-8 h-8 rounded-full flex items-center justify-center user-role-content">
                                                    <span class="text-xs font-bold"><?= substr($content_dev['first_name'], 0, 1) ?></span>
                                                </div>
                                            </div>
                                            <span><?= htmlspecialchars($content_dev['first_name'] . ' ' . $content_dev['last_name']) ?></span>
                                        </div>
                                    </td>
                                    <td class="py-3 px-6 text-left"><?= htmlspecialchars($content_dev['email']) ?></td>
                                    <td class="py-3 px-6 text-left"><?= htmlspecialchars($content_dev['username'] ?? 'N/A') ?></td>
                                    <td class="py-3 px-6 text-left"><?= htmlspecialchars($content_dev['phone'] ?? 'N/A') ?></td>
                                    <td class="py-3 px-6 text-left">
                                        <span class="px-3 py-1 rounded-full text-xs <?= getStatusClass($content_dev['status']) ?>">
                                            <?= ucfirst($content_dev['status']) ?>
                                        </span>
                                    </td>
                                    <td class="py-3 px-6 text-center">
                                        <div class="flex item-center justify-center">
                                            <button class="w-4 mr-2 transform hover:text-purple-500 hover:scale-110" onclick='editUser(<?= htmlspecialchars(json_encode($content_dev)) ?>, "content")'>
                                                <i class="fas fa-edit"></i>
                                            </button>
                                            <button class="w-4 mr-2 transform hover:text-red-500 hover:scale-110" onclick='confirmDelete(<?= $content_dev['id'] ?>, "content")'>
                                                <i class="fas fa-trash-alt"></i>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($total_pages_content > 1) : ?>
                    <div class="flex justify-center mt-6">
                        <div class="flex space-x-2">
                            <?php if ($current_page_content > 1) : ?>
                            <a href="?page_content=<?= $current_page_content - 1 ?>" class="pagination-btn">&laquo; Prev</a>
                            <?php endif; ?>
                            <?php for ($i = 1; $i <= $total_pages_content; $i++) : ?>
                            <a href="?page_content=<?= $i ?>" class="pagination-btn <?= $i == $current_page_content ? 'active' : '' ?>"><?= $i ?></a>
                            <?php endfor; ?>
                            <?php if ($current_page_content < $total_pages_content) : ?>
                            <a href="?page_content=<?= $current_page_content + 1 ?>" class="pagination-btn">Next &raquo;</a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Assignments Tab -->
                <div id="assignments" class="tab-content">
                    <div class="flex justify-between items-center mb-6">
                        <h2 class="text-2xl font-bold text-navy">Student-Teacher Assignments</h2>
                        <button class="bg-gold text-navy font-bold py-2 px-4 rounded-lg hover:bg-yellow-500 transition" onclick="openAssignmentModal()">
                            <i class="fas fa-link mr-2"></i>Manual Assignment
                        </button>
                    </div>
                    <div class="grid grid-cols-1 lg:grid-cols-2 gap-8">
                        <div class="bg-white rounded-lg shadow p-6">
                            <h3 class="text-xl font-bold text-navy mb-4">Assigned Students</h3>
                            <?php if (empty($paginated_assigned)) : ?>
                            <p class="text-gray-500">No assigned students found</p>
                            <?php else : ?>
                            <div class="space-y-4">
                                <?php foreach ($paginated_assigned as $student) : ?>
                                <div class="border border-gray-200 rounded-lg p-4">
                                    <div class="flex justify-between items-start mb-2">
                                        <h4 class="font-bold text-navy"><?= htmlspecialchars($student['first_name'] . ' ' . $student['last_name']) ?></h4>
                                        <span class="text-sm text-gray-500">ID: <?= $student['id'] ?></span>
                                    </div>
                                    <p class="text-gray-600 mb-2"><?= htmlspecialchars($student['email']) ?></p>
                                    <div class="mb-2">
                                        <span class="text-sm font-medium text-gray-700">Assigned Subjects:</span>
                                        <div class="flex flex-wrap gap-1 mt-1">
                                            <?php foreach ($student['assigned_subjects'] as $subject) : ?>
                                            <span class="px-2 py-1 bg-green-100 text-green-800 text-xs rounded"><?= htmlspecialchars($subject) ?></span>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                    <?php if (!empty($student['unassigned_subjects'])) : ?>
                                    <div>
                                        <span class="text-sm font-medium text-gray-700">Unassigned Subjects:</span>
                                        <div class="flex flex-wrap gap-1 mt-1">
                                            <?php foreach ($student['unassigned_subjects'] as $subject) : ?>
                                            <span class="px-2 py-1 bg-yellow-100 text-yellow-800 text-xs rounded"><?= htmlspecialchars($subject) ?></span>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                    <?php endif; ?>
                                </div>
                                <?php endforeach; ?>
                            </div>
                            <?php if ($total_pages_assigned > 1) : ?>
                            <div class="flex justify-center mt-6">
                                <div class="flex space-x-2">
                                    <?php if ($current_page_assigned > 1) : ?>
                                    <a href="?page_assigned=<?= $current_page_assigned - 1 ?>" class="pagination-btn">&laquo; Prev</a>
                                    <?php endif; ?>
                                    <?php for ($i = 1; $i <= $total_pages_assigned; $i++) : ?>
                                    <a href="?page_assigned=<?= $i ?>" class="pagination-btn <?= $i == $current_page_assigned ? 'active' : '' ?>"><?= $i ?></a>
                                    <?php endfor; ?>
                                    <?php if ($current_page_assigned < $total_pages_assigned) : ?>
                                    <a href="?page_assigned=<?= $current_page_assigned + 1 ?>" class="pagination-btn">Next &raquo;</a>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php endif; ?>
                            <?php endif; ?>
                        </div>
                        <div class="bg-white rounded-lg shadow p-6">
                            <h3 class="text-xl font-bold text-navy mb-4">Unassigned Students</h3>
                            <?php if (empty($paginated_unassigned)) : ?>
                            <p class="text-gray-500">No unassigned students found</p>
                            <?php else : ?>
                            <div class="space-y-4">
                                <?php foreach ($paginated_unassigned as $student) : ?>
                                <div class="border border-gray-200 rounded-lg p-4">
                                    <div class="flex justify-between items-start mb-2">
                                        <h4 class="font-bold text-navy"><?= htmlspecialchars($student['first_name'] . ' ' . $student['last_name']) ?></h4>
                                        <span class="text-sm text-gray-500">ID: <?= $student['id'] ?></span>
                                    </div>
                                    <p class="text-gray-600 mb-2"><?= htmlspecialchars($student['email']) ?></p>
                                    <div>
                                        <span class="text-sm font-medium text-gray-700">Unassigned Subjects:</span>
                                        <div class="flex flex-wrap gap-1 mt-1">
                                            <?php foreach ($student['unassigned_subjects'] as $subject) : ?>
                                            <span class="px-2 py-1 bg-yellow-100 text-yellow-800 text-xs rounded"><?= htmlspecialchars($subject) ?></span>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                            <?php if ($total_pages_unassigned > 1) : ?>
                            <div class="flex justify-center mt-6">
                                <div class="flex space-x-2">
                                    <?php if ($current_page_unassigned > 1) : ?>
                                    <a href="?page_unassigned=<?= $current_page_unassigned - 1 ?>" class="pagination-btn">&laquo; Prev</a>
                                    <?php endif; ?>
                                    <?php for ($i = 1; $i <= $total_pages_unassigned; $i++) : ?>
                                    <a href="?page_unassigned=<?= $i ?>" class="pagination-btn <?= $i == $current_page_unassigned ? 'active' : '' ?>"><?= $i ?></a>
                                    <?php endfor; ?>
                                    <?php if ($current_page_unassigned < $total_pages_unassigned) : ?>
                                    <a href="?page_unassigned=<?= $current_page_unassigned + 1 ?>" class="pagination-btn">Next &raquo;</a>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Teacher Registers Tab -->
                <div id="registers" class="tab-content">
                    <h2 class="text-2xl font-bold text-navy mb-6">Teacher Registers</h2>
                    <?php if (empty($paginated_teachers)) : ?>
                    <p class="text-gray-500">No teachers found</p>
                    <?php else : ?>
                    <div class="space-y-8">
                        <?php foreach ($paginated_teachers as $teacher_id => $register) : ?>
                        <div class="bg-white rounded-lg shadow p-6">
                            <div class="flex justify-between items-center mb-4">
                                <h3 class="text-xl font-bold text-navy"><?= htmlspecialchars($register['teacher']['first_name'] . ' ' . $register['teacher']['last_name']) ?></h3>
                                <span class="text-sm text-gray-500">ID: <?= $teacher_id ?></span>
                            </div>
                            <p class="text-gray-600 mb-4"><?= htmlspecialchars($register['teacher']['email']) ?></p>
                            <div class="mb-2">
                                <span class="text-sm font-medium text-gray-700">Subjects Taught:</span>
                                <div class="flex flex-wrap gap-1 mt-1">
                                    <?php foreach ($register['subjects'] as $subject => $assignments) : ?>
                                    <span class="px-2 py-1 bg-green-100 text-green-800 text-xs rounded"><?= htmlspecialchars($subject) ?></span>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <div class="mt-6">
                                <h4 class="font-bold text-navy mb-3">Student Assignments by Subject</h4>
                                <div class="space-y-4">
                                    <?php foreach ($register['subjects'] as $subject => $assignments) : ?>
                                    <div class="border border-gray-200 rounded-lg p-4">
                                        <h5 class="font-bold text-navy mb-2"><?= htmlspecialchars($subject) ?></h5>
                                        <?php if (empty($assignments)) : ?>
                                        <p class="text-gray-500 text-sm">No students assigned</p>
                                        <?php else : ?>
                                        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-2">
                                            <?php foreach ($assignments as $assignment) : ?>
                                            <div class="bg-gray-50 rounded p-2 text-sm">
                                                <span class="font-medium"><?= htmlspecialchars($assignment['s_first'] . ' ' . $assignment['s_last']) ?></span>
                                                <span class="text-gray-500 ml-2">(ID: <?= $assignment['student_id'] ?>)</span>
                                            </div>
                                            <?php endforeach; ?>
                                        </div>
                                        <?php endif; ?>
                                    </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php if ($total_pages_teachers > 1) : ?>
                    <div class="flex justify-center mt-6">
                        <div class="flex space-x-2">
                            <?php if ($current_page_teachers > 1) : ?>
                            <a href="?page_teachers=<?= $current_page_teachers - 1 ?>" class="pagination-btn">&laquo; Prev</a>
                            <?php endif; ?>
                            <?php for ($i = 1; $i <= $total_pages_teachers; $i++) : ?>
                            <a href="?page_teachers=<?= $i ?>" class="pagination-btn <?= $i == $current_page_teachers ? 'active' : '' ?>"><?= $i ?></a>
                            <?php endfor; ?>
                            <?php if ($current_page_teachers < $total_pages_teachers) : ?>
                            <a href="?page_teachers=<?= $current_page_teachers + 1 ?>" class="pagination-btn">Next &raquo;</a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>

                <!-- Intake Schedule Tab -->
                <div id="schedule" class="tab-content">
                    <h2 class="text-2xl font-bold text-navy mb-6">Intake Schedule</h2>
                    <div class="bg-white rounded-lg shadow p-6">
                        <div class="mb-6">
                            <div class="flex justify-between items-center mb-4">
                                <h3 class="text-xl font-bold text-navy">Current Intake</h3>
                                <span class="px-3 py-1 rounded-full text-sm <?= getIntakeStatusClass($intake_schedule['status']) ?>">
                                    <?= ucfirst($intake_schedule['status']) ?>
                                </span>
                            </div>
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <div>
                                    <p class="text-gray-600"><span class="font-medium">Intake:</span> <?= htmlspecialchars($intake_schedule['intake_name']) ?></p>
                                    <p class="text-gray-600"><span class="font-medium">Year:</span> <?= htmlspecialchars($intake_schedule['intake_year']) ?></p>
                                </div>
                                <div>
                                    <p class="text-gray-600"><span class="font-medium">Registration Deadline:</span> <?= date('M j, Y', strtotime($intake_schedule['registration_deadline'])) ?></p>
                                    <p class="text-gray-600"><span class="font-medium">Results Date:</span> <?= date('M j, Y', strtotime($intake_schedule['results_date'])) ?></p>
                                </div>
                            </div>
                        </div>
                        <div class="mb-6">
                            <h4 class="font-bold text-navy mb-3">Exam Period</h4>
                            <div class="flex items-center">
                                <div class="w-3 h-3 bg-blue-500 rounded-full mr-2"></div>
                                <span class="text-gray-600"><?= date('M j, Y', strtotime($intake_schedule['exam_start_date'])) ?></span>
                                <span class="mx-2 text-gray-400">→</span>
                                <div class="w-3 h-3 bg-red-500 rounded-full mr-2"></div>
                                <span class="text-gray-600"><?= date('M j, Y', strtotime($intake_schedule['exam_end_date'])) ?></span>
                            </div>
                        </div>
                        <button class="bg-gold text-navy font-bold py-2 px-4 rounded-lg hover:bg-yellow-500 transition" onclick="openScheduleModal()">
                            <i class="fas fa-edit mr-2"></i>Edit Schedule
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </main>
</div>

<!-- User Modal -->
<div class="modal" id="userModal">
    <div class="modal-content">
        <div class="bg-navy text-white p-4 rounded-t-lg flex justify-between items-center">
            <h3 class="text-lg font-bold" id="userModalTitle">Add New User</h3>
            <button class="text-white" onclick="closeUserModal()"><i class="fas fa-times"></i></button>
        </div>
        <form method="POST" class="p-6">
            <input type="hidden" name="user_id" id="user_id">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                <div>
                    <label class="block text-gray-700 text-sm font-bold mb-2" for="first_name">First Name</label>
                    <input type="text" id="first_name" name="first_name" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold" required>
                </div>
                <div>
                    <label class="block text-gray-700 text-sm font-bold mb-2" for="last_name">Last Name</label>
                    <input type="text" id="last_name" name="last_name" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold" required>
                </div>
            </div>
            <div class="mb-4">
                <label class="block text-gray-700 text-sm font-bold mb-2" for="email">Email</label>
                <input type="email" id="email" name="email" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold" required>
            </div>
            <div class="mb-4">
                <label class="block text-gray-700 text-sm font-bold mb-2" for="phone">Phone</label>
                <input type="tel" id="phone" name="phone" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold">
            </div>
            <div class="mb-4">
                <label class="block text-gray-700 text-sm font-bold mb-2" for="role">Role</label>
                <select id="role" name="role" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold" onchange="toggleSubjectsField()">
                    <option value="student">Student</option>
                    <option value="teacher">Teacher</option>
                    <option value="parent">Parent</option>
                    <option value="content">Content Developer</option>
                    <option value="admin">Admin</option>
                </select>
            </div>
            <div class="mb-4" id="subjectsField" style="display: none;">
                <label class="block text-gray-700 text-sm font-bold mb-2" for="subjects">Subjects</label>
                <select id="subjects" name="subjects[]" multiple class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold">
                    <?php foreach ($subjects as $subject) : ?>
                    <option value="<?= htmlspecialchars($subject['course_name']) ?>"><?= htmlspecialchars($subject['course_name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <p class="text-xs text-gray-500 mt-1">Hold Ctrl/Cmd to select multiple subjects</p>
            </div>
            <div class="mb-4" id="statusField">
                <label class="block text-gray-700 text-sm font-bold mb-2" for="status">Status</label>
                <select id="status" name="status" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold">
                    <option value="active">Active</option>
                    <option value="inactive">Inactive</option>
                    <option value="pending">Pending</option>
                </select>
            </div>
            <div class="flex justify-end space-x-4 mt-6">
                <button type="button" class="px-4 py-2 border border-gray-300 rounded-md text-gray-700 hover:bg-gray-50" onclick="closeUserModal()">Cancel</button>
                <button type="submit" name="save_user" class="px-4 py-2 bg-gold text-navy font-bold rounded-md hover:bg-yellow-500">Save User</button>
            </div>
        </form>
    </div>
</div>

<!-- Assignment Modal -->
<div class="modal" id="assignmentModal">
    <div class="modal-content">
        <div class="bg-navy text-white p-4 rounded-t-lg flex justify-between items-center">
            <h3 class="text-lg font-bold">Manual Student Assignment</h3>
            <button class="text-white" onclick="closeAssignmentModal()"><i class="fas fa-times"></i></button>
        </div>
        <form method="POST" class="p-6">
            <div class="mb-4">
                <label class="block text-gray-700 text-sm font-bold mb-2" for="student_id">Student</label>
                <select id="student_id" name="student_id" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold" required>
                    <option value="">Select a student</option>
                    <?php foreach ($all_students as $student) : ?>
                    <option value="<?= $student['id'] ?>"><?= htmlspecialchars($student['first_name'] . ' ' . $student['last_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="mb-4">
                <label class="block text-gray-700 text-sm font-bold mb-2" for="teacher_id">Teacher</label>
                <select id="teacher_id" name="teacher_id" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold" required>
                    <option value="">Select a teacher</option>
                    <?php foreach ($users as $user) : ?>
                    <?php if ($user['role'] === 'teacher') : ?>
                    <option value="<?= $user['id'] ?>"><?= htmlspecialchars($user['first_name'] . ' ' . $user['last_name']) ?></option>
                    <?php endif; ?>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="mb-4">
                <label class="block text-gray-700 text-sm font-bold mb-2" for="course_id">Subject</label>
                <select id="course_id" name="course_id" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold" required>
                    <option value="">Select a subject</option>
                    <?php foreach ($subjects as $subject) : ?>
                    <option value="<?= $subject['id'] ?>"><?= htmlspecialchars($subject['course_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="flex justify-end space-x-4 mt-6">
                <button type="button" class="px-4 py-2 border border-gray-300 rounded-md text-gray-700 hover:bg-gray-50" onclick="closeAssignmentModal()">Cancel</button>
                <button type="submit" name="assign_student" class="px-4 py-2 bg-gold text-navy font-bold rounded-md hover:bg-yellow-500">Assign Student</button>
            </div>
        </form>
    </div>
</div>

<!-- Schedule Modal -->
<div class="modal" id="scheduleModal">
    <div class="modal-content">
        <div class="bg-navy text-white p-4 rounded-t-lg flex justify-between items-center">
            <h3 class="text-lg font-bold">Edit Intake Schedule</h3>
            <button class="text-white" onclick="closeScheduleModal()"><i class="fas fa-times"></i></button>
        </div>
        <form method="POST" class="p-6">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                <div>
                    <label class="block text-gray-700 text-sm font-bold mb-2" for="intake_name">Intake Name</label>
                    <input type="text" id="intake_name" name="intake_name" value="<?= htmlspecialchars($intake_schedule['intake_name']) ?>" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold" required>
                </div>
                <div>
                    <label class="block text-gray-700 text-sm font-bold mb-2" for="intake_year">Intake Year</label>
                    <input type="number" id="intake_year" name="intake_year" value="<?= htmlspecialchars($intake_schedule['intake_year']) ?>" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold" required>
                </div>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                <div>
                    <label class="block text-gray-700 text-sm font-bold mb-2" for="exam_start">Exam Start Date</label>
                    <input type="date" id="exam_start" name="exam_start" value="<?= htmlspecialchars($intake_schedule['exam_start_date']) ?>" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold" required>
                </div>
                <div>
                    <label class="block text-gray-700 text-sm font-bold mb-2" for="exam_end">Exam End Date</label>
                    <input type="date" id="exam_end" name="exam_end" value="<?= htmlspecialchars($intake_schedule['exam_end_date']) ?>" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold" required>
                </div>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                <div>
                    <label class="block text-gray-700 text-sm font-bold mb-2" for="reg_deadline">Registration Deadline</label>
                    <input type="date" id="reg_deadline" name="reg_deadline" value="<?= htmlspecialchars($intake_schedule['registration_deadline']) ?>" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold" required>
                </div>
                <div>
                    <label class="block text-gray-700 text-sm font-bold mb-2" for="results_date">Results Date</label>
                    <input type="date" id="results_date" name="results_date" value="<?= htmlspecialchars($intake_schedule['results_date']) ?>" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold" required>
                </div>
            </div>
            <div class="flex justify-end space-x-4 mt-6">
                <button type="button" class="px-4 py-2 border border-gray-300 rounded-md text-gray-700 hover:bg-gray-50" onclick="closeScheduleModal()">Cancel</button>
                <button type="submit" name="save_schedule" class="px-4 py-2 bg-gold text-navy font-bold rounded-md hover:bg-yellow-500">Save Schedule</button>
            </div>
        </form>
    </div>
</div>

<!-- Delete Confirmation Modal -->
<div class="modal" id="deleteModal">
    <div class="modal-content">
        <div class="bg-red-600 text-white p-4 rounded-t-lg flex justify-between items-center">
            <h3 class="text-lg font-bold">Confirm Deletion</h3>
            <button class="text-white" onclick="closeDeleteModal()"><i class="fas fa-times"></i></button>
        </div>
        <div class="p-6">
            <p class="text-gray-700 mb-4">Are you sure you want to delete this user? This action cannot be undone.</p>
            <form method="POST" id="deleteForm">
                <input type="hidden" name="user_id" id="delete_user_id">
                <input type="hidden" name="user_type" id="delete_user_type">
                <div class="flex justify-end space-x-4">
                    <button type="button" class="px-4 py-2 border border-gray-300 rounded-md text-gray-700 hover:bg-gray-50" onclick="closeDeleteModal()">Cancel</button>
                    <button type="submit" name="delete_user" class="px-4 py-2 bg-red-600 text-white font-bold rounded-md hover:bg-red-700">Delete User</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
// Tab functionality
function openTab(tabName) {
    const tabs = document.querySelectorAll('.tab-content');
    tabs.forEach(tab => {
        tab.classList.remove('active');
    });
    document.getElementById(tabName).classList.add('active');
    const tabButtons = document.querySelectorAll('.tab-button');
    tabButtons.forEach(button => {
        button.classList.remove('active');
    });
    event.currentTarget.classList.add('active');
}

// Modal functions
function openUserModal() {
    document.getElementById('userModal').classList.add('active');
    document.getElementById('overlay').classList.add('active');
}
function closeUserModal() {
    document.getElementById('userModal').classList.remove('active');
    document.getElementById('overlay').classList.remove('active');
    resetUserForm();
}
function openAssignmentModal() {
    document.getElementById('assignmentModal').classList.add('active');
    document.getElementById('overlay').classList.add('active');
}
function closeAssignmentModal() {
    document.getElementById('assignmentModal').classList.remove('active');
    document.getElementById('overlay').classList.remove('active');
}
function openScheduleModal() {
    document.getElementById('scheduleModal').classList.add('active');
    document.getElementById('overlay').classList.add('active');
}
function closeScheduleModal() {
    document.getElementById('scheduleModal').classList.remove('active');
    document.getElementById('overlay').classList.remove('active');
}
function openDeleteModal() {
    document.getElementById('deleteModal').classList.add('active');
    document.getElementById('overlay').classList.add('active');
}
function closeDeleteModal() {
    document.getElementById('deleteModal').classList.remove('active');
    document.getElementById('overlay').classList.remove('active');
}

// Toggle subjects field based on role
function toggleSubjectsField() {
    const role = document.getElementById('role').value;
    const subjectsField = document.getElementById('subjectsField');
    const statusField = document.getElementById('statusField');
    if (role === 'teacher' || role === 'student') {
        subjectsField.style.display = 'block';
    } else {
        subjectsField.style.display = 'none';
    }
    if (role === 'student') {
        statusField.style.display = 'none';
    } else {
        statusField.style.display = 'block';
    }
}

// Edit user function
function editUser(user, role) {
    document.getElementById('userModalTitle').textContent = 'Edit User';
    document.getElementById('user_id').value = user.id;
    document.getElementById('first_name').value = user.first_name || user.first_name || '';
    document.getElementById('last_name').value = user.last_name || user.surname || '';
    document.getElementById('email').value = user.email || '';
    document.getElementById('phone').value = user.phone || '';
    document.getElementById('role').value = role;
    if (role !== 'student') {
        document.getElementById('status').value = user.status || 'active';
    }
    if ((role === 'teacher' || role === 'student') && user.subjects) {
        const subjects = typeof user.subjects === 'string' ? JSON.parse(user.subjects) : user.subjects;
        const subjectSelect = document.getElementById('subjects');
        for (let i = 0; i < subjectSelect.options.length; i++) {
            subjectSelect.options[i].selected = subjects.includes(subjectSelect.options[i].value);
        }
    }
    toggleSubjectsField();
    openUserModal();
}

// Reset user form
function resetUserForm() {
    document.getElementById('userModalTitle').textContent = 'Add New User';
    document.getElementById('user_id').value = '';
    document.getElementById('first_name').value = '';
    document.getElementById('last_name').value = '';
    document.getElementById('email').value = '';
    document.getElementById('phone').value = '';
    document.getElementById('role').value = 'student';
    document.getElementById('status').value = 'active';
    const subjectSelect = document.getElementById('subjects');
    for (let i = 0; i < subjectSelect.options.length; i++) {
        subjectSelect.options[i].selected = false;
    }
    toggleSubjectsField();
}

// Confirm delete function
function confirmDelete(userId, userType) {
    document.getElementById('delete_user_id').value = userId;
    document.getElementById('delete_user_type').value = userType;
    openDeleteModal();
}

// Mobile menu functionality
document.getElementById('menuButton').addEventListener('click', function() {
    document.getElementById('sidebar').classList.add('active');
    document.getElementById('overlay').classList.add('active');
});
document.getElementById('closeSidebar').addEventListener('click', function() {
    document.getElementById('sidebar').classList.remove('active');
    document.getElementById('overlay').classList.remove('active');
});
document.getElementById('overlay').addEventListener('click', function() {
    document.getElementById('sidebar').classList.remove('active');
    document.getElementById('overlay').classList.remove('active');
    closeUserModal();
    closeAssignmentModal();
    closeScheduleModal();
    closeDeleteModal();
});

// Initialize the page
document.addEventListener('DOMContentLoaded', function() {
    toggleSubjectsField();
});
</script>
</body>
</html>