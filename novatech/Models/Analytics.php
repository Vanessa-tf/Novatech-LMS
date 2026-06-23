<?php
require_once 'includes/db.php';
require_once 'includes/config.php';

class Analytics {
    private $conn;
    
    public function __construct() {
        $database = new Database();
        $this->conn = $database->getConnection();
    }
    
    public function getDashboardStats($content_developer_id = null) {
        $stats = [
            'total_materials' => 0,
            'total_downloads' => 0,
            'total_exams' => 0,
            'total_lessons' => 0,
            'total_courses' => 0
        ];
        
        try {
            // Get material stats
            $whereClause = $content_developer_id ? "WHERE uploaded_by = :content_developer_id" : "";
            $params = $content_developer_id ? [':content_developer_id' => $content_developer_id] : [];
            
            $query = "SELECT COUNT(*) as total_materials, SUM(download_count) as total_downloads
                      FROM study_materials " . $whereClause;
            $stmt = $this->conn->prepare($query);
            $stmt->execute($params);
            $result = $stmt->fetch();
            
            $stats['total_materials'] = $result['total_materials'] ?? 0;
            $stats['total_downloads'] = $result['total_downloads'] ?? 0;
            
            // Get exam stats
            $query = "SELECT COUNT(*) as total_exams FROM mock_exams";
            $stmt = $this->conn->prepare($query);
            $stmt->execute();
            $result = $stmt->fetch();
            $stats['total_exams'] = $result['total_exams'] ?? 0;
            
            // Get lesson stats
            $query = "SELECT COUNT(*) as total_lessons FROM live_lessons";
            $stmt = $this->conn->prepare($query);
            $stmt->execute();
            $result = $stmt->fetch();
            $stats['total_lessons'] = $result['total_lessons'] ?? 0;
            
            // Get course stats from courses table
            $query = "SELECT COUNT(*) as total_courses FROM courses";
            $stmt = $this->conn->prepare($query);
            $stmt->execute();
            $result = $stmt->fetch();
            $stats['total_courses'] = $result['total_courses'] ?? 0;
            
        } catch (Exception $e) {
            error_log("Error getting dashboard stats: " . $e->getMessage());
        }
        
        return $stats;
    }
    
    public function getTopMaterials($content_developer_id = null, $limit = 5) {
        try {
            $whereClause = $content_developer_id ? "WHERE sm.uploaded_by = :content_developer_id" : "";
            $params = [];
            if ($content_developer_id) {
                $params[':content_developer_id'] = $content_developer_id;
            }
            
            $query = "SELECT sm.id, sm.title, sm.download_count, c.course_name,
                             CONCAT(cd.first_name, ' ', cd.last_name) as uploaded_by_name
                      FROM study_materials sm
                      LEFT JOIN courses c ON sm.course_id = c.id
                      LEFT JOIN content_developers cd ON sm.uploaded_by = cd.id
                      " . $whereClause . "
                      ORDER BY sm.download_count DESC
                      LIMIT " . (int)$limit;
            
            $stmt = $this->conn->prepare($query);
            $stmt->execute($params);
            return $stmt->fetchAll();
            
        } catch (Exception $e) {
            error_log("Error getting top materials: " . $e->getMessage());
            return [];
        }
    }
    
