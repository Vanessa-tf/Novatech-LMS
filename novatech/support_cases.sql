-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Oct 30, 2025 at 11:16 PM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.2.12

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `novatech_db`
--

-- --------------------------------------------------------

--
-- Table structure for table `support_cases`
--

CREATE TABLE `support_cases` (
  `id` int(11) NOT NULL,
  `student_id` int(11) DEFAULT NULL,
  `teacher_id` int(11) DEFAULT NULL,
  `case_number` varchar(20) NOT NULL,
  `subject` varchar(255) NOT NULL,
  `description` text NOT NULL,
  `category` enum('Technical','Academic','Billing','Account','Other') NOT NULL,
  `priority` enum('Low','Medium','High','Urgent') DEFAULT 'Medium',
  `status` enum('Open','In Progress','Resolved','Closed') DEFAULT 'Open',
  `admin_notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `last_viewed_by_teacher` datetime DEFAULT NULL,
  `logged_by_role` enum('student','parent','teacher','content_developer','admin') DEFAULT 'student'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `support_cases`
--

INSERT INTO `support_cases` (`id`, `student_id`, `teacher_id`, `case_number`, `subject`, `description`, `category`, `priority`, `status`, `admin_notes`, `created_at`, `updated_at`, `last_viewed_by_teacher`, `logged_by_role`) VALUES
(1, 5, NULL, 'CASE-20250927-8772', 'i cannot see my timetable ', 'i cannot see the new timetable for updated subjects', 'Academic', 'Medium', 'Open', NULL, '2025-09-27 18:09:14', '2025-09-27 18:09:14', NULL, 'student'),
(3, 6, NULL, 'CASE-20251016-2839', 'Dasboard', 'hi', 'Technical', 'Medium', 'Closed', '', '2025-10-16 18:00:53', '2025-10-20 09:41:11', NULL, 'student'),
(4, 49, NULL, 'PARENT-20251028-6830', 'Progress visibility', 'I am unable to see my child\'s progress.', '', 'Medium', 'Resolved', 'Thank you for your patience.', '2025-10-28 19:35:12', '2025-10-30 12:56:26', NULL, 'parent'),
(5, 49, NULL, 'PARENT-20251028-5966', 'Progress visibility', 'I am unable to see my child\'s progress.', '', 'Medium', 'Resolved', '', '2025-10-28 19:36:23', '2025-10-30 11:33:14', NULL, 'parent'),
(6, 49, NULL, 'PARENT-20251028-3335', 'Lessons', 'The lesson progress is not being updated.', 'Technical', 'Medium', 'Resolved', '', '2025-10-28 19:54:54', '2025-10-28 21:02:08', NULL, 'parent'),
(7, 4, 29, 'TEACH-20251030-9686', 'Live lessons', 'I cant access my live-lessons.', 'Technical', 'Medium', 'In Progress', '', '2025-10-30 13:56:11', '2025-10-30 19:46:52', '2025-10-30 21:46:52', 'teacher');

--
-- Indexes for dumped tables
--

--
-- Indexes for table `support_cases`
--
ALTER TABLE `support_cases`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `case_number` (`case_number`),
  ADD KEY `student_id` (`student_id`),
  ADD KEY `teacher_id` (`teacher_id`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `support_cases`
--
ALTER TABLE `support_cases`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=8;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `support_cases`
--
ALTER TABLE `support_cases`
  ADD CONSTRAINT `fk_support_cases_teacher` FOREIGN KEY (`teacher_id`) REFERENCES `users` (`id`),
  ADD CONSTRAINT `support_cases_ibfk_1` FOREIGN KEY (`student_id`) REFERENCES `students` (`id`) ON DELETE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
