-- Fresh installation only. No DROP or production data.
-- MySQL dump 10.14  Distrib 5.5.65-MariaDB, for Linux (x86_64)
--
-- ------------------------------------------------------
-- Server version	5.5.65-MariaDB

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;

--
-- Table structure for table `dialup_app_settings`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `dialup_app_settings` (
  `setting_key` varchar(100) NOT NULL,
  `setting_value` varchar(255) NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dialup_calls`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `dialup_calls` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `job_id` bigint(20) unsigned NOT NULL,
  `queue_id` int(10) unsigned NOT NULL,
  `extension` varchar(20) NOT NULL,
  `reservation_token` varchar(64) NOT NULL,
  `action_id` varchar(100) DEFAULT NULL,
  `call_id` varchar(100) DEFAULT NULL,
  `status` enum('reserved','originating','ringing','client_answered','agent_connected','ended','failed') NOT NULL DEFAULT 'reserved',
  `started_at` datetime DEFAULT NULL,
  `answered_at` datetime DEFAULT NULL,
  `connected_at` datetime DEFAULT NULL,
  `ended_at` datetime DEFAULT NULL,
  `result` varchar(50) DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_reservation_token` (`reservation_token`),
  KEY `idx_job_id` (`job_id`),
  KEY `idx_call_id` (`call_id`),
  KEY `idx_status` (`status`),
  KEY `idx_queue_extension` (`queue_id`,`extension`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dialup_channel_pool_trunks`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `dialup_channel_pool_trunks` (
  `pool_id` int(10) unsigned NOT NULL,
  `trunk_id` int(11) NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`pool_id`,`trunk_id`),
  UNIQUE KEY `uq_trunk_pool` (`trunk_id`),
  CONSTRAINT `fk_dialup_pool_trunks_pool` FOREIGN KEY (`pool_id`) REFERENCES `dialup_channel_pools` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dialup_channel_pools`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `dialup_channel_pools` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `max_channels` int(10) unsigned NOT NULL DEFAULT '0',
  `enabled` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pool_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dialup_channel_reservations`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `dialup_channel_reservations` (
  `call_id` bigint(20) unsigned NOT NULL,
  `pool_id` int(10) unsigned NOT NULL,
  `queue_id` int(10) unsigned NOT NULL,
  `outbound_route_id` int(11) NOT NULL,
  `state` enum('reserved','active','released') NOT NULL DEFAULT 'reserved',
  `reserved_at` datetime NOT NULL,
  `activated_at` datetime DEFAULT NULL,
  `released_at` datetime DEFAULT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`call_id`),
  KEY `idx_pool_state` (`pool_id`,`state`),
  KEY `idx_queue_state` (`queue_id`,`state`),
  CONSTRAINT `fk_dialup_channel_res_pool` FOREIGN KEY (`pool_id`) REFERENCES `dialup_channel_pools` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dialup_dispatch_settings`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `dialup_dispatch_settings` (
  `id` tinyint(3) unsigned NOT NULL,
  `parallel_enabled` tinyint(1) NOT NULL DEFAULT '0',
  `max_workers` tinyint(3) unsigned NOT NULL DEFAULT '1',
  `max_active_calls` smallint(5) unsigned NOT NULL DEFAULT '1',
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dialup_dispatch_settings_audit`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `dialup_dispatch_settings_audit` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `changed_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `admin_username` varchar(128) NOT NULL,
  `details` text NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_changed_at` (`changed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dialup_engine_action_log`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `dialup_engine_action_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `finished_at` timestamp NULL DEFAULT NULL,
  `admin_username` varchar(128) NOT NULL,
  `action` varchar(16) NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'pending',
  `details` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_created_at` (`created_at`),
  KEY `idx_admin_username` (`admin_username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dialup_group_settings`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `dialup_group_settings` (
  `group_id` int(10) unsigned NOT NULL,
  `enabled` tinyint(1) NOT NULL DEFAULT '0',
  `max_attempts_per_day` int(10) unsigned NOT NULL DEFAULT '2',
  `retry_at_end` tinyint(1) NOT NULL DEFAULT '1',
  `wrapup_seconds` int(10) unsigned NOT NULL DEFAULT '30',
  `updated_at` datetime DEFAULT NULL,
  `start_time` time NOT NULL DEFAULT '09:00:00',
  `end_time` time NOT NULL DEFAULT '17:30:00',
  `start_day` tinyint(3) unsigned NOT NULL DEFAULT '1',
  `end_day` tinyint(3) unsigned NOT NULL DEFAULT '5',
  PRIMARY KEY (`group_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dialup_import_files_v02`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `dialup_import_files_v02` (
  `source_file` varchar(190) NOT NULL,
  `checksum` char(64) NOT NULL,
  `group_id` int(10) unsigned NOT NULL,
  `list_date` date NOT NULL,
  `row_count` int(10) unsigned NOT NULL,
  `imported_at` datetime NOT NULL,
  PRIMARY KEY (`source_file`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dialup_job_action_log`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `dialup_job_action_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `job_id` bigint(20) unsigned NOT NULL,
  `queue_id` int(10) unsigned NOT NULL,
  `admin_username` varchar(128) NOT NULL,
  `action` varchar(16) NOT NULL,
  `old_status` varchar(16) NOT NULL,
  `new_status` varchar(16) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_job_id` (`job_id`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dialup_jobs`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `dialup_jobs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `source_file` varchar(190) NOT NULL,
  `group_id` int(10) unsigned NOT NULL,
  `event_id` varchar(64) NOT NULL,
  `phone` varchar(32) NOT NULL,
  `list_date` date NOT NULL,
  `status` enum('pending','reserved','calling','completed','failed','cancelled') NOT NULL DEFAULT 'pending',
  `attempts_today` int(10) unsigned NOT NULL DEFAULT '0',
  `attempts_total` int(10) unsigned NOT NULL DEFAULT '0',
  `last_attempt_at` datetime DEFAULT NULL,
  `next_attempt_at` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_source_file` (`source_file`),
  KEY `idx_group_status` (`group_id`,`status`,`next_attempt_at`),
  KEY `idx_event` (`event_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dialup_jobs_legacy_archive`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `dialup_jobs_legacy_archive` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `source_file` varchar(190) NOT NULL,
  `group_id` int(10) unsigned NOT NULL,
  `event_id` varchar(64) NOT NULL,
  `phone` varchar(32) NOT NULL,
  `list_date` date NOT NULL,
  `status` enum('pending','reserved','calling','completed','failed','cancelled') NOT NULL DEFAULT 'pending',
  `attempts_today` int(10) unsigned NOT NULL DEFAULT '0',
  `attempts_total` int(10) unsigned NOT NULL DEFAULT '0',
  `last_attempt_at` datetime DEFAULT NULL,
  `next_attempt_at` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_source_file` (`source_file`),
  KEY `idx_group_status` (`group_id`,`status`,`next_attempt_at`),
  KEY `idx_event` (`event_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dialup_managed_queue_audit`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `dialup_managed_queue_audit` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `queue_id` int(10) unsigned NOT NULL,
  `action` enum('add','remove') NOT NULL,
  `changed_by` varchar(100) NOT NULL,
  `changed_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_queue_id` (`queue_id`),
  KEY `idx_changed_at` (`changed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dialup_managed_queues`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `dialup_managed_queues` (
  `queue_id` int(10) unsigned NOT NULL,
  `is_managed` tinyint(1) NOT NULL DEFAULT '1',
  `added_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`queue_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dialup_operator_audit`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `dialup_operator_audit` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `queue_id` varchar(20) NOT NULL,
  `extension` varchar(20) NOT NULL,
  `old_enabled` tinyint(1) NOT NULL,
  `new_enabled` tinyint(1) NOT NULL,
  `changed_by` varchar(190) NOT NULL,
  `changed_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_operator` (`queue_id`,`extension`),
  KEY `idx_changed_at` (`changed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dialup_operator_settings`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `dialup_operator_settings` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `queue_id` varchar(20) NOT NULL,
  `extension` varchar(20) NOT NULL,
  `enabled` tinyint(1) NOT NULL DEFAULT '0',
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_queue_extension` (`queue_id`,`extension`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dialup_operator_state`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `dialup_operator_state` (
  `extension` varchar(20) NOT NULL,
  `state` enum('reserved','calling','wrapup') NOT NULL,
  `job_id` bigint(20) unsigned DEFAULT NULL,
  `queue_id` int(10) unsigned DEFAULT NULL,
  `reservation_token` varchar(64) DEFAULT NULL,
  `reserved_at` datetime DEFAULT NULL,
  `reservation_expires_at` datetime DEFAULT NULL,
  `call_id` varchar(100) DEFAULT NULL,
  `wrapup_until` datetime DEFAULT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`extension`),
  UNIQUE KEY `uq_reservation_token` (`reservation_token`),
  UNIQUE KEY `uq_active_job` (`job_id`),
  KEY `idx_job_id` (`job_id`),
  KEY `idx_state` (`state`),
  KEY `idx_wrapup_until` (`wrapup_until`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dialup_pending_completions`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `dialup_pending_completions` (
  `call_id` bigint(20) unsigned NOT NULL,
  `reservation_token` varchar(64) NOT NULL,
  `result` varchar(50) NOT NULL,
  `event_received_at` datetime NOT NULL,
  `applied_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`call_id`),
  KEY `idx_pending_applied` (`applied_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dialup_queue_audit`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `dialup_queue_audit` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `old_queue_id` int(10) unsigned NOT NULL,
  `new_queue_id` int(10) unsigned NOT NULL,
  `changed_by` varchar(100) NOT NULL,
  `changed_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_changed_at` (`changed_at`),
  KEY `idx_old_queue_id` (`old_queue_id`),
  KEY `idx_new_queue_id` (`new_queue_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dialup_queue_dispatch_settings`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `dialup_queue_dispatch_settings` (
  `queue_id` int(10) unsigned NOT NULL,
  `priority` tinyint(3) unsigned NOT NULL DEFAULT '50',
  `max_active_calls` smallint(5) unsigned NOT NULL DEFAULT '1',
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`queue_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dialup_queue_routing`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `dialup_queue_routing` (
  `queue_id` int(10) unsigned NOT NULL,
  `outbound_route_id` int(11) NOT NULL,
  `channel_pool_id` int(10) unsigned DEFAULT NULL,
  `max_concurrent_calls` int(10) unsigned NOT NULL DEFAULT '1',
  `routing_enabled` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`queue_id`),
  KEY `idx_route` (`outbound_route_id`),
  KEY `idx_pool` (`channel_pool_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dialup_queue_source_events`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `dialup_queue_source_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `queue_id` int(10) unsigned NOT NULL,
  `source_key` varchar(190) DEFAULT NULL,
  `action` varchar(32) NOT NULL,
  `result` varchar(32) NOT NULL,
  `error_code` varchar(64) DEFAULT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_queue_time` (`queue_id`,`created_at`),
  KEY `idx_source_key` (`source_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dialup_queue_sources`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `dialup_queue_sources` (
  `queue_id` int(10) unsigned NOT NULL,
  `enabled` tinyint(1) NOT NULL DEFAULT '0',
  `uri_ciphertext` text NOT NULL,
  `uri_display` varchar(255) NOT NULL,
  `update_period_seconds` int(10) unsigned NOT NULL DEFAULT '360',
  `delete_after_import` tinyint(1) NOT NULL DEFAULT '0',
  `last_checked_at` datetime DEFAULT NULL,
  `last_imported_at` datetime DEFAULT NULL,
  `last_deleted_at` datetime DEFAULT NULL,
  `last_error_code` varchar(64) DEFAULT NULL,
  `updated_by` varchar(128) DEFAULT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`queue_id`),
  KEY `idx_source_enabled` (`enabled`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dialup_user_queue_permissions`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `dialup_user_queue_permissions` (
  `username` varchar(190) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `queue_id` int(10) unsigned NOT NULL,
  `can_view_history` tinyint(1) NOT NULL DEFAULT '0',
  `can_manage_jobs` tinyint(1) NOT NULL DEFAULT '0',
  `can_add_number` tinyint(1) NOT NULL DEFAULT '0',
  `can_add_duplicate` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`username`,`queue_id`),
  KEY `idx_queue_id` (`queue_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dialup_user_queue_permissions_audit`
--

/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `dialup_user_queue_permissions_audit` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `admin_username` varchar(190) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `target_username` varchar(190) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `queue_id` int(10) unsigned NOT NULL,
  `old_view_history` tinyint(1) NOT NULL,
  `new_view_history` tinyint(1) NOT NULL,
  `old_manage_jobs` tinyint(1) NOT NULL,
  `new_manage_jobs` tinyint(1) NOT NULL,
  `old_add_number` tinyint(1) NOT NULL DEFAULT '0',
  `new_add_number` tinyint(1) NOT NULL DEFAULT '0',
  `old_add_duplicate` tinyint(1) NOT NULL DEFAULT '0',
  `new_add_duplicate` tinyint(1) NOT NULL DEFAULT '0',
  `changed_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_target_time` (`target_username`,`changed_at`),
  KEY `idx_queue_time` (`queue_id`,`changed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;


INSERT INTO dialup_dispatch_settings (id,parallel_enabled,max_workers,max_active_calls,updated_at) VALUES (1,0,1,1,NOW());
