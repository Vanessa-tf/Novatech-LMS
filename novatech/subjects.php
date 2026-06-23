<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>NovaTech FET College - Matric Rewrite LMS</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://unpkg.com/aos@2.3.1/dist/aos.css" rel="stylesheet">
    <script src="https://unpkg.com/aos@2.3.1/dist/aos.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/feather-icons/dist/feather.min.js"></script>
    <script src="https://unpkg.com/feather-icons"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="Css/style_subject.css">
    <style>
        :root {
            --navy: #1e3a8a;
            --gold: #fbbf24;
            --beige: #f5f1e3;
        }
        
        body {
            font-family: 'Poppins', sans-serif;
        }
        
        .bg-navy {
            background-color: var(--navy);
        }
        
        .bg-gold {
            background-color: var(--gold);
        }
        
        .bg-light-beige {
            background-color: var(--beige);
        }
        
        .text-navy {
            color: var(--navy);
        }
        
        .text-gold {
            color: var(--gold);
        }
        
        .logo-text {
            font-weight: 700;
        }
        
        .logo-college {
            color: var(--gold);
        }
        
        .subject-card {
            background-color: white;
            border-radius: 12px;
            box-shadow: 0 4px 6px rgba(0, 0, 0, 0.05);
            overflow: hidden;
            display: flex;
            flex-direction: column;
            height: 100%;
        }
        
        .subject-image {
            width: 100%;
            height: 180px;
            object-fit: cover;
        }
        
        .subject-card .p-6 {
            display: flex;
            flex-direction: column;
            flex-grow: 1;
            padding: 1.5rem;
        }
        
        .subject-title-container {
            display: flex;
            align-items: center;
            margin-bottom: 1rem;
            min-height: 60px;
        }
        
        .subject-icon {
            background-color: var(--gold);
            padding: 0.75rem;
            border-radius: 50%;
            margin-right: 1rem;
            flex-shrink: 0;
        }
        
        .subject-name {
            font-size: 1.125rem;
            font-weight: bold;
            color: var(--navy);
            line-height: 1.3;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }
        
        .subject-description {
            color: #666;
            margin-bottom: 1rem;
            line-height: 1.5;
            min-height: 60px;
            display: -webkit-box;
            -webkit-line-clamp: 3;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }
        
        .subject-card .hidden-content {
            max-height: 0;
            overflow: hidden;
            transition: max-height 0.3s ease;
            flex-shrink: 0;
        }
        
        .subject-card .hidden-content.visible {
            max-height: 250px;
            overflow-y: auto;
        }
        
        .subject-card .mt-4 {
            margin-top: auto;
        }
        
        .grid.md\:grid-cols-2.lg\:grid-cols-4.gap-8 {
            align-items: stretch;
        }
        
        .subject-card .hidden-content.visible::-webkit-scrollbar {
            width: 4px;
        }
        
        .subject-card .hidden-content.visible::-webkit-scrollbar-track {
            background: #f1f1f1;
            border-radius: 2px;
        }
        
        .subject-card .hidden-content.visible::-webkit-scrollbar-thumb {
            background: #c1c1c1;
            border-radius: 2px;
        }
        
        .subject-card .hidden-content.visible::-webkit-scrollbar-thumb:hover {
            background: #a8a8a8;
        }
        
        .testimonial-card {
            background-color: #f8fafc;
            border-radius: 12px;
            box-shadow: 0 4px 6px rgba(0, 0, 0, 0.05);
            transition: transform 0.3s ease;
        }
        
        .testimonial-card:hover {
            transform: translateY(-5px);
        }
        
        /* Modal styles */
        .modal {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.7);
            z-index: 1000;
            align-items: center;
            justify-content: center;
        }
        
        .modal.active {
            display: flex;
        }
        
        .modal-content {
            background-color: white;
            padding: 2rem;
            border-radius: 12px;
            max-width: 500px;
            width: 90%;
            text-align: center;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.3);
        }
        
        .modal-icon {
            font-size: 4rem;
            color: #f59e0b;
            margin-bottom: 1rem;
        }
        
        .modal-title {
            font-size: 1.5rem;
            font-weight: bold;
            color: var(--navy);
            margin-bottom: 1rem;
        }
        
        .modal-message {
            color: #666;
            margin-bottom: 2rem;
            line-height: 1.6;
        }
        
        .modal-button {
            background-color: var(--gold);
            color: var(--navy);
            border: none;
            padding: 0.75rem 2rem;
            border-radius: 8px;
            font-weight: bold;
            cursor: pointer;
            transition: background-color 0.3s;
        }
        
        .modal-button:hover {
            background-color: #f59e0b;
        }
    </style>
