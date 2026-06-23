-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Oct 30, 2025 at 11:00 PM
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
-- Table structure for table `notifications`
--

CREATE TABLE `notifications` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `type` enum('general','assignment','live_lesson','exam','study_group','case_update','progress','announcement','payment') NOT NULL DEFAULT 'general',
  `message` text NOT NULL,
  `metadata` text DEFAULT NULL,
  `is_read` tinyint(1) DEFAULT 0,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `notifications`
--

INSERT INTO `notifications` (`id`, `user_id`, `type`, `message`, `metadata`, `is_read`, `created_at`) VALUES
(1, 5, 'study_group', 'You created the study group \'English study group\'.', NULL, 1, '2025-09-24 14:17:42'),
(2, 5, 'study_group', 'You joined a study group.', NULL, 1, '2025-09-24 14:29:39'),
(3, 5, 'study_group', 'You joined a study group.', NULL, 1, '2025-09-24 15:20:30'),
(4, 5, 'study_group', 'You joined a study group.', NULL, 1, '2025-09-24 15:41:09'),
(5, 6, 'general', 'Your package has been downgraded to Basic.', NULL, 0, '2025-09-25 00:12:04'),
(62, 49, 'study_group', 'You joined a study group.', NULL, 0, '2025-10-16 21:20:33'),
(88, 49, 'exam', 'Your mock exam \'Mock Exam\' has been graded. You scored 80.0% (8/10 marks). Click to view detailed feedback.', NULL, 0, '2025-10-20 04:23:42'),
(89, 49, 'general', 'Your package has been downgraded to Basic.', NULL, 0, '2025-10-20 09:35:11'),
(90, 49, 'exam', 'Your mock exam \'Mock Exam\' has been graded. You scored 15.0% (1/10 marks). Click to view detailed feedback.', NULL, 0, '2025-10-20 10:25:31'),
(91, 49, '', 'Your tutor request for English has been submitted successfully. Your assigned tutor (Puleng Mohube) will contact you within 24 hours.', NULL, 0, '2025-10-20 10:33:49'),
(93, 6, 'study_group', 'You joined a study group.', NULL, 0, '2025-10-20 11:29:54'),
(94, 37, 'general', 'Your support case #PARENT-20251028-5966 status has been updated to: Resolved', NULL, 0, '2025-10-30 13:33:14'),
(95, 37, 'general', 'Your support case #PARENT-20251028-6830 status has been updated to: In Progress', NULL, 0, '2025-10-30 14:22:32'),
(96, 37, 'general', 'Your support case #PARENT-20251028-6830 status has been updated to: Resolved', NULL, 0, '2025-10-30 14:56:27');

--
-- Indexes for dumped tables
--

--
-- Indexes for table `notifications`
--
ALTER TABLE `notifications`
  ADD PRIMARY KEY (`id`),
  ADD KEY `user_id` (`user_id`),
  ADD KEY `is_read` (`is_read`),
  ADD KEY `created_at` (`created_at`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `notifications`
--
ALTER TABLE `notifications`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=97;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
