<?php
// Teacher and Student Timetables Generation System
// This file handles the automatic generation of lecture-only timetables

class TimetableGenerator {
    private $pdo;
    private $debug = true;
    
    public function __construct($pdo) {
        $this->pdo = $pdo;
    }
    
    private function log($message) {
        if ($this->debug) {
            error_log("TimetableGenerator: " . $message);
        }
    }
    
    // Generate timetables for all students and teachers (lectures only)
    public function generateAllTimetables() {
        try {
            $this->log("Starting lecture-only timetable generation for all users");
            
            // Get all active student-teacher assignments
            $assignments = $this->getStudentTeacherAssignments();
            $this->log("Found " . count($assignments) . " student-teacher assignments");
            
            if (empty($assignments)) {
                $this->log("No assignments found. No timetables to generate.");
                return false;
            }
            
            // Group assignments by course
            $courseAssignments = $this->groupAssignmentsByCourse($assignments);
            $this->log("Grouped assignments into " . count($courseAssignments) . " courses");
            
            // Generate lecture schedules for each course
            $generatedSchedules = 0;
            foreach ($courseAssignments as $courseId => $assignmentGroup) {
                if ($this->generateCourseLectures($courseId, $assignmentGroup)) {
                    $generatedSchedules++;
                }
            }
            
            $this->log("Successfully generated lecture timetables for $generatedSchedules courses");
            return $generatedSchedules > 0;
            
        } catch (Exception $e) {
            $this->log("Error generating timetables: " . $e->getMessage());
            return false;
        }
    }
    
    // Get all active student-teacher assignments
    private function getStudentTeacherAssignments() {
        $sql = "
            SELECT sta.id, sta.student_id, sta.teacher_id, sta.course_id, 
                   c.course_name, u.first_name as teacher_first_name, 
                   u.last_name as teacher_last_name, s.first_name as student_first_name,
                   s.surname as student_last_name
            FROM student_teacher_assignments sta
            JOIN courses c ON sta.course_id = c.id
            JOIN users u ON sta.teacher_id = u.id
            JOIN students s ON sta.student_id = s.id
            WHERE u.status = 'active' AND s.subscription_status = 'active'
            ORDER BY sta.course_id, sta.teacher_id
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    // Group assignments by course
    private function groupAssignmentsByCourse($assignments) {
        $grouped = [];
        foreach ($assignments as $assignment) {
            $courseId = $assignment['course_id'];
            if (!isset($grouped[$courseId])) {
                $grouped[$courseId] = [
                    'course_id' => $courseId,
                    'course_name' => $assignment['course_name'],
                    'assignments' => [],
                    'teachers' => [],
                    'students' => []
                ];
            }
            
            $grouped[$courseId]['assignments'][] = $assignment;
            
            // Track unique teachers
            $teacherKey = $assignment['teacher_id'];
            if (!isset($grouped[$courseId]['teachers'][$teacherKey])) {
                $grouped[$courseId]['teachers'][$teacherKey] = [
                    'teacher_id' => $assignment['teacher_id'],
                    'first_name' => $assignment['teacher_first_name'],
                    'last_name' => $assignment['teacher_last_name']
                ];
            }
            
            // Track unique students
            $studentKey = $assignment['student_id'];
            if (!isset($grouped[$courseId]['students'][$studentKey])) {
                $grouped[$courseId]['students'][$studentKey] = [
                    'student_id' => $assignment['student_id'],
                    'first_name' => $assignment['student_first_name'],
                    'last_name' => $assignment['student_last_name']
                ];
            }
        }
        
        return $grouped;
    }
    
    // Generate lectures for a specific course
    private function generateCourseLectures($courseId, $assignmentGroup) {
        try {
            $this->log("Generating lectures for course ID: $courseId - " . $assignmentGroup['course_name']);
            
            // Check if lecture schedule already exists for this course
            if ($this->courseLecturesExist($courseId)) {
                $this->log("Lectures already exist for course $courseId, skipping generation");
                return true;
            }
            
            // Get available time slots for lectures
            $availableSlots = $this->getAvailableLectureSlots($courseId, $assignmentGroup);
            
            if (empty($availableSlots)) {
                $this->log("No available time slots found for course $courseId lectures");
                return false;
            }
            
            // Generate 3 lectures per week for the course
            $lecturesToCreate = min(3, count($availableSlots));
            $createdLectures = 0;
            
            foreach (array_slice($availableSlots, 0, $lecturesToCreate) as $slot) {
                if ($this->createLectureEntry($courseId, $assignmentGroup, $slot)) {
                    $createdLectures++;
                }
            }
            
            $this->log("Created $createdLectures lectures for course $courseId");
            return $createdLectures > 0;
            
        } catch (Exception $e) {
            $this->log("Error generating lectures for course $courseId: " . $e->getMessage());
            return false;
        }
    }
    
    // Check if lectures already exist for a course
    private function courseLecturesExist($courseId) {
        $sql = "SELECT COUNT(*) FROM schedules WHERE course_id = :course_id AND event_type = 'lecture'";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['course_id' => $courseId]);
        return $stmt->fetchColumn() > 0;
    }
    
