-- Release audit: 5 December 2026 (Asia/Manila).
-- Back up the LIVE database, select it in phpMyAdmin, then run this entire file
-- BEFORE deploying the matching application files. Do not import localhost data.
-- Scope: current working-tree changes relative to main commit 6cf3a17.
-- Prerequisites: the existing hotel/owner/booking/review tables from that release.
-- This is an incremental migration, not a replacement for older migrations.
-- CREATE IF NOT EXISTS preserves matching existing tables; it does not repair
-- incompatible definitions. Inspect the final SHOW CREATE TABLE output.
-- No INSERT/UPDATE/DELETE of existing properties, reviews, settings or bookings.
-- No old notification-history backfill is needed for property approval.

SELECT DATABASE() AS selected_database, VERSION() AS database_version;

-- 1. Shared inbox dependency. Keep booking_domain VARCHAR(10): 'property' fits.
-- Existing notification rows and read states are preserved.
CREATE TABLE IF NOT EXISTS app_notifications (
  notification_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  recipient_role VARCHAR(20) NOT NULL,
  recipient_id INT UNSIGNED NOT NULL,
  event_key CHAR(64) NOT NULL,
  event_type VARCHAR(50) NOT NULL,
  booking_domain VARCHAR(10) NOT NULL,
  booking_id INT UNSIGNED NOT NULL,
  title VARCHAR(100) NOT NULL,
  message VARCHAR(255) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  read_at DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (notification_id),
  UNIQUE KEY uq_notification_event (recipient_role, recipient_id, event_key),
  KEY idx_notification_inbox (recipient_role, recipient_id, read_at, notification_id),
  KEY idx_notification_history (recipient_role, recipient_id, created_at, notification_id),
  KEY idx_notification_record (booking_domain, booking_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Hotel Property Content: store proposals without publishing them.
-- The nullable unique key allows one pending request per property/section.
-- Approval/rejection clears pending_key and retains the request history.
CREATE TABLE IF NOT EXISTS hotel_content_update_requests (
  request_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  hotel_resort_id INT NOT NULL,
  submitted_by INT NOT NULL,
  section_key VARCHAR(50) NOT NULL,
  pending_key VARCHAR(100) NULL,
  changes_json LONGTEXT NOT NULL,
  request_status VARCHAR(20) NOT NULL DEFAULT 'pending',
  review_note TEXT NULL,
  reviewed_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  reviewed_at DATETIME NULL,
  PRIMARY KEY (request_id),
  UNIQUE KEY uq_hotel_content_pending (pending_key),
  KEY idx_hotel_content_property (hotel_resort_id, request_status, request_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Administrator hotel reviews: keep property replies/notes separate.
-- Guard each new column using information_schema for MySQL/MariaDB support.
-- Do not replace this with ADD COLUMN IF NOT EXISTS: MySQL 8.0 rejects that syntax.
SET @itour_review_additions = (
  SELECT CONCAT_WS(',',
    IF(COALESCE(SUM(COLUMN_NAME='admin_reply'),0)=0,'ADD COLUMN admin_reply TEXT NULL',NULL),
    IF(COALESCE(SUM(COLUMN_NAME='admin_note'),0)=0,'ADD COLUMN admin_note TEXT NULL',NULL),
    IF(COALESCE(SUM(COLUMN_NAME='moderated_by'),0)=0,'ADD COLUMN moderated_by INT NULL',NULL),
    IF(COALESCE(SUM(COLUMN_NAME='moderated_at'),0)=0,'ADD COLUMN moderated_at DATETIME NULL',NULL))
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='hotel_resort_reviews'
);
SET @itour_review_sql = IF(@itour_review_additions='',
  'SELECT ''Administrator hotel review fields already exist'' AS result',
  CONCAT('ALTER TABLE hotel_resort_reviews ', @itour_review_additions));
PREPARE itour_review_statement FROM @itour_review_sql;
EXECUTE itour_review_statement;
DEALLOCATE PREPARE itour_review_statement;

-- 4. Read-only verification. All four tables must use InnoDB so request,
-- published property and notification writes can roll back together.
SELECT TABLE_NAME, ENGINE
FROM information_schema.TABLES
WHERE TABLE_SCHEMA=DATABASE()
  AND TABLE_NAME IN ('hotel_resorts','hotel_resort_reviews',
                     'hotel_content_update_requests','app_notifications');
SHOW CREATE TABLE hotel_content_update_requests;
SHOW INDEX FROM hotel_content_update_requests;
SHOW CREATE TABLE app_notifications;
SHOW INDEX FROM app_notifications;
SHOW COLUMNS FROM hotel_resort_reviews
WHERE Field IN ('admin_reply','admin_note','moderated_by','moderated_at');

-- Existing baseline fields required by approval, hotel reviews and their joins.
-- EXPECT ZERO ROWS. Any row means an older prerequisite migration is missing;
-- stop deployment and inspect the live definition rather than guessing types.
SELECT required.table_name, required.column_name AS missing_baseline_column
FROM (
  SELECT 'hotel_resorts' AS table_name, 'hotel_resort_id' AS column_name
  UNION ALL SELECT 'hotel_resorts','image_path'
  UNION ALL SELECT 'hotel_resorts','amenities_json'
  UNION ALL SELECT 'hotel_resorts','description_text'
  UNION ALL SELECT 'hotel_resorts','rules_json'
  UNION ALL SELECT 'hotel_resorts','gallery_images_json'
  UNION ALL SELECT 'hotel_resorts','owner_content_json'
  UNION ALL SELECT 'hotel_resorts','updated_at'
  UNION ALL SELECT 'hotel_admin_accounts','hotel_admin_id'
  UNION ALL SELECT 'hotel_admin_accounts','hotel_resort_id'
  UNION ALL SELECT 'hotel_admin_accounts','status'
  UNION ALL SELECT 'admin_users','admin_id'
  UNION ALL SELECT 'hotel_resort_reviews','review_id'
  UNION ALL SELECT 'hotel_resort_reviews','hotel_resort_id'
  UNION ALL SELECT 'hotel_resort_reviews','hotel_booking_id'
  UNION ALL SELECT 'hotel_resort_reviews','tourist_id'
  UNION ALL SELECT 'hotel_resort_reviews','reviewer_name'
  UNION ALL SELECT 'hotel_resort_reviews','rating'
  UNION ALL SELECT 'hotel_resort_reviews','review_message'
  UNION ALL SELECT 'hotel_resort_reviews','created_at'
  UNION ALL SELECT 'hotel_resort_reviews','moderation_status'
  UNION ALL SELECT 'hotel_resort_reviews','owner_reply'
  UNION ALL SELECT 'hotel_resort_reviews','location_rating'
  UNION ALL SELECT 'hotel_resort_reviews','service_rating'
  UNION ALL SELECT 'hotel_resort_reviews','value_rating'
  UNION ALL SELECT 'hotel_resort_reviews','cleanliness_rating'
  UNION ALL SELECT 'hotel_resort_reviews','facilities_rating'
  UNION ALL SELECT 'hotel_resort_reviews','room_comfort_rating'
  UNION ALL SELECT 'hotel_room_bookings','hotel_booking_id'
  UNION ALL SELECT 'hotel_room_bookings','hotel_resort_id'
  UNION ALL SELECT 'hotel_room_bookings','hotel_room_id'
  UNION ALL SELECT 'hotel_room_bookings','room_type'
  UNION ALL SELECT 'hotel_rooms','hotel_room_id'
  UNION ALL SELECT 'hotel_rooms','hotel_resort_id'
  UNION ALL SELECT 'hotel_rooms','room_name'
) required
LEFT JOIN information_schema.COLUMNS actual
  ON actual.TABLE_SCHEMA=DATABASE()
 AND actual.TABLE_NAME=required.table_name
 AND actual.COLUMN_NAME=required.column_name
WHERE actual.COLUMN_NAME IS NULL;

-- No additional schema changes for office_facebook_name: it is a JSON setting.
-- Commit/deploy the new helper, endpoint, component, JS and CSS files too.
-- In particular notification_helper.php now REQUIRES property_content_approval.php.
-- Deployment and rollback behavior: docs/property-content-approval-deployment.md.
