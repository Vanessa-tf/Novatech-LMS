<?php
require_once 'includes/db.php';
require_once 'includes/config.php';

class LiveLesson {
    private $conn;
    private $table = 'live_lessons';
    
    public function __construct() {
        $database = new Database();
        $this->conn = $database->getConnection();
    }
    
    public function create($data) {
        try {
            $query = "INSERT INTO " . $this->table . " 
                      (course_id, lesson_name, date, start_time, end_time, link, recording_link) 
                      VALUES (:course_id, :lesson_name, :date, :start_time, :end_time, :link, :recording_link)";
            
            $stmt = $this->conn->prepare($query);
            $result = $stmt->execute([
                ':course_id' => $data['course_id'],
                ':lesson_name' => $data['lesson_name'],
                ':date' => $data['date'],
                ':start_time' => $data['start_time'],
                ':end_time' => $data['end_time'],
                ':link' => $data['link'] ?? $this->generateMeetingLink($data['meeting_platform'] ?? 'teams'),
                ':recording_link' => null
            ]);
            
            if ($result) {
                $lessonId = $this->conn->lastInsertId();
                $this->notifyEnrolledStudents($data['course_id'], $data['lesson_name'], $data['date'], $data['start_time']);
                return ['success' => true, 'lesson_id' => $lessonId];
            }
            
            return ['success' => false, 'error' => 'Failed to create lesson'];
            
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
    
    public function getUpcoming($filters = []) {
        $whereClause = "WHERE ll.date >= CURDATE()";
        $params = [];
        
        if (!empty($filters['course_id'])) {
            $whereClause .= " AND ll.course_id = :course_id";
            $params[':course_id'] = $filters['course_id'];
        }
        
        $query = "SELECT ll.id, ll.course_id, ll.lesson_name, ll.date, 
                         ll.start_time, ll.end_time, ll.link, ll.recording_link,
                         c.course_name
                  FROM " . $this->table . " ll 
                  JOIN courses c ON ll.course_id = c.id 
                  " . $whereClause . " 
                  ORDER BY ll.date, ll.start_time";
        
        if (!empty($filters['limit'])) {
            $query .= " LIMIT " . (int)$filters['limit'];
        }
        
        $stmt = $this->conn->prepare($query);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }
    
    public function getPast($filters = []) {
        $whereClause = "WHERE ll.date < CURDATE() OR (ll.date = CURDATE() AND ll.end_time < CURTIME())";
        $params = [];
        
        if (!empty($filters['course_id'])) {
            $whereClause .= " AND ll.course_id = :course_id";
            $params[':course_id'] = $filters['course_id'];
        }
        
        $query = "SELECT ll.id, ll.course_id, ll.lesson_name, ll.date, 
                         ll.start_time, ll.end_time, ll.link, ll.recording_link,
                         c.course_name
                  FROM " . $this->table . " ll 
                  JOIN courses c ON ll.course_id = c.id 
                  " . $whereClause . " 
                  ORDER BY ll.date DESC, ll.start_time DESC";
        
        if (!empty($filters['limit'])) {
            $query .= " LIMIT " . (int)$filters['limit'];
        }
        
        $stmt = $this->conn->prepare($query);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }
    
    public function getAll($filters = []) {
        $whereClause = "WHERE 1=1";
        $params = [];
        
        if (!empty($filters['course_id'])) {
            $whereClause .= " AND ll.course_id = :course_id";
            $params[':course_id'] = $filters['course_id'];
        }
        
        if (!empty($filters['search'])) {
            $whereClause .= " AND ll.lesson_name LIKE :search";
            $params[':search'] = '%' . $filters['search'] . '%';
        }
        
        $query = "SELECT ll.id, ll.course_id, ll.lesson_name, ll.date, 
                         ll.start_time, ll.end_time, ll.link, ll.recording_link,
                         c.course_name
                  FROM " . $this->table . " ll 
                  JOIN courses c ON ll.course_id = c.id 
                  " . $whereClause . " 
                  ORDER BY ll.date DESC, ll.start_time DESC";
        
        if (!empty($filters['limit'])) {
            $query .= " LIMIT " . (int)$filters['limit'];
        }
        
        $stmt = $this->conn->prepare($query);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }
    
    public function getById($id) {
        $query = "SELECT ll.*, c.course_name 
                  FROM " . $this->table . " ll 
                  JOIN courses c ON ll.course_id = c.id 
                  WHERE ll.id = :id";
        
        $stmt = $this->conn->prepare($query);
        $stmt->execute([':id' => $id]);
        return $stmt->fetch();
    }
    
    public function update($id, $data) {
        try {
            $query = "UPDATE " . $this->table . " 
                      SET lesson_name = :lesson_name, date = :date, start_time = :start_time, 
                          end_time = :end_time, link = :link
                      WHERE id = :id";
            
            $stmt = $this->conn->prepare($query);
            $result = $stmt->execute([
                ':lesson_name' => $data['lesson_name'],
                ':date' => $data['date'],
                ':start_time' => $data['start_time'],
                ':end_time' => $data['end_time'],
                ':link' => $data['link'],
                ':id' => $id
            ]);
            
            if ($result) {
                return ['success' => true];
            }
            
            return ['success' => false, 'error' => 'Failed to update lesson'];
            
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
    
    public function delete($id) {
        try {
            $lesson = $this->getById($id);
            if (!$lesson) {
                throw new Exception('Lesson not found');
            }
            
            $query = "DELETE FROM " . $this->table . " WHERE id = :id";
            $stmt = $this->conn->prepare($query);
            $result = $stmt->execute([':id' => $id]);
            
            if ($result) {
                return ['success' => true];
            }
            
            return ['success' => false, 'error' => 'Failed to delete lesson'];
            
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
    
    public function updateRecordingLink($id, $recordingLink) {
        try {
            $query = "UPDATE " . $this->table . " 
                      SET recording_link = :recording_link 
                      WHERE id = :id";
            
            $stmt = $this->conn->prepare($query);
            return $stmt->execute([
                ':recording_link' => $recordingLink, 
                ':id' => $id
            ]);
        } catch (Exception $e) {
            error_log("Error updating recording link: " . $e->getMessage());
            return false;
        }
    }
    
    public function getTodaysLessons() {
        $query = "SELECT ll.*, c.course_name 
                  FROM " . $this->table . " ll 
                  JOIN courses c ON ll.course_id = c.id 
                  WHERE ll.date = CURDATE()
                  ORDER BY ll.start_time";
        
        $stmt = $this->conn->prepare($query);
        $stmt->execute();
        return $stmt->fetchAll();
    }
    
    private function generateMeetingLink($platform) {
        $meetingId = rand(100000000, 999999999);
        switch ($platform) {
            case 'zoom':
                return "https://zoom.us/j/{$meetingId}";
            case 'teams':
                return "https://teams.microsoft.com/l/meetup-join/19%3amee_{$meetingId}";
            case 'meet':
                return "https://meet.google.com/{$meetingId}";
            default:
                return "https://teams.microsoft.com/l/meetup-join/19%3amee_{$meetingId}";
        }
    }
    
    private function notifyEnrolledStudents($courseId, $lessonName, $date, $time) {
        try {
            $query = "SELECT DISTINCT user_id FROM enrollments WHERE course_id = :course_id";
            $stmt = $this->conn->prepare($query);
            $stmt->execute([':course_id' => $courseId]);
            $students = $stmt->fetchAll();
            
            foreach ($students as $student) {
                sendNotification(
                    $student['user_id'], 
                    'live_lesson', 
                    "New live lesson '{$lessonName}' scheduled for {$date} at {$time}"
                );
            }
        } catch (Exception $e) {
            error_log("Error notifying students: " . $e->getMessage());
        }
    }
}
?>