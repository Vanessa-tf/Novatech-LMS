<?php
function get_learning_recommendations($user_id, $pdo) {
    try {
        $stmt = $pdo->prepare("SELECT learning_style FROM student_learning_styles WHERE user_id = :user_id");
        $stmt->execute(['user_id' => $user_id]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$result) return null;
        
        $recommendations = [
            'visual' => [
                'content_type' => ['videos', 'infographics', 'diagrams'],
                'study_method' => 'Watch visual explanations and use color-coded notes',
                'resource_preference' => 'video_lessons, interactive_diagrams'
            ],
            'auditory' => [
                'content_type' => ['audio_lessons', 'discussions', 'recordings'],
                'study_method' => 'Listen to explanations and participate in group discussions',
                'resource_preference' => 'audio_files, live_discussions'
            ],
            'reading_writing' => [
                'content_type' => ['textbooks', 'articles', 'written_exercises'],
                'study_method' => 'Read thoroughly and take detailed notes',
                'resource_preference' => 'pdfs, written_materials'
            ],
            'kinesthetic' => [
                'content_type' => ['interactive_exercises', 'simulations', 'hands-on'],
                'study_method' => 'Use interactive tools and take frequent active breaks',
                'resource_preference' => 'interactive_simulations, practical_exercises'
            ]
        ];
        
        return $recommendations[$result['learning_style']] ?? null;
    } catch (PDOException $e) {
        error_log("Error fetching learning recommendations: " . $e->getMessage());
        return null;
    }
}
?>