    public function getContentDeveloperStats($content_developer_id) {
        try {
            $stats = [
                'total_uploads' => 0,
                'total_downloads' => 0,
                'most_popular_material' => null,
                'recent_activity_count' => 0
            ];
            
            $query = "SELECT COUNT(*) as count FROM study_materials WHERE uploaded_by = :cd_id";
            $stmt = $this->conn->prepare($query);
            $stmt->execute([':cd_id' => $content_developer_id]);
            $result = $stmt->fetch();
            $stats['total_uploads'] = $result['count'] ?? 0;
            
            $query = "SELECT SUM(download_count) as total FROM study_materials WHERE uploaded_by = :cd_id";
            $stmt = $this->conn->prepare($query);
            $stmt->execute([':cd_id' => $content_developer_id]);
            $result = $stmt->fetch();
            $stats['total_downloads'] = $result['total'] ?? 0;
            
            $query = "SELECT title, download_count 
                      FROM study_materials 
                      WHERE uploaded_by = :cd_id 
                      ORDER BY download_count DESC 
                      LIMIT 1";
            $stmt = $this->conn->prepare($query);
            $stmt->execute([':cd_id' => $content_developer_id]);
            $stats['most_popular_material'] = $stmt->fetch();
            
            $query = "SELECT COUNT(*) as recent_count 
                      FROM study_materials 
                      WHERE uploaded_by = :cd_id 
                      AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)";
            $stmt = $this->conn->prepare($query);
            $stmt->execute([':cd_id' => $content_developer_id]);
            $result = $stmt->fetch();
            $stats['recent_activity_count'] = $result['recent_count'] ?? 0;
            
            return $stats;
            
        } catch (Exception $e) {
            error_log("Error getting content developer stats: " . $e->getMessage());
            return $stats;
        }
    }
    
    public function getMonthlyStats($content_developer_id = null) {
        try {
            $whereClause = $content_developer_id ? "AND uploaded_by = :content_developer_id" : "";
            $params = $content_developer_id ? [':content_developer_id' => $content_developer_id] : [];
            
            $query = "SELECT 
                        DATE_FORMAT(created_at, '%Y-%m') as month,
                        COUNT(*) as material_count
                      FROM study_materials 
                      WHERE created_at >= DATE_SUB(NOW(), INTERVAL 12 MONTH) " . $whereClause . "
                      GROUP BY DATE_FORMAT(created_at, '%Y-%m')
                      ORDER BY month ASC";
            
            $stmt = $this->conn->prepare($query);
            $stmt->execute($params);
            $materialStats = $stmt->fetchAll();
            
            $query = "SELECT 
                        DATE_FORMAT(created_at, '%Y-%m') as month,
                        COUNT(*) as exam_count
                      FROM mock_exams 
                      WHERE created_at >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
                      GROUP BY DATE_FORMAT(created_at, '%Y-%m')
                      ORDER BY month ASC";
            
            $stmt = $this->conn->prepare($query);
            $stmt->execute();
            $examStats = $stmt->fetchAll();
            
            $combinedStats = [];
            foreach ($materialStats as $stat) {
                $combinedStats[$stat['month']]['materials'] = $stat['material_count'];
            }
            foreach ($examStats as $stat) {
                $combinedStats[$stat['month']]['exams'] = $stat['exam_count'];
            }
            
            return $combinedStats;
            
        } catch (Exception $e) {
            error_log("Error getting monthly stats: " . $e->getMessage());
            return [];
        }
    }
    
    public function getMaterialsByCategory($content_developer_id = null) {
        try {
            $whereClause = $content_developer_id ? "WHERE uploaded_by = :cd_id" : "";
            $params = $content_developer_id ? [':cd_id' => $content_developer_id] : [];
            
            $query = "SELECT 
                        category,
                        COUNT(*) as count,
                        SUM(download_count) as downloads
                      FROM study_materials " . $whereClause . "
                      GROUP BY category
                      ORDER BY count DESC";
            
            $stmt = $this->conn->prepare($query);
            $stmt->execute($params);
            return $stmt->fetchAll();
            
        } catch (Exception $e) {
            error_log("Error getting materials by category: " . $e->getMessage());
            return [];
        }
    }
    
    public function getCoursePerformance($studentId) {
        try {
            $query = "SELECT 
                        c.course_name,
                        e.progress,
                        e.target_progress,
                        COUNT(DISTINCT mea.id) as exams_taken,
                        AVG(mea.score) as avg_score
                      FROM enrollments e
                      JOIN courses c ON e.course_id = c.id
                      LEFT JOIN mock_exam_attempts mea ON mea.user_id = e.user_id AND mea.exam_id IN (
                        SELECT id FROM mock_exams WHERE course_id = c.id
                      )
                      WHERE e.user_id = :student_id
                      GROUP BY c.id, c.course_name, e.progress, e.target_progress";
            
            $stmt = $this->conn->prepare($query);
            $stmt->execute([':student_id' => $studentId]);
            return $stmt->fetchAll();
            
        } catch (Exception $e) {
            error_log("Error getting course performance: " . $e->getMessage());
            return [];
        }
    }
}
?>