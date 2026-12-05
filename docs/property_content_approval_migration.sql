-- Select the website database in phpMyAdmin before running this file.
-- Additive only; does not modify existing properties, rooms, settings or bookings.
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

-- Verify the resulting definition; IF NOT EXISTS does not repair an older table.
SHOW CREATE TABLE hotel_content_update_requests;
