<?php
require_once 'includes/db.php';
require_once 'includes/config.php';

class StudyMaterial {
    private $conn;
    private $table = 'study_materials';
    
    public function __construct() {
        $database = new Database();
        $this->conn = $database->getConnection();
    }
    
    /**
     * Create a new study material
     * @param array $data Material data
     * @param array $fileData Uploaded file data
     * @return array Result with success status
     */
    public function create($data, $fileData) {
        try {
            $this->conn->beginTransaction();
            
            $uploadResult = $this->handleFileUpload($fileData);
            if (!$uploadResult['success']) {
                throw new Exception($uploadResult['error']);
            }
            
            $query = "INSERT INTO " . $this->table . " 
                      (title, description, course_id, category, file_path, file_name, 
                       file_size, file_type, download_count, status, target_audience, uploaded_by, created_at, updated_at) 
                      VALUES (:title, :description, :course_id, :category, :file_path, :file_name, 
                              :file_size, :file_type, 0, :status, :target_audience, :uploaded_by, NOW(), NOW())";
            
            $stmt = $this->conn->prepare($query);
            $result = $stmt->execute([
                ':title' => $data['title'],
                ':description' => $data['description'] ?? '',
                ':course_id' => $data['course_id'],
                ':category' => $data['category'],
                ':file_path' => $uploadResult['file_path'],
                ':file_name' => $uploadResult['file_name'],
                ':file_size' => $uploadResult['file_size'],
                ':file_type' => $uploadResult['file_type'],
                ':uploaded_by' => $_SESSION['user_id'],
                ':status' => $data['status'] ?? 'published',
                ':target_audience' => $data['target_audience'] ?? 'students'
            ]);
            
            if ($result) {
                $materialId = $this->conn->lastInsertId();
                $this->conn->commit();
                
                // Notify users if published
                if (($data['status'] ?? 'published') === 'published') {
                    $this->notifyEnrolledStudents($data['course_id'], $data['title'], $data['target_audience'] ?? 'students');
                }
                
                return ['success' => true, 'material_id' => $materialId];
            }
            
            throw new Exception('Failed to create study material');
            
        } catch (Exception $e) {
            $this->conn->rollback();
            // Clean up uploaded file if database insert failed
            if (isset($uploadResult['full_path']) && file_exists($uploadResult['full_path'])) {
                unlink($uploadResult['full_path']);
            }
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
    
    /**
     * Get all study materials with optional filters - FIXED to prevent duplicates
     * @param array $filters Filter criteria
     * @return array Materials list
     */
    public function getAll($filters = []) {
        $whereClause = "WHERE 1=1";
        $params = [];
        
        if (!empty($filters['course_id'])) {
            $whereClause .= " AND sm.course_id = :course_id";
            $params[':course_id'] = $filters['course_id'];
        }
        
        if (!empty($filters['category'])) {
            $whereClause .= " AND sm.category = :category";
            $params[':category'] = $filters['category'];
        }
        
        if (!empty($filters['status'])) {
            $whereClause .= " AND sm.status = :status";
            $params[':status'] = $filters['status'];
        }
        
        if (!empty($filters['target_audience'])) {
            $whereClause .= " AND sm.target_audience = :target_audience";
            $params[':target_audience'] = $filters['target_audience'];
        }
        
        if (!empty($filters['search'])) {
            $whereClause .= " AND (sm.title LIKE :search OR sm.description LIKE :search)";
            $params[':search'] = '%' . $filters['search'] . '%';
        }
        
        // Filter by uploader for content developers
        if (isset($_SESSION['user_id']) && isset($_SESSION['role']) && $_SESSION['role'] === 'content') {
            $whereClause .= " AND sm.uploaded_by = :uploaded_by";
            $params[':uploaded_by'] = $_SESSION['user_id'];
        }
        
        // FIXED QUERY - Using subquery to prevent duplicates from content_developers table
        $query = "SELECT 
                         sm.id, sm.title, sm.description, sm.course_id, sm.category, 
                         sm.file_path, sm.file_name, sm.file_size, sm.file_type, 
                         sm.download_count, sm.status, sm.target_audience, sm.uploaded_by, 
                         sm.created_at, sm.updated_at, sm.view_count,
                         c.course_name,
                         (SELECT CONCAT(cd2.first_name, ' ', cd2.last_name) 
                          FROM content_developers cd2 
                          WHERE cd2.id = sm.uploaded_by 
                          LIMIT 1) as uploader_name
                  FROM " . $this->table . " sm 
                  INNER JOIN courses c ON sm.course_id = c.id 
                  " . $whereClause . " 
                  GROUP BY sm.id
                  ORDER BY sm.created_at DESC";
        
        if (!empty($filters['limit'])) {
            $query .= " LIMIT " . (int)$filters['limit'];
        }
        
        $stmt = $this->conn->prepare($query);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    /**
     * Get study material by ID
     * @param int $id Material ID
     * @return array|false Material data or false if not found
     */
    public function getById($id) {
        try {
            $query = "SELECT sm.*, c.course_name, 
                             (SELECT CONCAT(cd2.first_name, ' ', cd2.last_name) 
                              FROM content_developers cd2 
                              WHERE cd2.id = sm.uploaded_by 
                              LIMIT 1) as uploader_name
                      FROM " . $this->table . " sm 
                      INNER JOIN courses c ON sm.course_id = c.id 
                      WHERE sm.id = :id
                      LIMIT 1";
            
            $stmt = $this->conn->prepare($query);
            $stmt->execute([':id' => $id]);
            $material = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($material) {
                // Increment view count
                $this->incrementViewCount($id);
            }
            
            return $material;
            
        } catch (PDOException $e) {
            error_log("Error fetching material by ID: " . $e->getMessage());
            return false;
        }
    }
    
    /**
     * Get materials for students based on their enrollments
     * @param int $studentId Student ID
     * @return array Materials list
     */
    public function getForStudent($studentId) {
        try {
            $query = "
                SELECT DISTINCT sm.*, c.course_name
                FROM " . $this->table . " sm
                INNER JOIN courses c ON sm.course_id = c.id
                INNER JOIN enrollments e ON c.id = e.course_id
                WHERE e.user_id = :student_id
                AND sm.status = 'published' 
                AND (sm.target_audience = 'students' OR sm.target_audience = 'both')
                GROUP BY sm.id
                ORDER BY sm.created_at DESC
            ";
            
            $stmt = $this->conn->prepare($query);
            $stmt->execute([':student_id' => $studentId]);
            
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
            
        } catch (PDOException $e) {
            error_log("Error fetching materials for student: " . $e->getMessage());
            return [];
        }
    }
    
    /**
     * Get materials specifically for teachers
     * @param int $courseId Optional course filter
     * @return array Materials for teachers
     */
    public function getForTeachers($courseId = null) {
        try {
            $query = "
                SELECT DISTINCT sm.*, c.course_name
                FROM " . $this->table . " sm
                INNER JOIN courses c ON sm.course_id = c.id
                WHERE sm.status = 'published' 
                AND (sm.target_audience = 'teachers' OR sm.target_audience = 'both')
            ";
            
            $params = [];
            
            if ($courseId) {
                $query .= " AND sm.course_id = :course_id";
                $params[':course_id'] = $courseId;
            }
            
            $query .= " GROUP BY sm.id ORDER BY sm.created_at DESC";
            
            $stmt = $this->conn->prepare($query);
            $stmt->execute($params);
            
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
            
        } catch (PDOException $e) {
            error_log("Error fetching materials for teachers: " . $e->getMessage());
            return [];
        }
    }
    
    /**
     * Update study material
     * @param int $id Material ID
     * @param array $data Updated data
     * @return array Result with success status
     */
    public function update($id, $data) {
        try {
            $query = "UPDATE " . $this->table . " 
                      SET title = :title, 
                          description = :description, 
                          category = :category, 
                          status = :status, 
                          target_audience = :target_audience, 
                          updated_at = NOW() 
                      WHERE id = :id AND uploaded_by = :uploaded_by";
            
            $stmt = $this->conn->prepare($query);
            $result = $stmt->execute([
                ':title' => $data['title'],
                ':description' => $data['description'],
                ':category' => $data['category'],
                ':status' => $data['status'],
                ':target_audience' => $data['target_audience'] ?? 'students',
                ':id' => $id,
                ':uploaded_by' => $_SESSION['user_id']
            ]);
            
            if ($result) {
                return ['success' => true];
            }
            
            return ['success' => false, 'error' => 'Failed to update material'];
            
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
    
    /**
     * Delete study material
     * @param int $id Material ID
     * @return array Result with success status
     */
    public function delete($id) {
        try {
            $material = $this->getById($id);
            if (!$material || $material['uploaded_by'] != $_SESSION['user_id']) {
                throw new Exception('Material not found or unauthorized');
            }
            
            $query = "DELETE FROM " . $this->table . " WHERE id = :id AND uploaded_by = :uploaded_by";
            $stmt = $this->conn->prepare($query);
            $result = $stmt->execute([':id' => $id, ':uploaded_by' => $_SESSION['user_id']]);
            
            if ($result) {
                // Try to delete the actual file
                $this->deleteFile($material);
                
                return ['success' => true];
            }
            
            return ['success' => false, 'error' => 'Failed to delete material'];
            
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
    
    /**
     * Record a download
     * @param int $materialId Material ID
     * @param int $userId User ID (student or teacher)
     * @return bool Success
     */
    public function recordDownload($materialId, $userId) {
        try {
            // Increment download count
            $query = "UPDATE " . $this->table . " 
                      SET download_count = download_count + 1 
                      WHERE id = :id";
            $stmt = $this->conn->prepare($query);
            $stmt->execute([':id' => $materialId]);
            
            // Log the download
            $query = "INSERT INTO study_material_downloads 
                      (material_id, user_id, downloaded_at) 
                      VALUES (:material_id, :user_id, NOW())";
            
            $stmt = $this->conn->prepare($query);
            $stmt->execute([
                ':material_id' => $materialId,
                ':user_id' => $userId
            ]);
            
            return true;
            
        } catch (Exception $e) {
            error_log("Error recording download: " . $e->getMessage());
            return false;
        }
    }
    
    /**
     * Increment view count for a material
     * @param int $materialId Material ID
     * @return bool Success
     */
    private function incrementViewCount($materialId) {
        try {
            $query = "UPDATE " . $this->table . " 
                      SET view_count = COALESCE(view_count, 0) + 1 
                      WHERE id = :id";
            $stmt = $this->conn->prepare($query);
            return $stmt->execute([':id' => $materialId]);
        } catch (Exception $e) {
            error_log("Error incrementing view count: " . $e->getMessage());
            return false;
        }
    }
    
    /**
     * Get download statistics for a material
     * @param int $materialId Material ID
     * @return array Download statistics
     */
    public function getDownloadStats($materialId) {
        try {
            $query = "SELECT 
                        COUNT(DISTINCT user_id) as unique_downloads,
                        COUNT(*) as total_downloads,
                        MAX(downloaded_at) as last_download
                      FROM study_material_downloads 
                      WHERE material_id = :material_id";
            
            $stmt = $this->conn->prepare($query);
            $stmt->execute([':material_id' => $materialId]);
            
            return $stmt->fetch(PDO::FETCH_ASSOC);
            
        } catch (Exception $e) {
            error_log("Error getting download stats: " . $e->getMessage());
            return [
                'unique_downloads' => 0,
                'total_downloads' => 0,
                'last_download' => null
            ];
        }
    }
    
    /**
     * Get popular materials
     * @param int $limit Number of materials to return
     * @return array Popular materials
     */
    public function getPopular($limit = 10) {
        try {
            $query = "SELECT sm.*, c.course_name
                      FROM " . $this->table . " sm
                      INNER JOIN courses c ON sm.course_id = c.id
                      WHERE sm.status = 'published'
                      GROUP BY sm.id
                      ORDER BY sm.download_count DESC, sm.view_count DESC
                      LIMIT :limit";
            
            $stmt = $this->conn->prepare($query);
            $stmt->bindValue(':limit', (int)$limit, PDO::PARAM_INT);
            $stmt->execute();
            
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
            
        } catch (Exception $e) {
            error_log("Error getting popular materials: " . $e->getMessage());
            return [];
        }
    }
    
    /**
     * Handle file upload
     * @param array $fileData Uploaded file data
     * @return array Result with file info
     */
    private function handleFileUpload($fileData) {
        if (!isset($fileData['tmp_name']) || $fileData['error'] !== UPLOAD_ERR_OK) {
            return ['success' => false, 'error' => 'File upload failed'];
        }
        
        $fileSize = $fileData['size'];
        $fileType = strtolower(pathinfo($fileData['name'], PATHINFO_EXTENSION));
        
        // Check file size
        if ($fileSize > MAX_FILE_SIZE) {
            return ['success' => false, 'error' => 'File size exceeds maximum limit of ' . (MAX_FILE_SIZE / 1048576) . 'MB'];
        }
        
        // Check file type
        if (!in_array($fileType, ALLOWED_FILE_TYPES)) {
            return ['success' => false, 'error' => 'File type not allowed. Allowed types: ' . implode(', ', ALLOWED_FILE_TYPES)];
        }
        
        // Generate unique filename
        $fileName = generateUniqueFileName($fileData['name']);
        $uploadDir = STUDY_MATERIALS_DIR;
        
        // Create directory if it doesn't exist
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }
        
        $fullPath = $uploadDir . $fileName;
        
        // Move uploaded file
        if (move_uploaded_file($fileData['tmp_name'], $fullPath)) {
            // Store as relative path in database
            $relativePath = 'uploads/study_materials/' . $fileName;
            
            return [
                'success' => true,
                'file_path' => $relativePath,  // This goes into the database
                'full_path' => $fullPath,      // For cleanup if needed
                'file_name' => $fileName,
                'file_size' => $fileSize,
                'file_type' => strtoupper($fileType)
            ];
        }
        
        return ['success' => false, 'error' => 'Failed to move uploaded file'];
    }
    
    /**
     * Delete file from filesystem
     * @param array $material Material data
     * @return bool Success
     */
    private function deleteFile($material) {
        $filePath = $material['file_path'];
        
        // Try multiple possible file locations
        $possiblePaths = [
            __DIR__ . '/../' . $filePath,
            __DIR__ . '/../uploads/study_materials/' . $material['file_name'],
            $filePath
        ];
        
        foreach ($possiblePaths as $path) {
            if (file_exists($path)) {
                if (unlink($path)) {
                    error_log("File deleted successfully: " . $path);
                    return true;
                }
            }
        }
        
        error_log("Could not find file to delete: " . $filePath);
        return false;
    }
    
    /**
     * Notify enrolled students about new material
     * @param int $courseId Course ID
     * @param string $materialTitle Material title
     * @param string $targetAudience Target audience
     */
    private function notifyEnrolledStudents($courseId, $materialTitle, $targetAudience = 'students') {
        try {
            // Only notify students if the material is for students or both
            if ($targetAudience === 'students' || $targetAudience === 'both') {
                $query = "SELECT DISTINCT user_id FROM enrollments WHERE course_id = :course_id";
                $stmt = $this->conn->prepare($query);
                $stmt->execute([':course_id' => $courseId]);
                $students = $stmt->fetchAll(PDO::FETCH_ASSOC);
                
                foreach ($students as $student) {
                    $this->sendNotification(
                        $student['user_id'], 
                        'general', 
                        "New study material available: {$materialTitle}"
                    );
                }
            }
            
            // Notify teachers if the material is for teachers or both
            if ($targetAudience === 'teachers' || $targetAudience === 'both') {
                // Get teachers for this course
                $query = "SELECT DISTINCT teacher_id 
                          FROM student_teacher_assignments 
                          WHERE course_id = :course_id";
                $stmt = $this->conn->prepare($query);
                $stmt->execute([':course_id' => $courseId]);
                $teachers = $stmt->fetchAll(PDO::FETCH_ASSOC);
                
                foreach ($teachers as $teacher) {
                    error_log("Teacher notification for material: {$materialTitle} to teacher ID: " . $teacher['teacher_id']);
                }
            }
        } catch (Exception $e) {
            error_log("Error notifying users: " . $e->getMessage());
        }
    }
    
    /**
     * Send notification to user
     * @param int $userId User ID
     * @param string $type Notification type
     * @param string $message Notification message
     * @return bool Success
     */
    private function sendNotification($userId, $type, $message) {
        try {
            $query = "INSERT INTO notifications (user_id, type, message, is_read, created_at) 
                      VALUES (:user_id, :type, :message, 0, NOW())";
            $stmt = $this->conn->prepare($query);
            return $stmt->execute([
                ':user_id' => $userId,
                ':type' => $type,
                ':message' => $message
            ]);
        } catch (Exception $e) {
            error_log("Error sending notification: " . $e->getMessage());
            return false;
        }
    }
}
?>