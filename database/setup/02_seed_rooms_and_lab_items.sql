-- S.P.O.T.-IT seed data for a fresh install.
-- Run AFTER 01_create_all_databases.sql. Safe to re-run.
-- Rooms: the 8 rooms from database/schema/monitoring.sql + ROOM_1.
-- Registered items: rebuilt from the data/rois/*.json files exactly as auth/save_rois.php
-- would write them (registered_by is NULL because no admin existed yet).
-- Camera PASSWORD is deliberately blank: set it in Room Setup > Edit camera.
-- Only ONE enabled room may hold a camera IP: MLH305 is enabled, MLH301 disabled
-- (matches detection_mode.json). Swap them in Room Setup when you test MLH301.

USE `spotit_monitor_db`;

INSERT INTO `rooms` (`room_id`,`room_name`,`floor`,`room_type`,`camera_count`,`baseline_count`,`monitoring_status`,`is_active`,`is_enabled`,`camera_ip`,`camera_user`,`camera_pass`,`last_calibrated`) VALUES ('MLH306','Systems & Application Development Lab','3rd Floor MLH','Computer Lab',2,30,'active',1,1,NULL,NULL,NULL,NULL) ON DUPLICATE KEY UPDATE `room_id`=`room_id`;
INSERT INTO `rooms` (`room_id`,`room_name`,`floor`,`room_type`,`camera_count`,`baseline_count`,`monitoring_status`,`is_active`,`is_enabled`,`camera_ip`,`camera_user`,`camera_pass`,`last_calibrated`) VALUES ('MLH305','Logic and Algorithms Lab','3rd Floor MLH','Computer Lab',2,8,'active',1,1,'10.62.74.79','SpotItCamera',NULL,NOW()) ON DUPLICATE KEY UPDATE `room_id`=`room_id`;
INSERT INTO `rooms` (`room_id`,`room_name`,`floor`,`room_type`,`camera_count`,`baseline_count`,`monitoring_status`,`is_active`,`is_enabled`,`camera_ip`,`camera_user`,`camera_pass`,`last_calibrated`) VALUES ('MLH304','Engineering CAD Lab','3rd Floor MLH','Computer Lab',2,25,'active',1,1,NULL,NULL,NULL,NULL) ON DUPLICATE KEY UPDATE `room_id`=`room_id`;
INSERT INTO `rooms` (`room_id`,`room_name`,`floor`,`room_type`,`camera_count`,`baseline_count`,`monitoring_status`,`is_active`,`is_enabled`,`camera_ip`,`camera_user`,`camera_pass`,`last_calibrated`) VALUES ('MLH303','Advanced Programming Lab','3rd Floor MLH','Computer Lab',2,30,'active',1,1,NULL,NULL,NULL,NULL) ON DUPLICATE KEY UPDATE `room_id`=`room_id`;
INSERT INTO `rooms` (`room_id`,`room_name`,`floor`,`room_type`,`camera_count`,`baseline_count`,`monitoring_status`,`is_active`,`is_enabled`,`camera_ip`,`camera_user`,`camera_pass`,`last_calibrated`) VALUES ('MLH301','Embedded Systems and Robotics Lab','3rd Floor MLH','Electronics Lab',2,4,'active',1,0,'10.62.74.79','SpotItCamera',NULL,NOW()) ON DUPLICATE KEY UPDATE `room_id`=`room_id`;
INSERT INTO `rooms` (`room_id`,`room_name`,`floor`,`room_type`,`camera_count`,`baseline_count`,`monitoring_status`,`is_active`,`is_enabled`,`camera_ip`,`camera_user`,`camera_pass`,`last_calibrated`) VALUES ('MLH203','Computational Engineering Lab','2nd Floor MLH','Computer Lab',2,20,'active',1,1,NULL,NULL,NULL,NULL) ON DUPLICATE KEY UPDATE `room_id`=`room_id`;
INSERT INTO `rooms` (`room_id`,`room_name`,`floor`,`room_type`,`camera_count`,`baseline_count`,`monitoring_status`,`is_active`,`is_enabled`,`camera_ip`,`camera_user`,`camera_pass`,`last_calibrated`) VALUES ('MLH201','Structured / Data Center Lab','2nd Floor MLH','Computer Lab',2,22,'active',1,1,NULL,NULL,NULL,NULL) ON DUPLICATE KEY UPDATE `room_id`=`room_id`;
INSERT INTO `rooms` (`room_id`,`room_name`,`floor`,`room_type`,`camera_count`,`baseline_count`,`monitoring_status`,`is_active`,`is_enabled`,`camera_ip`,`camera_user`,`camera_pass`,`last_calibrated`) VALUES ('MLH401','Architectural CAD Lab','4th Floor MLH','Computer Lab',2,30,'inactive',1,1,NULL,NULL,NULL,NULL) ON DUPLICATE KEY UPDATE `room_id`=`room_id`;
INSERT INTO `rooms` (`room_id`,`room_name`,`floor`,`room_type`,`camera_count`,`baseline_count`,`monitoring_status`,`is_active`,`is_enabled`,`camera_ip`,`camera_user`,`camera_pass`,`last_calibrated`) VALUES ('ROOM_1','Room 1','1st Floor','Lab',1,0,'active',1,1,NULL,NULL,NULL,NULL) ON DUPLICATE KEY UPDATE `room_id`=`room_id`;

-- MLH301: 4 item(s) from data/rois/MLH301.json
DELETE FROM `registered_lab_items` WHERE `room_id` = 'MLH301';
INSERT INTO `registered_lab_items` (`room_id`,`item_name`,`roi_label`,`expected_count`,`tier`,`bounding_box`,`registered_by`,`registered_at`) VALUES ('MLH301','Powersupply Near','powersupply_near',1,'tier2','{"x":315,"y":531,"w":103,"h":110}',NULL,NOW());
INSERT INTO `registered_lab_items` (`room_id`,`item_name`,`roi_label`,`expected_count`,`tier`,`bounding_box`,`registered_by`,`registered_at`) VALUES ('MLH301','Oscilloscope Mid','oscilloscope_mid',1,'tier2','{"x":537,"y":314,"w":98,"h":72}',NULL,NOW());
INSERT INTO `registered_lab_items` (`room_id`,`item_name`,`roi_label`,`expected_count`,`tier`,`bounding_box`,`registered_by`,`registered_at`) VALUES ('MLH301','Powersupply Mid','powersupply_mid',1,'tier2','{"x":658,"y":270,"w":75,"h":66}',NULL,NOW());
INSERT INTO `registered_lab_items` (`room_id`,`item_name`,`roi_label`,`expected_count`,`tier`,`bounding_box`,`registered_by`,`registered_at`) VALUES ('MLH301','Oscilloscope Far','oscilloscope_far',1,'tier2','{"x":167,"y":149,"w":57,"h":44}',NULL,NOW());

-- MLH305: 8 item(s) from data/rois/MLH305.json
DELETE FROM `registered_lab_items` WHERE `room_id` = 'MLH305';
INSERT INTO `registered_lab_items` (`room_id`,`item_name`,`roi_label`,`expected_count`,`tier`,`bounding_box`,`registered_by`,`registered_at`) VALUES ('MLH305','Keyboard 1','keyboard_1',1,'tier1','{"x":655,"y":442,"w":149,"h":94}',NULL,NOW());
INSERT INTO `registered_lab_items` (`room_id`,`item_name`,`roi_label`,`expected_count`,`tier`,`bounding_box`,`registered_by`,`registered_at`) VALUES ('MLH305','Keyboard 2','keyboard_2',1,'tier1','{"x":813,"y":271,"w":84,"h":54}',NULL,NOW());
INSERT INTO `registered_lab_items` (`room_id`,`item_name`,`roi_label`,`expected_count`,`tier`,`bounding_box`,`registered_by`,`registered_at`) VALUES ('MLH305','Keyboard 3','keyboard_3',1,'tier1','{"x":620,"y":194,"w":77,"h":34}',NULL,NOW());
INSERT INTO `registered_lab_items` (`room_id`,`item_name`,`roi_label`,`expected_count`,`tier`,`bounding_box`,`registered_by`,`registered_at`) VALUES ('MLH305','Keyboard 4','keyboard_4',1,'tier1','{"x":480,"y":149,"w":66,"h":29}',NULL,NOW());
INSERT INTO `registered_lab_items` (`room_id`,`item_name`,`roi_label`,`expected_count`,`tier`,`bounding_box`,`registered_by`,`registered_at`) VALUES ('MLH305','Mouse 1','mouse_1',1,'tier1','{"x":822,"y":495,"w":43,"h":36}',NULL,NOW());
INSERT INTO `registered_lab_items` (`room_id`,`item_name`,`roi_label`,`expected_count`,`tier`,`bounding_box`,`registered_by`,`registered_at`) VALUES ('MLH305','Mouse 2','mouse_2',1,'tier1','{"x":901,"y":309,"w":25,"h":23}',NULL,NOW());
INSERT INTO `registered_lab_items` (`room_id`,`item_name`,`roi_label`,`expected_count`,`tier`,`bounding_box`,`registered_by`,`registered_at`) VALUES ('MLH305','Mouse 3','mouse_3',1,'tier1','{"x":700,"y":218,"w":26,"h":18}',NULL,NOW());
INSERT INTO `registered_lab_items` (`room_id`,`item_name`,`roi_label`,`expected_count`,`tier`,`bounding_box`,`registered_by`,`registered_at`) VALUES ('MLH305','Mouse 4','mouse_4',1,'tier1','{"x":548,"y":164,"w":17,"h":18}',NULL,NOW());

-- ROOM_1: 0 item(s) from data/rois/ROOM_1.json
DELETE FROM `registered_lab_items` WHERE `room_id` = 'ROOM_1';

