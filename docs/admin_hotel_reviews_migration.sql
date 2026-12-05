-- Administrator hotel review management. Added 23 November 2026 (Asia/Manila).
-- HOSTINGER: Back up your live database, select it in phpMyAdmin, then run this
-- entire file BEFORE deploying the matching PHP files. Do not import localhost
-- data. No review/owner reply is deleted or changed by this additive migration.
-- Requires the existing hotel_resort_reviews table and its hotel review
-- management fields (moderation_status, owner_reply, internal_note, responded_by,
-- responded_at). Those are provided by the existing hotel reviews feature.
-- Adds separate administrator response/audit fields; owner data remains separate.
-- Repeatable on MySQL/MariaDB; avoids ADD COLUMN IF NOT EXISTS compatibility issues.
SET @review_additions = (
  SELECT CONCAT_WS(',',
    IF(SUM(COLUMN_NAME='admin_reply')=0,'ADD COLUMN admin_reply TEXT NULL',NULL),
    IF(SUM(COLUMN_NAME='admin_note')=0,'ADD COLUMN admin_note TEXT NULL',NULL),
    IF(SUM(COLUMN_NAME='moderated_by')=0,'ADD COLUMN moderated_by INT NULL',NULL),
    IF(SUM(COLUMN_NAME='moderated_at')=0,'ADD COLUMN moderated_at DATETIME NULL',NULL))
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='hotel_resort_reviews'
);
SET @review_migration = IF(@review_additions='', 'SELECT ''Administrator hotel review fields already exist'' AS result', CONCAT('ALTER TABLE hotel_resort_reviews ', @review_additions));
PREPARE review_migration_statement FROM @review_migration;
EXECUTE review_migration_statement;
DEALLOCATE PREPARE review_migration_statement;
SHOW COLUMNS FROM hotel_resort_reviews;

-- Deploy: admin/adreviewsfeedback.php, php/admin_reviews_helper.php,
-- php/reviews_feedback_helper.php, public/hotel_details.php,
-- php/hotel_review_filters.php and php/hotel_review_results.php.
-- No changes to the existing root adreviewsfeedback.php/hotel_details.php wrappers.
-- Verify: Category > Hotels & Resorts; search a property; Manage a hotel review;
-- hide/publish/flag; add an admin reply; verify the public property review updates.
-- Bulk actions support hotel and tourism selections together, even with equal IDs.
-- Admin replies display separately from property replies. Admin notes stay private.
-- Hotel owners retain their existing review page and property-scoped permissions.
-- Rollback: keep these columns and saved moderation data; do not drop fields or
-- restore an old database over newer reviews. Rolling back PHP does not undo
-- visibility changes already made by an administrator.
-- LOCAL RECORD (23 November 2026): applied twice to localhost db_itourmercedes.
-- Existing hotel review columns and feedback rows were compared with SHA-256
-- before/after and were unchanged. All 22 existing hotel reviews have NULL values
-- in the four new fields. No Hostinger database was accessed or changed.
