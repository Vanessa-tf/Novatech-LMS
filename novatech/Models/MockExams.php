<?php
require_once 'includes/db.php';
require_once 'includes/config.php';

class MockExam {
    private $conn;
    private $table = 'mock_exams';
    
    public function __construct() {
        $database = new Database();
        $this->conn = $database->getConnection();
    }
    
    public function create($data) {
        try {
            $this->conn->beginTransaction();
            
            $query = "INSERT INTO " . $this->table . " 
                      (course_id, title, description, questions, duration, marking_type, is_active, start_date, marking_deadline) 
                      VALUES (:course_id, :title, :description, :questions, :duration, :marking_type, :is_active, :start_date, :marking_deadline)";
            
            $stmt = $this->conn->prepare($query);
            $result = $stmt->execute([
                ':course_id' => $data['course_id'],
                ':title' => $data['title'],
                ':description' => $data['description'] ?? '',
                ':questions' => json_encode($data['questions'] ?? []),
                ':duration' => $data['duration'],
                ':marking_type' => $data['marking_type'] ?? 'auto',
                ':is_active' => $data['is_active'] ?? 1,
                ':start_date' => $data['start_date'] ?? date('Y-m-d'),
                ':marking_deadline' => $data['marking_deadline'] ?? null
            ]);
            
            if ($result) {
                $examId = $this->conn->lastInsertId();
                $this->conn->commit();
                
                if (($data['is_active'] ?? 1) == 1) {
                    $this->notifyEnrolledStudents($data['course_id'], $data['title']);
                }
                
                return ['success' => true, 'exam_id' => $examId];
            }
            
            throw new Exception('Failed to create mock exam');
            
        } catch (Exception $e) {
            $this->conn->rollback();
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
    
    public function getAll($filters = []) {
        $whereClause = "WHERE 1=1";
        $params = [];
        
        if (!empty($filters['course_id'])) {
            $whereClause .= " AND me.course_id = :course_id";
            $params[':course_id'] = $filters['course_id'];
        }
        
        if (isset($filters['is_active'])) {
            $whereClause .= " AND me.is_active = :is_active";
            $params[':is_active'] = $filters['is_active'];
        }
        
        if (!empty($filters['search'])) {
            $whereClause .= " AND (me.title LIKE :search OR me.description LIKE :search)";
            $params[':search'] = '%' . $filters['search'] . '%';
        }
        
        $query = "SELECT me.id, me.course_id, me.title, me.description, me.duration, 
                         me.marking_type, me.is_active, me.start_date, me.marking_deadline, me.created_at,
                         c.course_name,
                         (SELECT COUNT(*) FROM mock_exam_attempts WHERE exam_id = me.id) as attempt_count
                  FROM " . $this->table . " me 
                  JOIN courses c ON me.course_id = c.id 
                  " . $whereClause . " 
                  ORDER BY me.created_at DESC";
        
        if (!empty($filters['limit'])) {
            $query .= " LIMIT " . (int)$filters['limit'];
        }
        
        $stmt = $this->conn->prepare($query);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }
    
    public function getById($id) {
        $query = "SELECT me.*, c.course_name,
                         (SELECT COUNT(*) FROM mock_exam_attempts WHERE exam_id = me.id) as attempt_count
                  FROM " . $this->table . " me 
                  JOIN courses c ON me.course_id = c.id 
                  WHERE me.id = :id";
        
        $stmt = $this->conn->prepare($query);
        $stmt->execute([':id' => $id]);
        $exam = $stmt->fetch();
        
        if ($exam && isset($exam['questions'])) {
            $exam['questions'] = json_decode($exam['questions'], true);
        }
        
        return $exam;
    }
    
    public function update($id, $data) {
        try {
            $query = "UPDATE " . $this->table . " 
                      SET title = :title, description = :description, questions = :questions,
                          duration = :duration, marking_type = :marking_type, is_active = :is_active,
                          marking_deadline = :marking_deadline
                      WHERE id = :id";
            
            $stmt = $this->conn->prepare($query);
            $result = $stmt->execute([
                ':title' => $data['title'],
                ':description' => $data['description'],
                ':questions' => json_encode($data['questions'] ?? []),
                ':duration' => $data['duration'],
                ':marking_type' => $data['marking_type'],
                ':is_active' => $data['is_active'],
                ':marking_deadline' => $data['marking_deadline'] ?? null,
                ':id' => $id
            ]);
            
            if ($result) {
                return ['success' => true];
            }
            
            return ['success' => false, 'error' => 'Failed to update exam'];
            
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
    
    public function delete($id) {
        try {
            $checkQuery = "SELECT COUNT(*) as count FROM mock_exam_attempts WHERE exam_id = :id";
            $checkStmt = $this->conn->prepare($checkQuery);
            $checkStmt->execute([':id' => $id]);
            $result = $checkStmt->fetch();
            
            if ($result['count'] > 0) {
                return [
                    'success' => false, 
                    'error' => "Cannot delete exam: {$result['count']} student attempts found."
                ];
            }
            
            $query = "DELETE FROM " . $this->table . " WHERE id = :id";
            $stmt = $this->conn->prepare($query);
            $result = $stmt->execute([':id' => $id]);
            
            if ($result) {
                return ['success' => true];
            }
            
            return ['success' => false, 'error' => 'Failed to delete exam'];
            
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
    
    public function getStudentAttempts($studentId, $examId = null) {
        $whereClause = "WHERE mea.user_id = :student_id";
        $params = [':student_id' => $studentId];
        
        if ($examId) {
            $whereClause .= " AND mea.exam_id = :exam_id";
            $params[':exam_id'] = $examId;
        }
        
        $query = "SELECT mea.*, me.title as exam_title, me.duration, c.course_name
                  FROM mock_exam_attempts mea
                  JOIN mock_exams me ON mea.exam_id = me.id
                  JOIN courses c ON me.course_id = c.id
                  " . $whereClause . "
                  ORDER BY mea.start_time DESC";
        
        $stmt = $this->conn->prepare($query);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }
    
    public function recordAttempt($examId, $studentId, $answers = null) {
        try {
            $query = "INSERT INTO mock_exam_attempts (exam_id, user_id, start_time, answers) 
                      VALUES (:exam_id, :user_id, NOW(), :answers)";
            
            $stmt = $this->conn->prepare($query);
            $result = $stmt->execute([
                ':exam_id' => $examId,
                ':user_id' => $studentId,
                ':answers' => $answers ? json_encode($answers) : null
            ]);
            
            if ($result) {
                return ['success' => true, 'attempt_id' => $this->conn->lastInsertId()];
            }
            
            return ['success' => false, 'error' => 'Failed to record attempt'];
            
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
    
    public function submitAttempt($attemptId, $answers, $score = null) {
        try {
            $query = "UPDATE mock_exam_attempts 
                      SET answers = :answers, score = :score, completed_at = NOW() 
                      WHERE id = :id";
            
            $stmt = $this->conn->prepare($query);
            $result = $stmt->execute([
                ':answers' => json_encode($answers),
                ':score' => $score,
                ':id' => $attemptId
            ]);
            
            if ($result) {
                return ['success' => true];
            }
            
            return ['success' => false, 'error' => 'Failed to submit attempt'];
            
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
    
    private function notifyEnrolledStudents($courseId, $examTitle) {
        try {
            $query = "SELECT DISTINCT user_id FROM enrollments WHERE course_id = :course_id";
            $stmt = $this->conn->prepare($query);
            $stmt->execute([':course_id' => $courseId]);
            $students = $stmt->fetchAll();
            
            foreach ($students as $student) {
                sendNotification(
                    $student['user_id'], 
                    'exam', 
                    "New mock exam available: {$examTitle}"
                );
            }
        } catch (Exception $e) {
            error_log("Error notifying students: " . $e->getMessage());
        }
    }
}
?>