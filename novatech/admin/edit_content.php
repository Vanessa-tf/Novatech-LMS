<?php
// admin/edit_content.php
require_once '../includes/config.php';
require_once '../includes/db.php';

requireRole(ROLE_ADMIN);

$conn = getDatabaseConnection();
$materialId = $_GET['id'] ?? 0;

// Get material details
$stmt = $conn->prepare("SELECT * FROM study_materials WHERE id = ?");
$stmt->execute([$materialId]);
$material = $stmt->fetch();

if (!$material) {
    $_SESSION['error_message'] = 'Content not found';
    header('Location: course_management.php');
    exit();
}

// Get all courses
$courses = $conn->query("SELECT id, course_name FROM courses ORDER BY course_name")->fetchAll();

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title = sanitizeInput($_POST['title']);
    $description = sanitizeInput($_POST['description']);
    $courseId = $_POST['course_id'];
    $category = $_POST['category'];
    $targetAudience = $_POST['target_audience'];
    $status = $_POST['status'];
    
    try {
        $stmt = $conn->prepare("
            UPDATE study_materials 
            SET title = ?, 
                description = ?, 
                course_id = ?, 
                category = ?, 
                target_audience = ?, 
                status = ?,
                updated_at = NOW()
            WHERE id = ?
        ");
        
        $stmt->execute([
            $title, 
            $description, 
            $courseId, 
            $category, 
            $targetAudience, 
            $status,
            $materialId
        ]);
        
        // Log activity
        if (function_exists('logActivity')) {
            logActivity($_SESSION['user_id'], 'updated_content', "Material ID: $materialId - $title");
        }
        
        $_SESSION['success_message'] = 'Content updated successfully!';
        header('Location: course_management.php');
        exit();
        
    } catch (PDOException $e) {
        $error = 'Error updating content: ' . $e->getMessage();
        error_log($error);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Content - NovaTech FET College</title>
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
    <div class="min-h-screen py-8 px-4">
        <div class="max-w-4xl mx-auto">
            <!-- Header -->
            <div class="flex items-center justify-between mb-6">
                <div class="flex items-center">
                    <a href="course_management.php" class="text-navy hover:text-gold mr-4 transition">
                        <i class="fas fa-arrow-left text-2xl"></i>
                    </a>
                    <div>
                        <h1 class="text-3xl font-bold text-navy">Edit Content</h1>
                        <p class="text-gray-600 mt-1">Modify content details and settings</p>
                    </div>
                </div>
                <div class="w-12 h-12 bg-gold rounded-lg flex items-center justify-center">
                    <i class="fas fa-edit text-navy text-xl"></i>
                </div>
            </div>

            <!-- Error Message -->
            <?php if (isset($error)): ?>
                <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded-lg mb-6 flex items-center">
                    <i class="fas fa-exclamation-circle mr-2"></i>
                    <span><?= $error ?></span>
                </div>
            <?php endif; ?>

            <!-- Edit Form -->
            <div class="bg-white rounded-xl shadow-lg p-8">
                <form method="POST" action="" id="editForm">
                    <div class="space-y-6">
                        <!-- Title -->
                        <div>
                            <label class="block text-sm font-semibold text-navy mb-2">
                                <i class="fas fa-heading mr-2"></i>Title <span class="text-red-500">*</span>
                            </label>
                            <input type="text" name="title" value="<?= htmlspecialchars($material['title']) ?>" 
                                   required maxlength="255"
                                   class="w-full px-4 py-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-gold focus:border-transparent"
                                   placeholder="Enter content title">
                            <p class="text-xs text-gray-500 mt-1">Maximum 255 characters</p>
                        </div>

                        <!-- Description -->
                        <div>
                            <label class="block text-sm font-semibold text-navy mb-2">
                                <i class="fas fa-align-left mr-2"></i>Description
                            </label>
                            <textarea name="description" rows="4" 
                                      class="w-full px-4 py-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-gold focus:border-transparent"
                                      placeholder="Enter a brief description of the content"><?= htmlspecialchars($material['description']) ?></textarea>
                            <p class="text-xs text-gray-500 mt-1">Optional but recommended for better discoverability</p>
                        </div>

                        <!-- Course Selection -->
                        <div>
                            <label class="block text-sm font-semibold text-navy mb-2">
                                <i class="fas fa-book mr-2"></i>Course <span class="text-red-500">*</span>
                            </label>
                            <select name="course_id" required 
                                    class="w-full px-4 py-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-gold focus:border-transparent">
                                <option value="">Select Course</option>
                                <?php foreach ($courses as $course): ?>
                                    <option value="<?= $course['id'] ?>" <?= $material['course_id'] == $course['id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($course['course_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <!-- Category -->
                        <div>
                            <label class="block text-sm font-semibold text-navy mb-2">
                                <i class="fas fa-tag mr-2"></i>Category <span class="text-red-500">*</span>
                            </label>
                            <select name="category" required 
                                    class="w-full px-4 py-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-gold focus:border-transparent">
                                <option value="study_guide" <?= $material['category'] === 'study_guide' ? 'selected' : '' ?>>Study Guide</option>
                                <option value="reference" <?= $material['category'] === 'reference' ? 'selected' : '' ?>>Reference Material</option>
                                <option value="worksheet" <?= $material['category'] === 'worksheet' ? 'selected' : '' ?>>Worksheet</option>
                                <option value="notes" <?= $material['category'] === 'notes' ? 'selected' : '' ?>>Notes</option>
                                <option value="lesson_plan" <?= $material['category'] === 'lesson_plan' ? 'selected' : '' ?>>Lesson Plan</option>
                                <option value="teaching_guide" <?= $material['category'] === 'teaching_guide' ? 'selected' : '' ?>>Teaching Guide</option>
                                <option value="answer_key" <?= $material['category'] === 'answer_key' ? 'selected' : '' ?>>Answer Key</option>
                                <option value="other" <?= $material['category'] === 'other' ? 'selected' : '' ?>>Other</option>
                            </select>
                        </div>

                        <!-- Target Audience -->
                        <div>
                            <label class="block text-sm font-semibold text-navy mb-2">
                                <i class="fas fa-users mr-2"></i>Target Audience <span class="text-red-500">*</span>
                            </label>
                            <select name="target_audience" required 
                                    class="w-full px-4 py-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-gold focus:border-transparent">
                                <option value="students" <?= $material['target_audience'] === 'students' ? 'selected' : '' ?>>Students</option>
                                <option value="teachers" <?= $material['target_audience'] === 'teachers' ? 'selected' : '' ?>>Teachers</option>
                                <option value="both" <?= $material['target_audience'] === 'both' ? 'selected' : '' ?>>Both (Students & Teachers)</option>
                            </select>
                        </div>

                        <!-- Status -->
                        <div>
                            <label class="block text-sm font-semibold text-navy mb-2">
                                <i class="fas fa-toggle-on mr-2"></i>Status <span class="text-red-500">*</span>
                            </label>
                            <select name="status" required 
                                    class="w-full px-4 py-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-gold focus:border-transparent">
                                <option value="published" <?= $material['status'] === 'published' ? 'selected' : '' ?>>✓ Published (Visible to users)</option>
                                <option value="draft" <?= $material['status'] === 'draft' ? 'selected' : '' ?>>⏸ Draft (Pending approval)</option>
                                <option value="archived" <?= $material['status'] === 'archived' ? 'selected' : '' ?>>✗ Archived (Hidden)</option>
                            </select>
                        </div>

                        <!-- File Info (Read-only) -->
                        <div class="bg-gray-50 border border-gray-200 p-6 rounded-lg">
                            <h3 class="font-semibold text-navy mb-4 flex items-center">
                                <i class="fas fa-file-alt mr-2 text-blue-500"></i>
                                Current File Information
                            </h3>
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-sm">
                                <div class="flex items-start">
                                    <i class="fas fa-file text-gray-400 mr-3 mt-1"></i>
                                    <div>
                                        <span class="text-gray-600 font-medium">File Name:</span>
                                        <p class="text-navy break-all"><?= htmlspecialchars($material['file_name']) ?></p>
                                    </div>
                                </div>
                                <div class="flex items-start">
                                    <i class="fas fa-file-code text-gray-400 mr-3 mt-1"></i>
                                    <div>
                                        <span class="text-gray-600 font-medium">File Type:</span>
                                        <p class="text-navy"><?= strtoupper($material['file_type']) ?></p>
                                    </div>
                                </div>
                                <div class="flex items-start">
                                    <i class="fas fa-hdd text-gray-400 mr-3 mt-1"></i>
                                    <div>
                                        <span class="text-gray-600 font-medium">File Size:</span>
                                        <p class="text-navy"><?= number_format($material['file_size'] / 1024, 2) ?> KB</p>
                                    </div>
                                </div>
                                <div class="flex items-start">
                                    <i class="fas fa-download text-gray-400 mr-3 mt-1"></i>
                                    <div>
                                        <span class="text-gray-600 font-medium">Downloads:</span>
                                        <p class="text-navy"><?= $material['download_count'] ?></p>
                                    </div>
                                </div>
                                <div class="flex items-start">
                                    <i class="fas fa-calendar text-gray-400 mr-3 mt-1"></i>
                                    <div>
                                        <span class="text-gray-600 font-medium">Uploaded:</span>
                                        <p class="text-navy"><?= date('M d, Y \a\t H:i', strtotime($material['created_at'])) ?></p>
                                    </div>
                                </div>
                                <div class="flex items-start">
                                    <i class="fas fa-edit text-gray-400 mr-3 mt-1"></i>
                                    <div>
                                        <span class="text-gray-600 font-medium">Last Updated:</span>
                                        <p class="text-navy"><?= date('M d, Y \a\t H:i', strtotime($material['updated_at'])) ?></p>
                                    </div>
                                </div>
                            </div>
                            <div class="mt-4 pt-4 border-t border-gray-200">
                                <a href="../<?= $material['file_path'] ?>" target="_blank" download
                                   class="inline-flex items-center text-blue-600 hover:text-blue-800 font-medium bg-blue-50 px-4 py-2 rounded-lg hover:bg-blue-100 transition">
                                    <i class="fas fa-download mr-2"></i>Download Current File
                                </a>
                                <p class="text-xs text-gray-500 mt-2">
                                    <i class="fas fa-info-circle mr-1"></i>
                                    Note: The file itself cannot be replaced. To upload a new file, create new content instead.
                                </p>
                            </div>
                        </div>

                        <!-- Action Buttons -->
                        <div class="flex gap-4 pt-6 border-t">
                            <button type="submit" 
                                    class="flex-1 bg-gold text-navy font-bold py-3 px-6 rounded-lg hover:bg-yellow-500 transition flex items-center justify-center">
                                <i class="fas fa-save mr-2"></i>Save Changes
                            </button>
                            <a href="course_management.php" 
                               class="flex-1 bg-gray-200 text-gray-700 font-bold py-3 px-6 rounded-lg hover:bg-gray-300 transition text-center flex items-center justify-center">
                                <i class="fas fa-times mr-2"></i>Cancel
                            </a>
                        </div>
                    </div>
                </form>
            </div>

            <!-- Additional Info Card -->
            <div class="bg-blue-50 border border-blue-200 rounded-lg p-4 mt-6">
                <h4 class="font-semibold text-blue-900 mb-2 flex items-center">
                    <i class="fas fa-lightbulb mr-2"></i>Tips for Editing Content
                </h4>
                <ul class="text-sm text-blue-800 space-y-1">
                    <li><i class="fas fa-check mr-2"></i>Use clear, descriptive titles that help users find the content</li>
                    <li><i class="fas fa-check mr-2"></i>Add detailed descriptions to improve searchability</li>
                    <li><i class="fas fa-check mr-2"></i>Ensure the category and target audience are accurately set</li>
                    <li><i class="fas fa-check mr-2"></i>Review the status before saving - published content is immediately visible</li>
                </ul>
            </div>
        </div>
    </div>

    <script>
        // Form validation
        document.getElementById('editForm').addEventListener('submit', function(e) {
            const title = document.querySelector('[name="title"]').value.trim();
            const courseId = document.querySelector('[name="course_id"]').value;
            
            if (!title) {
                e.preventDefault();
                alert('Please enter a title for the content');
                return false;
            }
            
            if (!courseId) {
                e.preventDefault();
                alert('Please select a course');
                return false;
            }
            
            return true;
        });

        // Character counter for title
        const titleInput = document.querySelector('[name="title"]');
        titleInput.addEventListener('input', function() {
            const remaining = 255 - this.value.length;
            const label = this.previousElementSibling;
            if (remaining < 50) {
                label.innerHTML = label.innerHTML.split('(')[0] + `(${remaining} characters remaining)`;
            }
        });

        // Confirmation for status change
        const statusSelect = document.querySelector('[name="status"]');
        const originalStatus = '<?= $material['status'] ?>';
        statusSelect.addEventListener('change', function() {
            if (originalStatus !== this.value) {
                if (this.value === 'published') {
                    if (!confirm('Are you sure you want to publish this content? It will be immediately visible to users.')) {
                        this.value = originalStatus;
                    }
                } else if (this.value === 'archived') {
                    if (!confirm('Are you sure you want to archive this content? It will be hidden from users.')) {
                        this.value = originalStatus;
                    }
                }
            }
        });
    </script>
</body>
</html>