-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Nov 20, 2026 at 01:39 AM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.1.25

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `spotit_auth_db`
--
CREATE DATABASE IF NOT EXISTS `spotit_auth_db` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `spotit_auth_db`;

-- --------------------------------------------------------

--
-- Table structure for table `login_attempts`
--

CREATE TABLE `login_attempts` (
  `id` int(11) NOT NULL,
  `identifier` varchar(200) NOT NULL COMMENT 'Email address being attempted',
  `attempt_count` int(11) NOT NULL DEFAULT 1,
  `locked_until` datetime DEFAULT NULL COMMENT 'NULL = not locked',
  `last_attempt` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `notifications`
--

CREATE TABLE `notifications` (
  `notification_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL COMMENT 'Recipient — from users table',
  `type` varchar(60) NOT NULL COMMENT 'e.g. potential_lost, confirmed_missing, item_recovered, new_claim, claim_completed',
  `title` varchar(300) NOT NULL,
  `body` text NOT NULL,
  `detection_id` int(11) DEFAULT NULL COMMENT 'Linked detection from spotit_monitor_db (denormalized)',
  `claim_id` int(11) DEFAULT NULL COMMENT 'Linked claim from spotit_lf_db.claims (denormalized)',
  `action_url` varchar(300) DEFAULT NULL COMMENT 'Relative URL the user should navigate to on click',
  `room_id` varchar(20) DEFAULT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `read_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `password_resets`
--

CREATE TABLE `password_resets` (
  `id` int(11) NOT NULL,
  `email` varchar(200) NOT NULL,
  `code_hash` varchar(255) NOT NULL COMMENT 'password_hash() of the 6-digit code',
  `reset_token` varchar(64) DEFAULT NULL COMMENT 'Authorises the password change itself',
  `attempts` tinyint(4) NOT NULL DEFAULT 0 COMMENT 'Wrong-code tries; row dies at 5',
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL COMMENT 'Set when the password is actually changed',
  `requested_ip` varchar(45) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `tour_status`
--

CREATE TABLE `tour_status` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `role` enum('student','staff','admin') NOT NULL,
  `completed` tinyint(1) NOT NULL DEFAULT 0,
  `completed_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `id` int(11) NOT NULL,
  `full_name` varchar(200) NOT NULL,
  `email` varchar(200) NOT NULL COMMENT 'Must end in @dlsud.edu.ph',
  `id_number` varchar(20) DEFAULT NULL COMMENT 'University ID e.g. 2021-00001',
  `password_hash` varchar(255) DEFAULT NULL COMMENT 'NULL for OAuth-only accounts',
  `role` enum('student','staff','admin') NOT NULL DEFAULT 'student',
  `auth_provider` enum('manual','microsoft') NOT NULL DEFAULT 'manual',
  `microsoft_id` varchar(100) DEFAULT NULL COMMENT 'Azure AD object ID',
  `avatar` varchar(300) DEFAULT NULL COMMENT 'Profile photo URL',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `account_status` enum('active','archived','banned','deleted') NOT NULL DEFAULT 'active',
  `status_reason` varchar(255) DEFAULT NULL COMMENT 'Why it was archived / banned / deleted',
  `status_by` int(11) DEFAULT NULL COMMENT 'Admin user id who changed the status',
  `status_at` datetime DEFAULT NULL,
  `email_verified` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = the address was proven by clicking the emailed link',
  `verification_token` varchar(64) DEFAULT NULL COMMENT 'Single-use signup token. NULL once redeemed.',
  `verification_sent_at` datetime DEFAULT NULL COMMENT 'When the current token was issued ÔÇö drives expiry and resend throttling',
  `email_verified_at` datetime DEFAULT NULL,
  `last_login_at` datetime DEFAULT NULL,
  `last_seen_at` datetime DEFAULT NULL COMMENT 'Last page check-in; online while under 90 s old',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT NULL ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Indexes for dumped tables
--

--
-- Indexes for table `login_attempts`
--
ALTER TABLE `login_attempts`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_identifier` (`identifier`),
  ADD KEY `idx_locked` (`locked_until`);

--
-- Indexes for table `notifications`
--
ALTER TABLE `notifications`
  ADD PRIMARY KEY (`notification_id`),
  ADD KEY `idx_user_unread` (`user_id`,`is_read`),
  ADD KEY `idx_user` (`user_id`),
  ADD KEY `idx_type` (`type`),
  ADD KEY `idx_created` (`created_at`),
  ADD KEY `idx_detection` (`detection_id`),
  ADD KEY `idx_claim` (`claim_id`);

--
-- Indexes for table `password_resets`
--
ALTER TABLE `password_resets`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_email` (`email`),
  ADD KEY `idx_token` (`reset_token`),
  ADD KEY `idx_expires` (`expires_at`);

--
-- Indexes for table `tour_status`
--
ALTER TABLE `tour_status`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_user_role` (`user_id`,`role`),
  ADD KEY `idx_user` (`user_id`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_email` (`email`),
  ADD UNIQUE KEY `uq_id_number` (`id_number`),
  ADD UNIQUE KEY `uq_microsoft_id` (`microsoft_id`),
  ADD KEY `idx_role` (`role`),
  ADD KEY `idx_active` (`is_active`),
  ADD KEY `idx_verify_token` (`verification_token`),
  ADD KEY `idx_last_seen` (`last_seen_at`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `login_attempts`
--
ALTER TABLE `login_attempts`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `notifications`
--
ALTER TABLE `notifications`
  MODIFY `notification_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `password_resets`
--
ALTER TABLE `password_resets`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `tour_status`
--
ALTER TABLE `tour_status`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- Database: `spotit_community_db`
--
CREATE DATABASE IF NOT EXISTS `spotit_community_db` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `spotit_community_db`;

-- --------------------------------------------------------

--
-- Table structure for table `announcements`
--

CREATE TABLE `announcements` (
  `announcement_id` int(11) NOT NULL,
  `author_id` int(11) NOT NULL COMMENT 'user_id from spotit_auth_db ??? admin only',
  `author_name` varchar(200) NOT NULL COMMENT 'Denormalized for display speed',
  `title` varchar(300) NOT NULL,
  `content` text NOT NULL,
  `category` enum('laboratory_advisory','lost_and_found','claiming_schedule','maintenance','system_update','general') NOT NULL DEFAULT 'general',
  `is_pinned` tinyint(1) NOT NULL DEFAULT 0,
  `is_published` tinyint(1) NOT NULL DEFAULT 1,
  `attachment_path` varchar(300) DEFAULT NULL,
  `view_count` int(11) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT NULL ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `forum_comments`
--

CREATE TABLE `forum_comments` (
  `comment_id` int(11) NOT NULL,
  `post_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `author_name` varchar(200) NOT NULL COMMENT 'Denormalized',
  `author_role` varchar(30) NOT NULL DEFAULT 'student',
  `parent_comment_id` int(11) DEFAULT NULL COMMENT 'NULL = top-level; set = reply to comment',
  `depth` tinyint(4) NOT NULL DEFAULT 0 COMMENT 'Nesting depth (0=top-level, max=5)',
  `content` text NOT NULL,
  `upvotes` int(11) NOT NULL DEFAULT 0,
  `downvotes` int(11) NOT NULL DEFAULT 0,
  `score` int(11) GENERATED ALWAYS AS (`upvotes` - `downvotes`) STORED,
  `is_removed` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT NULL ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `forum_posts`
--

CREATE TABLE `forum_posts` (
  `post_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `author_name` varchar(200) NOT NULL COMMENT 'Denormalized',
  `author_role` varchar(30) NOT NULL DEFAULT 'student',
  `title` varchar(300) NOT NULL,
  `content` text NOT NULL,
  `category` enum('lost_and_found','found_item','general','question','detection_thread','lost_item') NOT NULL DEFAULT 'general',
  `flair` varchar(80) DEFAULT NULL COMMENT 'Optional user-set flair label',
  `detection_id` int(11) DEFAULT NULL COMMENT 'Links to spotit_monitor_db.detections',
  `detection_room` varchar(30) DEFAULT NULL COMMENT 'Denormalized room_id',
  `detection_item` varchar(150) DEFAULT NULL COMMENT 'Detected item description',
  `detection_snap` varchar(300) DEFAULT NULL COMMENT 'Snapshot URL from monitoring DB',
  `is_auto_generated` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = system created from detection',
  `upvotes` int(11) NOT NULL DEFAULT 0,
  `downvotes` int(11) NOT NULL DEFAULT 0,
  `score` int(11) GENERATED ALWAYS AS (`upvotes` - `downvotes`) STORED,
  `comment_count` int(11) NOT NULL DEFAULT 0,
  `is_locked` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Admin can lock a thread',
  `is_removed` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT NULL ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `forum_votes`
--

CREATE TABLE `forum_votes` (
  `vote_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `post_id` int(11) DEFAULT NULL,
  `comment_id` int(11) DEFAULT NULL,
  `vote_type` tinyint(4) NOT NULL COMMENT '1 = upvote, -1 = downvote',
  `created_at` datetime NOT NULL DEFAULT current_timestamp()
) ;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `announcements`
--
ALTER TABLE `announcements`
  ADD PRIMARY KEY (`announcement_id`),
  ADD KEY `idx_category` (`category`),
  ADD KEY `idx_pinned` (`is_pinned`),
  ADD KEY `idx_published` (`is_published`),
  ADD KEY `idx_created` (`created_at`);

--
-- Indexes for table `forum_comments`
--
ALTER TABLE `forum_comments`
  ADD PRIMARY KEY (`comment_id`),
  ADD KEY `idx_post` (`post_id`),
  ADD KEY `idx_user` (`user_id`),
  ADD KEY `idx_parent` (`parent_comment_id`),
  ADD KEY `idx_depth` (`depth`),
  ADD KEY `idx_created` (`created_at`);

--
-- Indexes for table `forum_posts`
--
ALTER TABLE `forum_posts`
  ADD PRIMARY KEY (`post_id`),
  ADD KEY `idx_user` (`user_id`),
  ADD KEY `idx_category` (`category`),
  ADD KEY `idx_score` (`score`),
  ADD KEY `idx_created` (`created_at`),
  ADD KEY `idx_detection` (`detection_id`);

--
-- Indexes for table `forum_votes`
--
ALTER TABLE `forum_votes`
  ADD PRIMARY KEY (`vote_id`),
  ADD UNIQUE KEY `uq_user_post` (`user_id`,`post_id`),
  ADD UNIQUE KEY `uq_user_comment` (`user_id`,`comment_id`),
  ADD KEY `idx_post` (`post_id`),
  ADD KEY `idx_comment` (`comment_id`),
  ADD KEY `idx_user` (`user_id`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `announcements`
--
ALTER TABLE `announcements`
  MODIFY `announcement_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `forum_comments`
--
ALTER TABLE `forum_comments`
  MODIFY `comment_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `forum_posts`
--
ALTER TABLE `forum_posts`
  MODIFY `post_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `forum_votes`
--
ALTER TABLE `forum_votes`
  MODIFY `vote_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- Constraints for dumped tables
--

-- listing_handoffs (migration 12)
CREATE TABLE IF NOT EXISTS `listing_handoffs` (
  `id`                     int(11)      NOT NULL AUTO_INCREMENT,
  `post_id`                int(11)      NOT NULL COMMENT 'forum_posts.post_id (the listing)',
  `poster_id`              int(11)      NOT NULL COMMENT 'listing author, user_id from spotit_auth_db',
  `requester_id`           int(11)      NOT NULL COMMENT 'student who responded, user_id from spotit_auth_db',
  `requester_name`         varchar(200) NOT NULL COMMENT 'Denormalized',
  `poster_name`            varchar(200) NOT NULL COMMENT 'Denormalized',
  `message`                text         NOT NULL COMMENT 'Description proving ownership / where it was found',
  `status`                 enum('requested','accepted','declined','cancelled','completed') NOT NULL DEFAULT 'requested',
  `poster_confirmed_at`    datetime     DEFAULT NULL,
  `requester_confirmed_at` datetime     DEFAULT NULL,
  `created_at`             datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`             datetime     DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_post`      (`post_id`),
  KEY `idx_poster`    (`poster_id`),
  KEY `idx_requester` (`requester_id`),
  KEY `idx_status`    (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Constraints for table `forum_comments`
--
ALTER TABLE `forum_comments`
  ADD CONSTRAINT `forum_comments_ibfk_1` FOREIGN KEY (`post_id`) REFERENCES `forum_posts` (`post_id`) ON DELETE CASCADE;
--
-- Database: `spotit_lf_db`
--
CREATE DATABASE IF NOT EXISTS `spotit_lf_db` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `spotit_lf_db`;

-- --------------------------------------------------------

--
-- Table structure for table `claims`
--

CREATE TABLE `claims` (
  `id` int(11) NOT NULL,
  `recovery_id` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL COMMENT 'user_id from spotit_auth_db',
  `claimant_name` varchar(200) NOT NULL,
  `university_id` varchar(20) NOT NULL,
  `contact` varchar(50) DEFAULT NULL,
  `item_description` text NOT NULL COMMENT 'Claimant provided description for verification',
  `webcam_snapshot` varchar(300) DEFAULT NULL COMMENT 'Photo taken at claiming station handoff',
  `status` enum('pending','verified','claimed','rejected','archived') NOT NULL DEFAULT 'pending',
  `verified_by` int(11) DEFAULT NULL COMMENT 'user_id of verifying staff',
  `verification_notes` text DEFAULT NULL,
  `submitted_at` datetime NOT NULL DEFAULT current_timestamp(),
  `claimed_at` datetime DEFAULT NULL COMMENT 'Timestamp of physical handoff',
  `archived_at` datetime DEFAULT NULL COMMENT 'When the end-of-year donation purge archived this claim and removed its photo',
  `read_at` datetime DEFAULT NULL,
  `claim_date` date GENERATED ALWAYS AS (cast(`submitted_at` as date)) STORED
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `recovered_items`
--

CREATE TABLE `recovered_items` (
  `recovery_id` int(11) NOT NULL,
  `detection_id` int(11) DEFAULT NULL COMMENT 'From spotit_monitor_db.detections — nullable for manual surrenders',
  `room_id` varchar(20) NOT NULL COMMENT 'Denormalized from rooms table',
  `item_description` text NOT NULL COMMENT 'Full text description of the item',
  `item_type` varchar(100) DEFAULT NULL COMMENT 'e.g. Umbrella, Cellphone, Keyboard',
  `item_tier` enum('tier1','tier2','tier3','tier4') DEFAULT 'tier1',
  `found_location` varchar(200) DEFAULT NULL COMMENT 'Specific location e.g. WS-07, near door',
  `snapshot_path` varchar(300) DEFAULT NULL COMMENT 'Reference photo of the item',
  `recovered_at` datetime NOT NULL DEFAULT current_timestamp(),
  `recovered_by` int(11) DEFAULT NULL COMMENT 'user_id of staff who secured item',
  `source` enum('cctv_auto','manual_surrender') NOT NULL DEFAULT 'cctv_auto',
  `status` enum('recovered','pending_claim','claimed','unclaimed_archived') NOT NULL DEFAULT 'recovered',
  `archived_at` datetime DEFAULT NULL,
  `notes` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `surrender_logs`
--

CREATE TABLE `surrender_logs` (
  `surrender_id` int(11) NOT NULL,
  `recovery_id` int(11) DEFAULT NULL COMMENT 'Links to recovered_items once created',
  `surrendered_by` varchar(200) NOT NULL COMMENT 'Name of person who surrendered the item',
  `surrenderer_id` varchar(20) DEFAULT NULL COMMENT 'University ID of surrenderer',
  `item_description` text NOT NULL,
  `room_id` varchar(20) DEFAULT NULL COMMENT 'Where item was found',
  `detection_id` int(11) DEFAULT NULL COMMENT 'Linked detection event if any',
  `staff_accepted_by` int(11) DEFAULT NULL COMMENT 'user_id of accepting staff',
  `surrendered_at` datetime NOT NULL DEFAULT current_timestamp(),
  `source` enum('student','staff','faculty') NOT NULL DEFAULT 'student'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `claims`
--
ALTER TABLE `claims`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_recovery` (`recovery_id`),
  ADD KEY `idx_user` (`user_id`),
  ADD KEY `idx_status` (`status`),
  ADD KEY `idx_submitted` (`submitted_at`),
  ADD KEY `idx_univ_id` (`university_id`),
  ADD KEY `idx_archived` (`archived_at`);

--
-- Indexes for table `recovered_items`
--
ALTER TABLE `recovered_items`
  ADD PRIMARY KEY (`recovery_id`),
  ADD KEY `idx_room` (`room_id`),
  ADD KEY `idx_status` (`status`),
  ADD KEY `idx_recovered` (`recovered_at`),
  ADD KEY `idx_detection` (`detection_id`);

--
-- Indexes for table `surrender_logs`
--
ALTER TABLE `surrender_logs`
  ADD PRIMARY KEY (`surrender_id`),
  ADD KEY `idx_recovery` (`recovery_id`),
  ADD KEY `idx_room` (`room_id`),
  ADD KEY `idx_surrender` (`surrendered_at`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `claims`
--
ALTER TABLE `claims`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `recovered_items`
--
ALTER TABLE `recovered_items`
  MODIFY `recovery_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `surrender_logs`
--
ALTER TABLE `surrender_logs`
  MODIFY `surrender_id` int(11) NOT NULL AUTO_INCREMENT;
--
-- Database: `spotit_monitor_db`
--
CREATE DATABASE IF NOT EXISTS `spotit_monitor_db` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `spotit_monitor_db`;

-- --------------------------------------------------------

--
-- Table structure for table `accuracy_trials`
--

CREATE TABLE `accuracy_trials` (
  `trial_id` int(11) NOT NULL,
  `trial_timestamp` datetime NOT NULL DEFAULT current_timestamp(),
  `room_id` varchar(20) DEFAULT NULL,
  `camera_no` tinyint(1) DEFAULT NULL,
  `roi_label` varchar(150) DEFAULT NULL,
  `scenario` varchar(40) DEFAULT NULL,
  `expected_state` enum('present','absent') NOT NULL,
  `detected_state` enum('present','absent') NOT NULL,
  `classification` enum('TP','FP','TN','FN') NOT NULL,
  `response_sec` decimal(6,2) DEFAULT NULL,
  `notes` varchar(300) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `detections`
--

CREATE TABLE `detections` (
  `detection_id` int(11) NOT NULL,
  `room_id` varchar(20) NOT NULL,
  `object_type` varchar(100) DEFAULT NULL COMMENT 'From ROI label e.g. Monitor',
  `object_zone` varchar(150) DEFAULT NULL COMMENT 'Inspection zone label e.g. WS-07 Monitor Zone',
  `camera_no` tinyint(1) NOT NULL DEFAULT 1 COMMENT '1 = camera 1 / LEFT, 2 = camera 2 / RIGHT (migration 14)',
  `detected_at` datetime NOT NULL DEFAULT current_timestamp(),
  `snapshot_path` varchar(300) DEFAULT NULL COMMENT 'Relative path in uploads/snapshots/',
  `snapshot_path_b` varchar(300) DEFAULT NULL COMMENT 'Second snapshot path, showing interaction/removal',
  `baseline_count` int(11) NOT NULL DEFAULT 0,
  `live_count` int(11) NOT NULL DEFAULT 0,
  `deviation` int(11) GENERATED ALWAYS AS (`live_count` - `baseline_count`) STORED,
  `validation_status` enum('pending_review','auto_accepted','verified','rejected','needs_review') NOT NULL DEFAULT 'pending_review' COMMENT 'Human-in-the-loop verification state, independent of item status.',
  `validated_by` int(11) DEFAULT NULL COMMENT 'user_id of staff who validated (NULL if auto_accepted)',
  `validated_at` datetime DEFAULT NULL COMMENT 'Timestamp of human validation action',
  `status` enum('pending','potential','confirmed_missing','dismissed','recovered') NOT NULL DEFAULT 'pending',
  `notes` text DEFAULT NULL,
  `is_removed` tinyint(1) NOT NULL DEFAULT 0,
  `verified_by` int(11) DEFAULT NULL COMMENT 'user_id of staff who verified',
  `updated_at` datetime DEFAULT NULL ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `monitoring_logs`
--

CREATE TABLE `monitoring_logs` (
  `log_id` int(11) NOT NULL,
  `room_id` varchar(20) DEFAULT NULL,
  `event_type` varchar(80) NOT NULL COMMENT 'e.g. user_login, recalibration, motion_pause',
  `event_message` text DEFAULT NULL,
  `triggered_by` int(11) DEFAULT NULL COMMENT 'user_id if user-triggered',
  `logged_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `registered_lab_items`
--

CREATE TABLE `registered_lab_items` (
  `item_id` int(11) NOT NULL,
  `room_id` varchar(20) NOT NULL,
  `item_name` varchar(150) NOT NULL COMMENT 'Human label e.g. Workstation 7 Monitor',
  `roi_label` varchar(100) NOT NULL COMMENT 'Short code e.g. WS-07-MON',
  `camera_no` tinyint(1) NOT NULL DEFAULT 1 COMMENT 'Designated camera: 1 = LEFT, 2 = RIGHT (migration 14)',
  `baseline_image` varchar(300) DEFAULT NULL COMMENT 'Reference frame crop for this ROI',
  `bounding_box` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL COMMENT '{x, y, w, h} in pixel coords' CHECK (json_valid(`bounding_box`)),
  `tolerance_zone` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL COMMENT 'Expanded search zone {x, y, w, h}' CHECK (json_valid(`tolerance_zone`)),
  `expected_count` int(11) NOT NULL DEFAULT 1,
  `tier` enum('tier1','tier2','tier3','tier4') NOT NULL DEFAULT 'tier1',
  `tolerance_note` varchar(300) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `registered_by` int(11) DEFAULT NULL COMMENT 'user_id from auth DB (denormalized)',
  `registered_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `rooms`
--

CREATE TABLE `rooms` (
  `room_id` varchar(20) NOT NULL COMMENT 'e.g. MLH306',
  `room_name` varchar(150) NOT NULL,
  `floor` varchar(30) DEFAULT NULL COMMENT 'e.g. 3rd Floor MLH',
  `room_type` varchar(60) DEFAULT NULL COMMENT 'e.g. Computer Lab',
  `camera_count` tinyint(4) NOT NULL DEFAULT 1,
  `baseline_image` varchar(300) DEFAULT NULL COMMENT 'Path to reference frame image',
  `baseline_count` int(11) NOT NULL DEFAULT 0 COMMENT 'Expected total item count',
  `monitoring_status` enum('active','inactive','calibrating') NOT NULL DEFAULT 'inactive',
  `last_calibrated` datetime DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `is_enabled` tinyint(1) NOT NULL DEFAULT 1 COMMENT 'Service state: 0 = taken out of service by an admin. Keeps all data, releases its camera_ip claim',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `camera_ip` varchar(100) DEFAULT NULL,
  `camera_user` varchar(100) DEFAULT NULL,
  `camera_pass` varchar(100) DEFAULT NULL,
  `camera2_ip` varchar(45) DEFAULT NULL,
  `camera2_user` varchar(100) DEFAULT NULL,
  `camera2_pass` varchar(100) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `accuracy_trials`
--
ALTER TABLE `accuracy_trials`
  ADD PRIMARY KEY (`trial_id`),
  ADD KEY `idx_trial_room_cam` (`room_id`,`camera_no`);

--
-- Indexes for table `detections`
--
ALTER TABLE `detections`
  ADD PRIMARY KEY (`detection_id`),
  ADD KEY `idx_room` (`room_id`),
  ADD KEY `idx_status` (`status`),
  ADD KEY `idx_detected` (`detected_at`),
  ADD KEY `idx_deviation` (`deviation`),
  ADD KEY `idx_validation_status` (`validation_status`);

--
-- Indexes for table `monitoring_logs`
--
ALTER TABLE `monitoring_logs`
  ADD PRIMARY KEY (`log_id`),
  ADD KEY `idx_room` (`room_id`),
  ADD KEY `idx_type` (`event_type`),
  ADD KEY `idx_logged` (`logged_at`),
  ADD KEY `idx_triggered` (`triggered_by`);

--
-- Indexes for table `registered_lab_items`
--
ALTER TABLE `registered_lab_items`
  ADD PRIMARY KEY (`item_id`),
  ADD KEY `idx_room` (`room_id`),
  ADD KEY `idx_active` (`is_active`);

--
-- Indexes for table `rooms`
--
ALTER TABLE `rooms`
  ADD PRIMARY KEY (`room_id`),
  ADD KEY `idx_status` (`monitoring_status`),
  ADD KEY `idx_active` (`is_active`),
  ADD KEY `idx_enabled` (`is_enabled`),
  ADD KEY `idx_camera_ip` (`camera_ip`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `accuracy_trials`
--
ALTER TABLE `accuracy_trials`
  MODIFY `trial_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `detections`
--
ALTER TABLE `detections`
  MODIFY `detection_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `monitoring_logs`
--
ALTER TABLE `monitoring_logs`
  MODIFY `log_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `registered_lab_items`
--
ALTER TABLE `registered_lab_items`
  MODIFY `item_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `registered_lab_items`
--
ALTER TABLE `registered_lab_items`
  ADD CONSTRAINT `registered_lab_items_ibfk_1` FOREIGN KEY (`room_id`) REFERENCES `rooms` (`room_id`) ON DELETE CASCADE;
--
-- Database: `spotit_user_db`
--
CREATE DATABASE IF NOT EXISTS `spotit_user_db` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `spotit_user_db`;

-- --------------------------------------------------------

--
-- Table structure for table `user_profiles`
--

CREATE TABLE `user_profiles` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL COMMENT 'Mirrors users.id from spotit_auth_db',
  `name` varchar(200) DEFAULT NULL,
  `email` varchar(200) DEFAULT NULL COMMENT 'Denormalized for quick lookup',
  `phone` varchar(50) DEFAULT NULL,
  `course` varchar(100) DEFAULT NULL COMMENT 'e.g. BS Computer Engineering',
  `year_level` varchar(20) DEFAULT NULL COMMENT 'e.g. 3rd Year',
  `profile_pic` varchar(300) DEFAULT NULL COMMENT 'URL or path to profile picture',
  `role` varchar(30) DEFAULT NULL COMMENT 'Denormalized from auth DB',
  `department` varchar(100) DEFAULT NULL COMMENT 'e.g. College of Engineering',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `user_settings`
--

CREATE TABLE `user_settings` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `settings_json` text NOT NULL COMMENT 'JSON object of all user preferences',
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `user_profiles`
--
ALTER TABLE `user_profiles`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_user_id` (`user_id`),
  ADD KEY `idx_email` (`email`);

--
-- Indexes for table `user_settings`
--
ALTER TABLE `user_settings`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_user_settings` (`user_id`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `user_profiles`
--
ALTER TABLE `user_profiles`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `user_settings`
--
ALTER TABLE `user_settings`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;

-- ── Appended 2026-11-22: migration 10 (post moderation). Kept here so a fresh
-- install from this file matches database/schema. Idempotent.
USE `spotit_community_db`;

ALTER TABLE `forum_posts`
  ADD COLUMN IF NOT EXISTS `moderation_status` enum('pending','approved','rejected','archived')
      NOT NULL DEFAULT 'approved' AFTER `is_removed`,
  ADD COLUMN IF NOT EXISTS `moderated_by`    int(11)      DEFAULT NULL AFTER `moderation_status`,
  ADD COLUMN IF NOT EXISTS `moderated_at`    datetime     DEFAULT NULL AFTER `moderated_by`,
  ADD COLUMN IF NOT EXISTS `moderation_note` varchar(300) DEFAULT NULL AFTER `moderated_at`,
  ADD COLUMN IF NOT EXISTS `item_location`   varchar(120) DEFAULT NULL AFTER `moderation_note`,
  ADD INDEX  IF NOT EXISTS `idx_moderation` (`moderation_status`);

-- ── Appended 2026-11-22: migration 11 (announcement read receipts). Idempotent.
USE `spotit_community_db`;

CREATE TABLE IF NOT EXISTS `announcement_reads` (
  `announcement_id` int(11)  NOT NULL,
  `user_id`         int(11)  NOT NULL COMMENT 'user_id from spotit_auth_db',
  `read_at`         datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`announcement_id`, `user_id`),
  KEY `idx_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Appended 2026-11-24: migration 19 (found-item details, photos, feed reports). Idempotent.
USE `spotit_community_db`;

ALTER TABLE `forum_posts`
  ADD COLUMN IF NOT EXISTS `item_floor`   varchar(60)  DEFAULT NULL COMMENT 'Floor label derived from the room code, e.g. 3rd Floor · MLH' AFTER `item_location`,
  ADD COLUMN IF NOT EXISTS `seen_at`      datetime     DEFAULT NULL COMMENT 'When the finder saw the item' AFTER `item_floor`,
  ADD COLUMN IF NOT EXISTS `dropoff_at`   datetime     DEFAULT NULL COMMENT 'When the finder will bring it to the Dispensing Room' AFTER `seen_at`,
  ADD COLUMN IF NOT EXISTS `at_dispensing` tinyint(1)  NOT NULL DEFAULT 0 COMMENT '1 = item already at the Dispensing Room (admin/housekeeper post)' AFTER `dropoff_at`,
  ADD COLUMN IF NOT EXISTS `image1`       varchar(200) DEFAULT NULL COMMENT 'File name in uploads/listings/' AFTER `at_dispensing`,
  ADD COLUMN IF NOT EXISTS `image2`       varchar(200) DEFAULT NULL COMMENT 'File name in uploads/listings/' AFTER `image1`,
  ADD COLUMN IF NOT EXISTS `received_recovery_id` int(11) DEFAULT NULL COMMENT 'spotit_lf_db.recovered_items row created on receipt' AFTER `image2`,
  ADD COLUMN IF NOT EXISTS `upvote_milestone` int(11) NOT NULL DEFAULT 0 COMMENT 'Last upvote milestone notified' AFTER `comment_count`;

CREATE TABLE IF NOT EXISTS `forum_reports` (
  `report_id`     int(11)      NOT NULL AUTO_INCREMENT,
  `post_id`       int(11)      NOT NULL,
  `reporter_id`   int(11)      NOT NULL COMMENT 'user_id from spotit_auth_db',
  `reporter_name` varchar(200) NOT NULL COMMENT 'Denormalized',
  `reason`        varchar(40)  NOT NULL COMMENT 'spam | harassment | false_info | inappropriate | other',
  `details`       varchar(500) DEFAULT NULL,
  `status`        enum('open','upheld','dismissed') NOT NULL DEFAULT 'open',
  `reviewed_by`   int(11)      DEFAULT NULL,
  `reviewed_at`   datetime     DEFAULT NULL,
  `created_at`    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`report_id`),
  UNIQUE KEY `uq_post_reporter` (`post_id`, `reporter_id`),
  KEY `idx_status` (`status`),
  KEY `idx_post`   (`post_id`),
  CONSTRAINT `fk_report_post` FOREIGN KEY (`post_id`) REFERENCES `forum_posts` (`post_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