</head>
<body class="bg-light-beige">
    <?php
    // Database connection to get intake schedules
    $servername = "localhost";
    $username = "root";
    $password = "";
    $dbname = "novatech_db";

    // Create connection
    $conn = new mysqli($servername, $username, $password, $dbname);

    // Check connection
    if ($conn->connect_error) {
        // If database connection fails, use default values
        $intake_schedules = [
            'May/June' => [
                'intake_year' => 2025,
                'exam_start_date' => '2025-05-08',
                'exam_end_date' => '2025-06-06',
                'registration_deadline' => '2025-02-21',
                'results_date' => '2025-08-05',
                'status' => 'current'
            ],
            'October/November' => [
                'intake_year' => 2025,
                'exam_start_date' => '2025-10-08',
                'exam_end_date' => '2025-11-07',
                'registration_deadline' => '2025-08-15',
                'results_date' => '2025-12-05',
                'status' => 'next'
            ]
        ];
        $registration_closed = false;
    } else {
        // Get intake schedules from database
        $intake_schedules = [];
        $result = $conn->query("SELECT * FROM intake_schedules ORDER BY exam_start_date");
        if ($result->num_rows > 0) {
            while($row = $result->fetch_assoc()) {
                $intake_schedules[$row['intake_name']] = $row;
            }
        } else {
            // Use default values if no data in database
            $intake_schedules = [
                'May/June' => [
                    'intake_year' => 2025,
                    'exam_start_date' => '2025-05-08',
                    'exam_end_date' => '2025-06-06',
                    'registration_deadline' => '2025-02-21',
                    'results_date' => '2025-08-05',
                    'status' => 'current'
                ],
                'October/November' => [
                    'intake_year' => 2025,
                    'exam_start_date' => '2025-10-08',
                    'exam_end_date' => '2025-11-07',
                    'registration_deadline' => '2025-08-15',
                    'results_date' => '2025-12-05',
                    'status' => 'next'
                ]
            ];
        }
        
        // Check if registration deadline has passed
        $registration_closed = false;
        $today = date('Y-m-d');
        
        // Find the next upcoming registration deadline
        $upcoming_deadline = null;
        foreach ($intake_schedules as $schedule) {
            if ($schedule['registration_deadline'] >= $today) {
                if (!$upcoming_deadline || $schedule['registration_deadline'] < $upcoming_deadline) {
                    $upcoming_deadline = $schedule['registration_deadline'];
                }
            }
        }
        
        // If no upcoming deadlines found, registration is closed
        if (!$upcoming_deadline) {
            $registration_closed = true;
        }
        
        $conn->close();
    }
    ?>

    <!-- Registration Closed Modal -->
    <div id="registrationModal" class="modal">
        <div class="modal-content">
            <div class="modal-icon">
                <i class="fas fa-calendar-times"></i>
            </div>
            <h2 class="modal-title">Registration Closed</h2>
            <p class="modal-message">
                The registration period for the current intake has ended. 
                Please check back for the next enrollment period.
            </p>
            <button class="modal-button" onclick="closeRegistrationModal()">OK</button>
        </div>
    </div>

    <!-- Header -->
    <header class="bg-white shadow-md">
        <div class="container mx-auto px-6 py-4">
            <div class="flex items-center justify-between">
                <div class="flex items-center">
                    <img src="Images/ChatGPT Image Sep 15, 2025, 08_43_22 PM.png" alt="NovaTech Logo" class="h-20 w-auto"/>
                    <span class="ml-4 text-2xl font-bold text-navy">
                        <span class="logo-text">NovaTech FET</span>
                        <span class="logo-college"> College</span>
                    </span>
                </div>
                <nav class="hidden md:flex space-x-8">
                    <a href="index.php" class="text-navy hover:text-gold font-medium">Home</a>
                    <a href="subjects.php" class="text-navy hover:text-gold font-medium">Subjects</a>
                    <a href="packages.php" class="text-navy hover:text-gold font-medium">Packages</a>
                    <a href="about.php" class="text-navy hover:text-gold font-medium">About Us</a>
                    <a href="contact.php" class="text-navy hover:text-gold font-medium">Contact Us</a>
                </nav>
                <div class="flex items-center space-x-4">
				<a href="login.php" class="px-6 py-3 bg-navy text-white font-bold rounded-lg hover:bg-opacity-90 transition">Login</a>
                    <?php if ($registration_closed): ?>
                        <button onclick="showRegistrationClosed()" class="px-6 py-3 bg-gray-400 text-white font-bold rounded-lg cursor-not-allowed" disabled>
                            Enrollment Closed
                        </button>
                    <?php else: ?>
                        <a href="enroll.php" class="px-6 py-3 bg-gold text-navy font-bold rounded-lg hover:bg-yellow-500 transition">Enroll Now</a>
                    <?php endif; ?>
                    <button class="md:hidden focus:outline-none">
                        <i data-feather="menu" class="text-navy"></i>
                    </button>
                </div>
            </div>
        </div>
    </header>

    <!-- Hero Section -->
    <div class="relative overflow-hidden bg-navy text-white">
        <div class="absolute inset-0 overflow-hidden">
            <img src="http://static.photos/education/1200x630/105" alt="Background" class="w-full h-full object-cover filter blur-sm opacity-20">
        </div>
        <div class="container mx-auto px-6 py-24 md:py-32 relative z-10">
            <div class="max-w-3xl mx-auto text-center" data-aos="fade-up">
                <h1 class="text-5xl md:text-7xl font-bold mb-6">NovaTech FET College</h1>
                <h2 class="text-2xl md:text-3xl font-semibold mb-8 text-gold">Excellence in Further Education & Training</h2>
                <p class="text-xl mb-12">Discover comprehensive courses designed to prepare you for success in Mathematics, Physical Science, English, and Computation Application Technology.</p>
                <div class="flex flex-col sm:flex-row justify-center gap-4">
                    <a href="#subjects" class="bg-gold hover:bg-yellow-600 text-navy font-bold py-3 px-8 rounded-lg transition duration-300 transform hover:scale-105">
                        Explore Subjects
                    </a>
                    <?php if ($registration_closed): ?>
                        <button onclick="showRegistrationClosed()" class="bg-gray-600 text-white font-bold py-3 px-8 rounded-lg transition duration-300 transform hover:scale-105 cursor-not-allowed" disabled>
                            Enrollment Closed
                        </button>
                    <?php else: ?>
                        <a href="enroll.php" class="bg-transparent hover:bg-white hover:text-navy border-2 border-white text-white font-bold py-3 px-8 rounded-lg transition duration-300 transform hover:scale-105">
                            Apply Today
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <div class="absolute inset-0 opacity-20">
            <div class="absolute inset-0 bg-gradient-to-b from-transparent to-navy"></div>
        </div>
    </div>

    <!-- Subjects Section -->
    <section id="subjects" class="py-20 bg-beige">
        <div class="container mx-auto px-6">
            <div class="text-center mb-16" data-aos="fade-up">
                <h2 class="text-3xl md:text-4xl font-bold text-navy mb-4">Our Subjects</h2>
                <p class="text-lg text-gray-700 max-w-2xl mx-auto">Choose from our comprehensive range of subjects designed to equip you with essential skills for your future.</p>
            </div>

            <div class="grid md:grid-cols-2 lg:grid-cols-4 gap-8 items-stretch">
                <!-- Mathematics Card -->
                <div class="subject-card" data-aos="fade-up" data-aos-delay="100">
                    <img src="Images/maths.jpg" alt="Mathematics" class="subject-image">
                    <div class="p-6">
                        <div class="subject-title-container">
                            <div class="subject-icon">
                                <i data-feather="divide-circle" class="text-navy w-6 h-6"></i>
                            </div>
                            <h3 class="subject-name">Mathematics</h3>
                        </div>
                        <p class="subject-description">Master the language of numbers and develop critical problem-solving skills essential for STEM careers and everyday life.</p>
                        <div class="hidden-content" id="math-content">
                            <div class="border-t border-gray-200 pt-4 mt-4">
                                <h4 class="font-semibold text-navy mb-2">Key Topics:</h4>
                                <ul class="list-disc list-inside text-gray-600 space-y-1">
                                    <li>Algebra and equations - Solving linear, quadratic and simultaneous equations</li>
                                    <li>Functions and graphs - Understanding various function types and their graphical representations</li>
                                    <li>Trigonometry - Mastering trigonometric functions, identities and applications</li>
                                    <li>Calculus - Introduction to differentiation and integration concepts</li>
                                    <li>Probability and statistics - Data analysis, probability distributions and statistical inference</li>
                                </ul>
                                <p class="mt-4 text-gray-700">Our mathematics program focuses on developing logical thinking and analytical skills essential for various career paths. We emphasize practical applications of mathematical concepts through real-world problem solving. Our experienced instructors provide personalized attention to ensure each student builds confidence in their mathematical abilities.</p>
                            </div>
                        </div>
                        <button onclick="toggleContent('math-content', this)" class="mt-4 bg-navy text-white py-2 px-4 rounded-lg hover:bg-opacity-90 transition w-full flex items-center justify-center">
                            <span class="mr-2">Learn More</span>
                            <i data-feather="chevron-down" class="w-4 h-4"></i>
                        </button>
                    </div>
                </div>

                <!-- Physical Science Card -->
                <div class="subject-card" data-aos="fade-up" data-aos-delay="200">
                    <img src="Images/Physical_Science.jpeg" alt="Physical Science" class="subject-image">
                    <div class="p-6">
                        <div class="subject-title-container">
                            <div class="subject-icon">
                                <i data-feather="atom" class="text-navy w-6 h-6"></i>
                            </div>
                            <h3 class="subject-name">Physical Science</h3>
                        </div>
                        <p class="subject-description">Explore the fundamental principles of physics and chemistry that govern our universe through hands-on experiments.</p>
                        <div class="hidden-content" id="science-content">
                            <div class="border-t border-gray-200 pt-4 mt-4">
                                <h4 class="font-semibold text-navy mb-2">Key Topics:</h4>
                                <ul class="list-disc list-inside text-gray-600 space-y-1">
                                    <li>Mechanics and motion - Newton's laws, kinematics, and energy transformations</li>
                                    <li>Electricity and magnetism - Circuits, electromagnetism and applications</li>
                                    <li>Chemical reactions - Stoichiometry, reaction rates and equilibrium</li>
                                    <li>Atomic structure - Quantum theory, periodic trends and chemical bonding</li>
                                    <li>Energy and thermodynamics - Laws of thermodynamics, heat transfer</li>
                                </ul>
                                <p class="mt-4 text-gray-700">Our physical science program combines theoretical knowledge with practical experiments to foster scientific thinking. Students gain access to our well-equipped laboratory facilities where they can test theories and observe phenomena firsthand. The curriculum is designed to prepare students for university-level science courses while making complex concepts accessible through interactive learning methods.</p>
                            </div>
                        </div>
                        <button onclick="toggleContent('science-content', this)" class="mt-4 bg-navy text-white py-2 px-4 rounded-lg hover:bg-opacity-90 transition w-full flex items-center justify-center">
                            <span class="mr-2">Learn More</span>
                            <i data-feather="chevron-down" class="w-4 h-4"></i>
                        </button>
                    </div>
                </div>

                <!-- CAT Card -->
                <div class="subject-card" data-aos="fade-up" data-aos-delay="300">
                    <img src="Images/CAT.jpg" alt="Computation Application Technology" class="subject-image">
                    <div class="p-6">
                        <div class="subject-title-container">
                            <div class="subject-icon">
                                <i data-feather="code" class="text-navy w-6 h-6"></i>
                            </div>
                            <h3 class="subject-name">CAT</h3>
                        </div>
                        <p class="subject-description">Develop essential digital literacy and computer application skills for the modern workplace and academic success.</p>
                        <div class="hidden-content" id="cat-content">
                            <div class="border-t border-gray-200 pt-4 mt-4">
                                <h4 class="font-semibold text-navy mb-2">Key Topics:</h4>
                                <ul class="list-disc list-inside text-gray-600 space-y-1">
                                    <li>Word processing and spreadsheets - Advanced document formatting and data analysis</li>
                                    <li>Database management - Designing, querying and maintaining databases</li>
                                    <li>Internet and networking - Web technologies and network fundamentals</li>
                                    <li>Basic programming concepts - Introduction to algorithms and coding principles</li>
                                    <li>Digital citizenship and ethics - Responsible technology use and cybersecurity</li>
                                </ul>
                                <p class="mt-4 text-gray-700">Our CAT program equips students with practical technology skills essential for academic and professional success. We focus on developing competencies that are directly applicable in modern workplaces, from creating professional documents to analyzing data. Students work with industry-standard software and gain exposure to emerging technologies, preparing them for both further studies and immediate employment opportunities in our digital world.</p>
                            </div>
                        </div>
                        <button onclick="toggleContent('cat-content', this)" class="mt-4 bg-navy text-white py-2 px-4 rounded-lg hover:bg-opacity-90 transition w-full flex items-center justify-center">
                            <span class="mr-2">Learn More</span>
                            <i data-feather="chevron-down" class="w-4 h-4"></i>
                        </button>
                    </div>
                </div>

                <!-- English Card -->
                <div class="subject-card" data-aos="fade-up" data-aos-delay="400">
                    <img src="http://static.photos/education/640x360/104" alt="English" class="subject-image">
                    <div class="p-6">
                        <div class="subject-title-container">
                            <div class="subject-icon">
                                <i data-feather="book-open" class="text-navy w-6 h-6"></i>
                            </div>
                            <h3 class="subject-name">English</h3>
                        </div>
                        <p class="subject-description">Enhance your communication skills and develop critical thinking through language mastery and literary analysis.</p>
                        <div class="hidden-content" id="english-content">
                            <div class="border-t border-gray-200 pt-4 mt-4">
                                <h4 class="font-semibold text-navy mb-2">Key Topics:</h4>
                                <ul class="list-disc list-inside text-gray-600 space-y-1">
                                    <li>Reading comprehension - Analyzing complex texts and extracting key information</li>
                                    <li>Writing techniques - Crafting essays, reports and creative pieces</li>
                                    <li>Grammar and vocabulary - Mastering language structures and expanding lexicon</li>
                                    <li>Oral communication - Developing confident public speaking and presentation skills</li>
                                    <li>Literary analysis - Interpreting various genres and understanding literary devices</li>
                                </ul>
                                <p class="mt-4 text-gray-700">Our English program focuses on developing both practical communication skills and appreciation for literature. Students engage with a diverse range of texts from different cultures and historical periods, fostering critical thinking and cultural awareness. We emphasize the development of articulate written and spoken expression, preparing students for academic writing at tertiary level and effective communication in professional contexts. Small class sizes ensure personalized feedback to help each student refine their language skills.</p>
                            </div>
                        </div>
                        <button onclick="toggleContent('english-content', this)" class="mt-4 bg-navy text-white py-2 px-4 rounded-lg hover:bg-opacity-90 transition w-full flex items-center justify-center">
                            <span class="mr-2">Learn More</span>
                            <i data-feather="chevron-down" class="w-4 h-4"></i>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Testimonials Section -->
    <section class="py-20 bg-white">
        <div class="container mx-auto px-6">
            <div class="text-center mb-16" data-aos="fade-up">
                <h2 class="text-3xl md:text-4xl font-bold text-navy mb-4">Success Stories</h2>
                <p class="text-lg text-gray-700 max-w-2xl mx-auto">Hear from our students about their transformative experiences at NovaTech FET College</p>
            </div>
            
            <div class="grid md:grid-cols-3 gap-8">
                <div class="testimonial-card p-8" data-aos="fade-up" data-aos-delay="100">
                    <div class="flex items-center mb-6">
                        <img src="http://static.photos/people/200x200/1" alt="Student" class="w-16 h-16 rounded-full object-cover">
                        <div class="ml-4">
                            <h4 class="font-bold text-navy">Thando M.</h4>
                            <p class="text-gray-600">Mathematics Student</p>
                        </div>
                    </div>
                    <p class="text-gray-700 italic">"The mathematics program at NovaTech completely changed my perspective. I went from failing to achieving 85% in my final exams. The teachers explain concepts in ways that make sense!"</p>
                    <div class="mt-4 text-gold">
                        <i data-feather="star" class="w-5 h-5 inline"></i>
                        <i data-feather="star" class="w-5 h-5 inline"></i>
                        <i data-feather="star" class="w-5 h-5 inline"></i>
                        <i data-feather="star" class="w-5 h-5 inline"></i>
                        <i data-feather="star" class="w-5 h-5 inline"></i>
                    </div>
                </div>
                
                <div class="testimonial-card p-8" data-aos="fade-up" data-aos-delay="200">
                    <div class="flex items-center mb-6">
                        <img src="http://static.photos/people/200x200/2" alt="Student" class="w-16 h-16 rounded-full object-cover">
                        <div class="ml-4">
                            <h4 class="font-bold text-navy">Lerato K.</h4>
                            <p class="text-gray-600">Physical Science Student</p>
                        </div>
                    </div>
                    <p class="text-gray-700 italic">"The hands-on experiments in physical science made all the difference for me. I could actually see the theories in action, which helped me understand and remember them much better."</p>
                    <div class="mt-4 text-gold">
                        <i data-feather="star" class="w-5 h-5 inline"></i>
                        <i data-feather="star" class="w-5 h-5 inline"></i>
                        <i data-feather="star" class="w-5 h-5 inline"></i>
                        <i data-feather="star" class="w-5 h-5 inline"></i>
                        <i data-feather="star" class="w-5 h-5 inline"></i>
                    </div>
                </div>
                
                <div class="testimonial-card p-8" data-aos="fade-up" data-aos-delay="300">
                    <div class="flex items-center mb-6">
                        <img src="http://static.photos/people/200x200/3" alt="Student" class="w-16 h-16 rounded-full object-cover">
                        <div class="ml-4">
                            <h4 class="font-bold text-navy">Sipho D.</h4>
                            <p class="text-gray-600">CAT Student</p>
                        </div>
                    </div>
                    <p class="text-gray-700 italic">"The CAT skills I learned at NovaTech helped me land my first job while still studying. The practical approach to technology gave me real-world skills employers value."</p>
                    <div class="mt-4 text-gold">
                        <i data-feather="star" class="w-5 h-5 inline"></i>
                        <i data-feather="star" class="w-5 h-5 inline"></i>
                        <i data-feather="star" class="w-5 h-5 inline"></i>
                        <i data-feather="star" class="w-5 h-5 inline"></i>
                        <i data-feather="star" class="w-5 h-5 inline"></i>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- CTA Section -->
    <section id="apply" class="py-20 bg-navy text-white">
        <div class="container mx-auto px-6">
            <div class="max-w-4xl mx-auto text-center" data-aos="fade-up">
                <h2 class="text-3xl md:text-4xl font-bold mb-6">Ready to Start Your Journey?</h2>
                <p class="text-xl mb-8">Join NovaTech FET College and unlock your potential with our exceptional education programs.</p>

                <div class="mt-8 flex flex-col sm:flex-row justify-center gap-4">
                    <?php if ($registration_closed): ?>
                        <button onclick="showRegistrationClosed()" class="bg-gray-600 text-white font-bold py-3 px-8 rounded-lg transition duration-300 transform hover:scale-105 cursor-not-allowed" disabled>
                            Enrollment Closed
                        </button>
                    <?php else: ?>
                        <a href="enroll.php" class="bg-gold hover:bg-yellow-600 text-navy font-bold py-3 px-8 rounded-lg transition duration-300 transform hover:scale-105">
                            Apply Now
                        </a>
                    <?php endif; ?>
                    <a href="contact.php" class="bg-transparent hover:bg-white hover:text-navy border-2 border-white text-white font-bold py-3 px-8 rounded-lg transition duration-300 transform hover:scale-105">
                        Contact Us
                    </a>
                </div>
                
                <div class="mt-12 flex justify-center">
                    <div class="relative">
                        <div class="absolute -inset-1 bg-gold rounded-lg blur opacity-75 animate-pulse"></div>
                        <div class="relative bg-white text-navy px-6 py-3 rounded-lg font-bold">
                            <?php if ($registration_closed): ?>
                                Next Enrollment Period Opening Soon!
                            <?php else: ?>
                                Limited Spaces Available - Apply Today!
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Stats Section -->
    <section class="py-16 bg-gold text-navy">
        <div class="container mx-auto px-6">
            <div class="grid md:grid-cols-4 gap-8 text-center">
                <div data-aos="fade-up" data-aos-delay="100">
                    <div class="text-4xl font-bold mb-2"></div>
                    <div class="text-lg font-medium">Core Subjects</div>
                </div>
                <div data-aos="fade-up" data-aos-delay="200">
                    <div class="text-4xl font-bold mb-2"></div>
                    <div class="text-lg font-medium">Students Enrolled</div>
                </div>
                <div data-aos="fade-up" data-aos-delay="300">
                    <div class="text-4xl font-bold mb-2"></div>
                    <div class="text-lg font-medium">Qualified Educators</div>
                </div>
                <div data-aos="fade-up" data-aos-delay="400">
                    <div class="text-4xl font-bold mb-2"></div>
                    <div class="text-lg font-medium">Years Experience</div>
                </div>
            </div>
        </div>
    </section>

    <!-- Footer -->
    <footer class="bg-navy text-white py-12">
        <div class="container mx-auto px-6">
            <div class="grid grid-cols-1 md:grid-cols-4 gap-8">
                <div class="space-y-4">
                    <div class="flex items-center">
                        <img src="Images/ChatGPT Image Sep 15, 2025, 08_43_22 PM.png" alt="NovaTech Logo" class="h-16 w-auto"/>
                        <span class="ml-4 text-2xl font-bold">
                            <span>NovaTech FET</span>
                            <span class="text-gold"> College</span>
                        </span>
                    </div>
                    <p>Empowering matric rewrite students with quality education.</p>
                    <p>NovaTech - Rewriting Futures, Transforming Lives</p>
                </div>
                <div class="space-y-4">
                    <h3 class="text-lg font-bold text-gold">Quick Links</h3>
                    <ul class="space-y-2">
                        <li><a href="index.php" class="hover:text-gold transition">Home</a></li>
                        <li><a href="subjects.php" class="hover:text-gold transition">Subjects</a></li>
                        <li><a href="packages.php" class="hover:text-gold transition">Packages</a></li>
                        <li><a href="about.php" class="hover:text-gold transition">About Us</a></li>
                        <li><a href="contact.php" class="hover:text-gold transition">Contact Us</a></li>
						 <li><a href="login.php" class="hover:text-gold transition">Login</a></li>
                    </ul>
                </div>
                <div class="space-y-4">
                    <h3 class="text-lg font-bold text-gold">Subjects</h3>
                    <ul class="space-y-2">
                        <li><a href="subjects.php" class="hover:text-gold transition">Mathematics</a></li>
                        <li><a href="subjects.php" class="hover:text-gold transition">Physical Science</a></li>
                        <li><a href="subjects.php" class="hover:text-gold transition">English</a></li>
                        <li><a href="subjects.php" class="hover:text-gold transition">CAT</a></li>
                        
                    </ul>
                </div>
                <div class="space-y-4">
                    <h3 class="text-lg font-bold text-gold">Contact Us</h3>
                    <div class="flex items-start space-x-3">
                        <i data-feather="map-pin" class="mt-1"></i>
                        <p>123 Education Street, Midrand, 1685</p>
                    </div>
                    <div class="flex items-start space-x-3">
                        <i data-feather="phone" class="mt-1"></i>
                        <p>+27 66 193 1982</p>
                    </div>
                    <div class="flex items-start space-x-3">
                        <i data-feather="mail" class="mt-1"></i>
                        <a href="mailto:info@novatechfet.co.za" class="hover:text-gold transition">info@novatechfet.co.za</a>
                    </div>
                </div>
            </div>
            <div class="border-t border-gray-700 mt-12 pt-8 text-center">
                <p>&copy; 2025 NovaTech FET College. All Rights Reserved.</p>
				<p> | Designed by STEMinists |</p>
            </div>
        </div>
    </footer>

    <script>
        // Initialize animations
        AOS.init({
            duration: 800,
            easing: 'ease-in-out',
            once: true
        });

        // Toggle subject card content
        function toggleContent(id, button) {
            const content = document.getElementById(id);
            const span = button.querySelector('span');
            const icon = button.querySelector('i');
            
            content.classList.toggle('visible');
            
            if (content.classList.contains('visible')) {
                span.textContent = 'Show Less';
                icon.setAttribute('data-feather', 'chevron-up');
            } else {
                span.textContent = 'Learn More';
                icon.setAttribute('data-feather', 'chevron-down');
            }
            feather.replace();
        }

        // Mobile menu toggle
        document.querySelector('header button').addEventListener('click', function() {
            const nav = document.querySelector('header nav');
            nav.classList.toggle('hidden');
            nav.classList.toggle('flex');
            nav.classList.toggle('flex-col');
            nav.classList.toggle('absolute');
            nav.classList.toggle('top-16');
            nav.classList.toggle('left-0');
            nav.classList.toggle('right-0');
            nav.classList.toggle('bg-white');
            nav.classList.toggle('shadow-lg');
            nav.classList.toggle('p-4');
            nav.classList.toggle('space-y-4');
            nav.classList.toggle('space-x-8');
        });

        // Registration modal functions
        function showRegistrationClosed() {
            document.getElementById('registrationModal').classList.add('active');
        }

        function closeRegistrationModal() {
            document.getElementById('registrationModal').classList.remove('active');
        }

        // Replace icons
        feather.replace();

        // Prevent default behavior for disabled buttons
        document.addEventListener('DOMContentLoaded', function() {
            document.querySelectorAll('button[disabled]').forEach(button => {
                button.addEventListener('click', function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    showRegistrationClosed();
                });
            });
        });
    </script>
</body>
</html>