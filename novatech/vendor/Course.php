<?php
require_once 'includes/db.php';
require_once 'includes/config.php';

class Course {
    private $conn;
    private $table = 'courses';
    private $content_table = 'course_content';
    
    public function __construct() {
        $database = new Database();
        $this->conn = $database->getConnection();
    }
    
    // Get all courses from courses table
    public function getAll($filters = []) {
        $whereClause = "WHERE 1=1";
        $params = [];
        
        if (!empty($filters['search'])) {
            $whereClause .= " AND c.course_name LIKE :search";
            $params[':search'] = '%' . $filters['search'] . '%';
        }
        
        $query = "SELECT c.id, c.course_name,
                         (SELECT COUNT(*) FROM enrollments WHERE course_id = c.id) as enrollment_count,
                         (SELECT COUNT(*) FROM course_content WHERE course_id = c.id) as content_count
                  FROM " . $this->table . " c 
                  " . $whereClause . " 
                  ORDER BY c.course_name ASC";
        
        if (!empty($filters['limit'])) {
            $query .= " LIMIT " . (int)$filters['limit'];
        }
        
        $stmt = $this->conn->prepare($query);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    // Get course by ID
    public function getById($id) {
        $query = "SELECT c.*,
                         (SELECT COUNT(*) FROM enrollments WHERE course_id = c.id) as enrollment_count,
                         (SELECT COUNT(*) FROM course_content WHERE course_id = c.id) as content_count
                  FROM " . $this->table . " c 
                  WHERE c.id = :id";
        
        $stmt = $this->conn->prepare($query);
        $stmt->execute([':id' => $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    // Get course content (from course_content table)
    public function getCourseContent($courseId) {
        $query = "SELECT * FROM " . $this->content_table . " 
                  WHERE course_id = :course_id 
                  ORDER BY order_index ASC";
        
        $stmt = $this->conn->prepare($query);
        $stmt->execute([':course_id' => $courseId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    // Get single content item by ID with course information
    public function getContentById($contentId) {
        $query = "SELECT cc.*, c.course_name, c.id as course_id
                  FROM " . $this->content_table . " cc 
                  JOIN " . $this->table . " c ON cc.course_id = c.id
                  WHERE cc.id = :id";
        
        $stmt = $this->conn->prepare($query);
        $stmt->execute([':id' => $contentId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    // Get content by ID and type (with validation)
    public function getContentByIdAndType($contentId, $contentType) {
        $query = "SELECT cc.*, c.course_name, c.id as course_id
                  FROM " . $this->content_table . " cc 
                  JOIN " . $this->table . " c ON cc.course_id = c.id
                  WHERE cc.id = :id AND cc.content_type = :type";
        
        $stmt = $this->conn->prepare($query);
        $stmt->execute([
            ':id' => $contentId,
            ':type' => $contentType
        ]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    // Create new course content item
    public function createContent($data) {
        try {
            $query = "INSERT INTO " . $this->content_table . " 
                      (course_id, content_type, title, description, url, order_index, quiz_content, quiz_settings, open_date, close_date) 
                      VALUES (:course_id, :content_type, :title, :description, :url, :order_index, :quiz_content, :quiz_settings, :open_date, :close_date)";
            
            $stmt = $this->conn->prepare($query);
            $result = $stmt->execute([
                ':course_id' => $data['course_id'],
                ':content_type' => $data['content_type'],
                ':title' => $data['title'],
                ':description' => $data['description'] ?? '',
                ':url' => $data['url'] ?? '',
                ':order_index' => $data['order_index'],
                ':quiz_content' => $data['quiz_content'] ?? '',
                ':quiz_settings' => $data['quiz_settings'] ?? null,
                ':open_date' => $data['open_date'] ?? null,
                ':close_date' => $data['close_date'] ?? null
            ]);
            
            if ($result) {
                $contentId = $this->conn->lastInsertId();
                return ['success' => true, 'content_id' => $contentId];
            }
            
            return ['success' => false, 'error' => 'Failed to create content'];
            
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
    
    // Update course content - UPDATED TO INCLUDE open_date & close_date
    public function updateContent($id, $data) {
        try {
            $query = "UPDATE " . $this->content_table . " 
                      SET title = :title, 
                          description = :description, 
                          url = :url, 
                          order_index = :order_index,
                          quiz_content = :quiz_content,
                          quiz_settings = :quiz_settings,
                          open_date = :open_date,
                          close_date = :close_date
                      WHERE id = :id";
            
            $stmt = $this->conn->prepare($query);
            $result = $stmt->execute([
                ':title' => $data['title'],
                ':description' => $data['description'] ?? '',
                ':url' => $data['url'] ?? '',
                ':order_index' => $data['order_index'],
                ':quiz_content' => $data['quiz_content'] ?? '',
                ':quiz_settings' => $data['quiz_settings'] ?? null,
                ':open_date' => $data['open_date'] ?? null,
                ':close_date' => $data['close_date'] ?? null,
                ':id' => $id
            ]);
            
            if ($result) {
                return ['success' => true];
            }
            
            return ['success' => false, 'error' => 'Failed to update content'];
            
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
    
    // Delete course content
    public function deleteContent($id) {
        try {
            $query = "DELETE FROM " . $this->content_table . " WHERE id = :id";
            $stmt = $this->conn->prepare($query);
            $result = $stmt->execute([':id' => $id]);
            
            if ($result) {
                return ['success' => true];
            }
            
            return ['success' => false, 'error' => 'Failed to delete content'];
            
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
    
    // Create new course (in courses table)
    public function create($data) {
        try {
            $query = "INSERT INTO " . $this->table . " (course_name) VALUES (:course_name)";
            
            $stmt = $this->conn->prepare($query);
            $result = $stmt->execute([':course_name' => $data['course_name']]);
            
            if ($result) {
                $courseId = $this->conn->lastInsertId();
                return ['success' => true, 'course_id' => $courseId];
            }
            
            return ['success' => false, 'error' => 'Failed to create course'];
            
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
    
    // Update course
    public function update($id, $data) {
        try {
            $query = "UPDATE " . $this->table . " 
                      SET course_name = :course_name
                      WHERE id = :id";
            
            $stmt = $this->conn->prepare($query);
            $result = $stmt->execute([
                ':course_name' => $data['course_name'],
                ':id' => $id
            ]);
            
            if ($result) {
                return ['success' => true];
            }
            
            return ['success' => false, 'error' => 'Failed to update course'];
            
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
    
    // Delete course
    public function delete($id) {
        try {
            // Check for dependencies
            $checkQuery = "SELECT 
                            (SELECT COUNT(*) FROM enrollments WHERE course_id = :id) as enrollment_count,
                            (SELECT COUNT(*) FROM study_materials WHERE course_id = :id) as material_count,
                            (SELECT COUNT(*) FROM mock_exams WHERE course_id = :id) as exam_count,
                            (SELECT COUNT(*) FROM live_lessons WHERE course_id = :id) as lesson_count,
                            (SELECT COUNT(*) FROM course_content WHERE course_id = :id) as content_count";
            
            $checkStmt = $this->conn->prepare($checkQuery);
            $checkStmt->execute([':id' => $id]);
            $counts = $checkStmt->fetch(PDO::FETCH_ASSOC);
            
            $totalContent = ($counts['enrollment_count'] ?? 0) + 
                           ($counts['material_count'] ?? 0) + 
                           ($counts['exam_count'] ?? 0) + 
                           ($counts['lesson_count'] ?? 0) +
                           ($counts['content_count'] ?? 0);
            
            if ($totalContent > 0) {
                return [
                    'success' => false, 
                    'error' => "Cannot delete course: {$totalContent} associated items found."
                ];
            }
            
            $query = "DELETE FROM " . $this->table . " WHERE id = :id";
            $stmt = $this->conn->prepare($query);
            $result = $stmt->execute([':id' => $id]);
            
            if ($result) {
                return ['success' => true];
            }
            
            return ['success' => false, 'error' => 'Failed to delete course'];
            
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
    
    // Get courses with statistics
    public function getCoursesWithStats() {
        $query = "SELECT c.id, c.course_name,
                         (SELECT COUNT(*) FROM enrollments WHERE course_id = c.id) as enrollment_count,
                         (SELECT COUNT(*) FROM study_materials WHERE course_id = c.id) as material_count,
                         (SELECT COUNT(*) FROM mock_exams WHERE course_id = c.id) as exam_count,
                         (SELECT COUNT(*) FROM live_lessons WHERE course_id = c.id) as lesson_count,
                         (SELECT COUNT(*) FROM course_content WHERE course_id = c.id) as content_count
                  FROM " . $this->table . " c 
                  ORDER BY c.course_name ASC";
        
        $stmt = $this->conn->prepare($query);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    // Get popular courses
    public function getPopularCourses($limit = 5) {
        $query = "SELECT c.id, c.course_name,
                         (SELECT COUNT(*) FROM enrollments WHERE course_id = c.id) as enrollment_count
                  FROM " . $this->table . " c 
                  ORDER BY enrollment_count DESC, c.course_name ASC
                  LIMIT " . (int)$limit;
        
        $stmt = $this->conn->prepare($query);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    // ===== QUIZ-SPECIFIC METHODS (UPDATED FOR LOCKDOWN SYSTEM) =====
    
    // Get quiz by ID with full details
    public function getQuizById($quiz_id) {
        try {
            $query = "SELECT cc.*, c.course_name 
                      FROM " . $this->content_table . " cc
                      LEFT JOIN " . $this->table . " c ON cc.course_id = c.id
                      WHERE cc.id = :id AND cc.content_type = 'quiz'";
            
            $stmt = $this->conn->prepare($query);
            $stmt->execute([':id' => $quiz_id]);
            return $stmt->fetch(PDO::FETCH_ASSOC);
            
        } catch (Exception $e) {
            error_log("Error fetching quiz: " . $e->getMessage());
            return null;
        }
    }
    
    // Get all quizzes with attempt statistics (UPDATED FOR LOCKDOWN SYSTEM)
    public function getAllQuizzes($filters = []) {
        try {
            $whereClause = "WHERE cc.content_type = 'quiz'";
            $params = [];
            
            if (!empty($filters['course_id'])) {
                $whereClause .= " AND cc.course_id = :course_id";
                $params[':course_id'] = $filters['course_id'];
            }
            
            $query = "SELECT cc.*, c.course_name,
                             COUNT(DISTINCT lqa.id) as attempt_count,
                             COUNT(DISTINCT lqa.user_id) as unique_students,
                             AVG(lqa.percentage) as avg_score,
                             SUM(CASE WHEN lqa.violations >= 3 THEN 1 ELSE 0 END) as high_violation_count,
                             MAX(lqa.submitted_at) as last_attempt_date
                      FROM " . $this->content_table . " cc
                      LEFT JOIN " . $this->table . " c ON cc.course_id = c.id
                      LEFT JOIN lockdown_quiz_attempts lqa ON cc.id = lqa.content_id
                      " . $whereClause . "
                      GROUP BY cc.id, cc.course_id, cc.title, cc.description, c.course_name
                      ORDER BY cc.title ASC";
            
            $stmt = $this->conn->prepare($query);
            $stmt->execute($params);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
            
        } catch (Exception $e) {
            error_log("Error fetching quizzes: " . $e->getMessage());
            return [];
        }
    }
    
    // Get quiz attempts for a specific quiz (UPDATED FOR LOCKDOWN SYSTEM)
    public function getQuizAttempts($quiz_id, $filters = []) {
        try {
            $whereClause = "WHERE lqa.content_id = :quiz_id";
            $params = [':quiz_id' => $quiz_id];
            
            if (!empty($filters['student_id'])) {
                $whereClause .= " AND lqa.user_id = :student_id";
                $params[':student_id'] = $filters['student_id'];
            }
            
            $query = "SELECT lqa.*, 
                             s.first_name, s.surname, s.email,
                             cc.title as quiz_title,
                             c.course_name
                      FROM lockdown_quiz_attempts lqa
                      JOIN students s ON lqa.user_id = s.id
                      JOIN course_content cc ON lqa.content_id = cc.id
                      JOIN courses c ON lqa.course_id = c.id
                      " . $whereClause . "
                      ORDER BY lqa.submitted_at DESC";
            
            $stmt = $this->conn->prepare($query);
            $stmt->execute($params);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
            
        } catch (Exception $e) {
            error_log("Error fetching quiz attempts: " . $e->getMessage());
            return [];
        }
    }
    
    // Get violations for a specific attempt
    public function getQuizViolations($attempt_id) {
        try {
            $query = "SELECT * FROM quiz_violations 
                      WHERE attempt_id = :attempt_id 
                      ORDER BY logged_at ASC";
            
            $stmt = $this->conn->prepare($query);
            $stmt->execute([':attempt_id' => $attempt_id]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
            
        } catch (Exception $e) {
            error_log("Error fetching violations: " . $e->getMessage());
            return [];
        }
    }
    
    // Calculate total marks from quiz content
    public function calculateQuizMarks($quiz_content_json) {
        try {
            $questions = json_decode($quiz_content_json, true);
            if (!is_array($questions)) return 0;
            
            $total_marks = 0;
            foreach ($questions as $question) {
                $total_marks += ($question['marks'] ?? 1);
            }
            return $total_marks;
            
        } catch (Exception $e) {
            return 0;
        }
    }
}
?>