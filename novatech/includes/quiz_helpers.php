<?php
// includes/quiz_helpers.php - Helper functions for quiz availability

/**
 * Check if a quiz is currently available based on its settings
 * 
 * @param array $quiz_settings The decoded quiz_settings JSON
 * @return array ['available' => bool, 'status' => string, 'message' => string, 'opens_at' => DateTime|null, 'closes_at' => DateTime|null]
 */
function checkQuizAvailability($quiz_settings) {
    $current_time = new DateTime();
    $result = [
        'available' => true,
        'status' => 'available',
        'message' => 'Quiz is available',
        'opens_at' => null,
        'closes_at' => null,
        'time_info' => ''
    ];
    
    // Parse settings
    if (empty($quiz_settings)) {
        return $result; // No restrictions, always available
    }
    
    // If quiz_settings is a JSON string, decode it
    if (is_string($quiz_settings)) {
        $quiz_settings = json_decode($quiz_settings, true);
    }
    
    if (!is_array($quiz_settings)) {
        return $result; // Invalid settings, assume available
    }
    
    // Check open date
    if (!empty($quiz_settings['open_date'])) {
        try {
            $open_date = new DateTime($quiz_settings['open_date']);
            $result['opens_at'] = $open_date;
            
            if ($current_time < $open_date) {
                $result['available'] = false;
                $result['status'] = 'not_yet_open';
                $result['message'] = 'Quiz opens on ' . $open_date->format('F j, Y \a\t g:i A');
                return $result;
            }
        } catch (Exception $e) {
            error_log("Invalid open_date in quiz settings: " . $e->getMessage());
        }
    }
    
    // Check close date
    if (!empty($quiz_settings['close_date'])) {
        try {
            $close_date = new DateTime($quiz_settings['close_date']);
            $result['closes_at'] = $close_date;
            
            if ($current_time > $close_date) {
                $result['available'] = false;
                $result['status'] = 'closed';
                $result['message'] = 'Quiz closed on ' . $close_date->format('F j, Y \a\t g:i A');
                return $result;
            }
            
            // Quiz is open but will close soon
            $time_until_close = $close_date->diff($current_time);
            if ($time_until_close->days == 0 && $time_until_close->h < 24) {
                $result['time_info'] = 'Closes in ' . $time_until_close->h . ' hours';
            } elseif ($time_until_close->days == 1) {
                $result['time_info'] = 'Closes tomorrow';
            } elseif ($time_until_close->days <= 3) {
                $result['time_info'] = 'Closes in ' . $time_until_close->days . ' days';
            }
            
        } catch (Exception $e) {
            error_log("Invalid close_date in quiz settings: " . $e->getMessage());
        }
    }
    
    // Add time limit info if available
    if (!empty($quiz_settings['is_timed']) && !empty($quiz_settings['time_limit'])) {
        $result['message'] .= ' (Time limit: ' . $quiz_settings['time_limit'] . ' minutes)';
    }
    
    return $result;
}

/**
 * Get quiz status badge HTML
 * 
 * @param array $availability_status Result from checkQuizAvailability()
 * @return string HTML for status badge
 */
function getQuizStatusBadge($availability_status) {
    if (!$availability_status['available']) {
        if ($availability_status['status'] === 'not_yet_open') {
            return '<span class="px-3 py-1 bg-blue-100 text-blue-800 rounded-full text-xs font-medium">
                <i class="fas fa-clock mr-1"></i>Opens Soon
            </span>';
        } elseif ($availability_status['status'] === 'closed') {
            return '<span class="px-3 py-1 bg-red-100 text-red-800 rounded-full text-xs font-medium">
                <i class="fas fa-lock mr-1"></i>Closed
            </span>';
        }
    }
    
    if (!empty($availability_status['time_info'])) {
        return '<span class="px-3 py-1 bg-orange-100 text-orange-800 rounded-full text-xs font-medium">
            <i class="fas fa-hourglass-half mr-1"></i>' . htmlspecialchars($availability_status['time_info']) . '
        </span>';
    }
    
    return '<span class="px-3 py-1 bg-green-100 text-green-800 rounded-full text-xs font-medium">
        <i class="fas fa-check-circle mr-1"></i>Available
    </span>';
}

/**
 * Get quiz action button HTML
 * 
 * @param int $content_id Quiz content ID
 * @param array $availability_status Result from checkQuizAvailability()
 * @return string HTML for action button
 */
function getQuizActionButton($content_id, $availability_status) {
    if (!$availability_status['available']) {
        if ($availability_status['status'] === 'not_yet_open') {
            return '<button disabled class="w-full bg-gray-300 text-gray-600 px-4 py-2 rounded-lg cursor-not-allowed">
                <i class="fas fa-clock mr-2"></i>Not Yet Available
            </button>
            <p class="text-xs text-gray-600 mt-2 text-center">' . htmlspecialchars($availability_status['message']) . '</p>';
        } elseif ($availability_status['status'] === 'closed') {
            return '<button disabled class="w-full bg-gray-300 text-gray-600 px-4 py-2 rounded-lg cursor-not-allowed">
                <i class="fas fa-lock mr-2"></i>Quiz Closed
            </button>
            <p class="text-xs text-gray-600 mt-2 text-center">' . htmlspecialchars($availability_status['message']) . '</p>';
        }
    }
    
    $time_info = !empty($availability_status['time_info']) 
        ? '<p class="text-xs text-orange-600 mt-2 text-center"><i class="fas fa-exclamation-triangle mr-1"></i>' . htmlspecialchars($availability_status['time_info']) . '</p>'
        : '';
    
    return '<a href="take_quiz.php?id=' . $content_id . '" class="w-full bg-purple text-white px-4 py-2 rounded-lg hover:bg-indigo-700 transition block text-center">
        <i class="fas fa-play mr-2"></i>Start Quiz
    </a>' . $time_info;
}

/**
 * Format quiz availability info for display
 * 
 * @param array $quiz_settings The decoded quiz_settings JSON
 * @return string HTML for availability info
 */
function getQuizAvailabilityInfo($quiz_settings) {
    if (empty($quiz_settings)) {
        return '';
    }
    
    if (is_string($quiz_settings)) {
        $quiz_settings = json_decode($quiz_settings, true);
    }
    
    if (!is_array($quiz_settings)) {
        return '';
    }
    
    $info_parts = [];
    
    if (!empty($quiz_settings['open_date'])) {
        try {
            $open_date = new DateTime($quiz_settings['open_date']);
            $info_parts[] = '<i class="fas fa-calendar-plus text-green-600 mr-1"></i>Opens: ' . $open_date->format('M j, g:i A');
        } catch (Exception $e) {
            // Ignore invalid dates
        }
    }
    
    if (!empty($quiz_settings['close_date'])) {
        try {
            $close_date = new DateTime($quiz_settings['close_date']);
            $info_parts[] = '<i class="fas fa-calendar-times text-red-600 mr-1"></i>Closes: ' . $close_date->format('M j, g:i A');
        } catch (Exception $e) {
            // Ignore invalid dates
        }
    }
    
    if (!empty($quiz_settings['is_timed']) && !empty($quiz_settings['time_limit'])) {
        $info_parts[] = '<i class="fas fa-stopwatch text-purple-600 mr-1"></i>Time Limit: ' . $quiz_settings['time_limit'] . ' min';
    }
    
    if (empty($info_parts)) {
        return '';
    }
    
    return '<div class="flex flex-wrap gap-3 text-xs text-gray-600 mt-2">' . 
           implode('', array_map(function($part) {
               return '<span>' . $part . '</span>';
           }, $info_parts)) . 
           '</div>';
}
?>