    // Get available time slots for lectures
    private function getAvailableLectureSlots($courseId, $assignmentGroup) {
        $allSlots = $this->generateLectureTimeSlots();
        $availableSlots = [];
        
        foreach ($allSlots as $slot) {
            if ($this->isLectureSlotAvailable($slot, $assignmentGroup)) {
                $availableSlots[] = $slot;
            }
        }
        
        return $availableSlots;
    }
    
    // Generate lecture time slots (1.5 hours each)
    private function generateLectureTimeSlots() {
        $days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];
        $timeRanges = [
            ['08:00', '09:30'],
            ['09:00', '10:30'],
            ['10:00', '11:30'],
            ['11:00', '12:30'],
            ['13:00', '14:30'],
            ['14:00', '15:30']
        ];
        
        $slots = [];
        foreach ($days as $day) {
            foreach ($timeRanges as $timeRange) {
                $slots[] = [
                    'day_of_week' => $day,
                    'start_time' => $timeRange[0],
                    'end_time' => $timeRange[1],
                    'event_type' => 'lecture'
                ];
            }
        }
        
        // Shuffle to randomize slot selection
        shuffle($slots);
        return $slots;
    }
    
    // Check if a lecture time slot is available for all teachers and students
    private function isLectureSlotAvailable($slot, $assignmentGroup) {
        // Check teacher availability
        foreach ($assignmentGroup['teachers'] as $teacher) {
            if (!$this->isTeacherAvailableForLecture($teacher['teacher_id'], $slot)) {
                $this->log("Teacher " . $teacher['teacher_id'] . " not available for lecture: " . $slot['day_of_week'] . " " . $slot['start_time']);
                return false;
            }
        }
        
        // Check student availability
        foreach ($assignmentGroup['students'] as $student) {
            if (!$this->isStudentAvailableForLecture($student['student_id'], $slot)) {
                $this->log("Student " . $student['student_id'] . " not available for lecture: " . $slot['day_of_week'] . " " . $slot['start_time']);
                return false;
            }
        }
        
        return true;
    }
    
    // Check if teacher is available for lecture at given time slot
    private function isTeacherAvailableForLecture($teacherId, $slot) {
        $sql = "
            SELECT COUNT(*) 
            FROM schedules s
            JOIN student_teacher_assignments sta ON s.course_id = sta.course_id
            WHERE sta.teacher_id = :teacher_id 
            AND s.day_of_week = :day_of_week 
            AND (
                (s.start_time <= :start_time AND s.end_time > :start_time) OR
                (s.start_time < :end_time AND s.end_time >= :end_time) OR
                (s.start_time >= :start_time AND s.end_time <= :end_time)
            )
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            'teacher_id' => $teacherId,
            'day_of_week' => $slot['day_of_week'],
            'start_time' => $slot['start_time'],
            'end_time' => $slot['end_time']
        ]);
        
        return $stmt->fetchColumn() == 0;
    }
    
    // Check if student is available for lecture at given time slot
    private function isStudentAvailableForLecture($studentId, $slot) {
        $sql = "
            SELECT COUNT(*) 
            FROM schedules s
            JOIN enrollments e ON s.course_id = e.course_id
            WHERE e.user_id = :student_id 
            AND s.day_of_week = :day_of_week 
            AND (
                (s.start_time <= :start_time AND s.end_time > :start_time) OR
                (s.start_time < :end_time AND s.end_time >= :end_time) OR
                (s.start_time >= :start_time AND s.end_time <= :end_time)
            )
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            'student_id' => $studentId,
            'day_of_week' => $slot['day_of_week'],
            'start_time' => $slot['start_time'],
            'end_time' => $slot['end_time']
        ]);
        
        return $stmt->fetchColumn() == 0;
    }
    
    // Create a lecture entry in the database
    private function createLectureEntry($courseId, $assignmentGroup, $slot) {
        try {
            $teamsLink = $this->generateTeamsLink($assignmentGroup['course_name']);
            
            $sql = "
                INSERT INTO schedules (course_id, course_name, day_of_week, start_time, end_time, event_type, teams_link, created_at)
                VALUES (:course_id, :course_name, :day_of_week, :start_time, :end_time, :event_type, :teams_link, NOW())
            ";
            
            $stmt = $this->pdo->prepare($sql);
            $result = $stmt->execute([
                'course_id' => $courseId,
                'course_name' => $assignmentGroup['course_name'],
                'day_of_week' => $slot['day_of_week'],
                'start_time' => $slot['start_time'],
                'end_time' => $slot['end_time'],
                'event_type' => 'lecture',
                'teams_link' => $teamsLink
            ]);
            
            if ($result) {
                $this->log("Created lecture for course $courseId: " . $slot['day_of_week'] . " " . $slot['start_time'] . "-" . $slot['end_time']);
                return true;
            } else {
                $this->log("Failed to create lecture for course $courseId");
                return false;
            }
            
        } catch (Exception $e) {
            $this->log("Error creating lecture entry: " . $e->getMessage());
            return false;
        }
    }
    
    // Generate a Teams meeting link for lectures
    private function generateTeamsLink($courseName) {
        $baseUrl = "https://teams.microsoft.com/l/meetup-join/";
        $courseCode = strtoupper(substr(preg_replace('/[^a-zA-Z0-9]/', '', $courseName), 0, 6));
        $randomId = bin2hex(random_bytes(8));
        return $baseUrl . "19%3ameeting_" . $courseCode . "_" . $randomId . "%40thread.v2/0?context={\"Tid\":\"12345678-1234-1234-1234-123456789012\",\"Oid\":\"12345678-1234-1234-1234-123456789012\"}";
    }
}

// Function to manually trigger lecture timetable generation
function generateLectureTimetables() {
    global $pdo;
    
    try {
        $generator = new TimetableGenerator($pdo);
        $success = $generator->generateAllTimetables();
        
        if ($success) {
            return ["success" => true, "message" => "Lecture timetables generated successfully"];
        } else {
            return ["success" => false, "message" => "Failed to generate lecture timetables"];
        }
    } catch (Exception $e) {
        return ["success" => false, "message" => "Error: " . $e->getMessage()];
    }
}

// Update the database to set all existing schedules as lectures
function updateExistingSchedulesToLectures() {
    global $pdo;
    
    try {
        $sql = "UPDATE schedules SET event_type = 'lecture' WHERE event_type != 'lecture'";
        $stmt = $pdo->prepare($sql);
        $result = $stmt->execute();
        
        return $result;
    } catch (Exception $e) {
        error_log("Error updating schedules to lectures: " . $e->getMessage());
        return false;
    }
}
?>