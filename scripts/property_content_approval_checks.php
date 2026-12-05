<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../php/property_content_approval.php';
require_once __DIR__ . '/../php/notification_helper.php';
require_once __DIR__ . '/../payments/PaymentHelper.php';
if (!in_array(strtolower(PaymentHelper::env('DB_HOST')), ['localhost', '127.0.0.1', '::1'], true)) {
    throw new RuntimeException('Refusing a non-local database connection.');
}
require __DIR__ . '/../php/db_connection.php';
// Every created table is connection-private TEMPORARY and shadows application
// tables. The only metadata substitution below represents those temporary tables,
// which MySQL does not expose through information_schema.COLUMNS.
$checks = 0;
function approvalCheck(bool $ok, string $message): void {
    global $checks;
    if (!$ok) throw new RuntimeException($message);
    $checks++;
}
function approvalThrows(callable $call, string $message): void {
    $caught = false;
    try { $call(); } catch (Throwable $error) { $caught = true; }
    approvalCheck($caught, $message);
}
$pdo->exec("CREATE TEMPORARY TABLE hotel_resorts (
    hotel_resort_id INT PRIMARY KEY, name VARCHAR(100), image_path TEXT,
    description_text TEXT, amenities_json TEXT, rules_json TEXT,
    gallery_images_json TEXT, owner_content_json LONGTEXT,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");
$pdo->exec("CREATE TEMPORARY TABLE hotel_admin_accounts (
    hotel_admin_id INT PRIMARY KEY, hotel_resort_id INT, status VARCHAR(20)) ENGINE=InnoDB");
$pdo->exec('CREATE TEMPORARY TABLE admin_users (admin_id INT PRIMARY KEY) ENGINE=InnoDB');
$pdo->exec("CREATE TEMPORARY TABLE hotel_resort_reviews (
    review_id INT PRIMARY KEY, moderation_status VARCHAR(20),
    owner_reply TEXT, internal_note TEXT, responded_by INT) ENGINE=InnoDB");
$pdo->exec("INSERT INTO hotel_resort_reviews VALUES (1,'published','Owner response','Owner private note',11)");
$originalReview = $pdo->query('SELECT * FROM hotel_resort_reviews')->fetch(PDO::FETCH_ASSOC);
$pdo->exec('CREATE TEMPORARY TABLE audit_review_columns (COLUMN_NAME VARCHAR(64), TABLE_SCHEMA VARCHAR(64), TABLE_NAME VARCHAR(64))');
$migration = file_get_contents(__DIR__ . '/../docs/live_release_2026_12_05_migration.sql');
$migration = preg_replace('/^--.*$/m', '', $migration);
$statements = array_values(array_filter(array_map('trim', explode(';', $migration))));
for ($pass = 1; $pass <= 2; $pass++) {
    $pdo->exec('DELETE FROM audit_review_columns');
    $metadata = $pdo->prepare("INSERT INTO audit_review_columns VALUES (?,DATABASE(),'hotel_resort_reviews')");
    foreach ($pdo->query('SHOW COLUMNS FROM hotel_resort_reviews')->fetchAll(PDO::FETCH_ASSOC) as $column) {
        $metadata->execute([$column['Field']]);
    }
    foreach ($statements as $sql) {
        // Verification statements use permanent-table metadata; validate syntax
        // without using it as evidence about these temporary fixtures.
        if (preg_match('/^(SELECT|SHOW)\b/i', $sql)) {
            $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
            continue;
        }
        $sql = str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE IF NOT EXISTS', $sql);
        if (str_starts_with($sql, 'SET @itour_review_additions')) {
            $sql = str_replace('information_schema.COLUMNS', 'audit_review_columns', $sql);
        }
        $statement = $pdo->query($sql);
        if ($statement->columnCount()) $statement->fetchAll(PDO::FETCH_ASSOC);
        $statement->closeCursor();
    }
    $review = $pdo->query('SELECT * FROM hotel_resort_reviews')->fetch(PDO::FETCH_ASSOC);
    approvalCheck(array_intersect_key($review, $originalReview) === $originalReview, "Migration pass $pass preserves existing review data.");
    foreach (['admin_reply', 'admin_note', 'moderated_by', 'moderated_at'] as $field) {
        approvalCheck(array_key_exists($field, $review) && $review[$field] === null, "Migration pass $pass creates nullable $field.");
    }
    if ($pass === 1) {
        $pdo->exec("INSERT INTO app_notifications (recipient_role,recipient_id,event_key,event_type,booking_domain,booking_id,title,message,read_at)
            VALUES ('admin',1,REPEAT('x',64),'existing','tour',42,'Existing','Keep read state','2026-12-01 12:00:00')");
        $pdo->exec("INSERT INTO hotel_content_update_requests (hotel_resort_id,submitted_by,section_key,pending_key,changes_json)
            VALUES (99,99,'save_description','99:save_description','{}')");
    }
}
approvalCheck($pdo->query('SELECT read_at FROM app_notifications')->fetchColumn() === '2026-12-01 12:00:00', 'Rerun preserves notification read states.');
approvalCheck((int)$pdo->query('SELECT COUNT(*) FROM hotel_content_update_requests')->fetchColumn() === 1, 'Rerun preserves pending request history.');
$pdo->exec('INSERT INTO admin_users VALUES (1),(2)');
$pdo->exec("INSERT INTO hotel_admin_accounts VALUES (11,1,'active'),(22,2,'active'),(33,1,'inactive')");
$insertProperty = $pdo->prepare("INSERT INTO hotel_resorts (hotel_resort_id,name,image_path,description_text,amenities_json,rules_json,gallery_images_json,owner_content_json) VALUES (?,?,?,'Original','[]','[]','[]',?)");
$insertProperty->execute([1, 'Fixture resort', 'img/original.png', '{"tagline":"Original tagline","contact_phone":"Original phone"}']);
$insertProperty->execute([2, 'Other resort', 'img/other.png', '{}']);
$property = static function () use ($pdo): array {
    return $pdo->query('SELECT * FROM hotel_resorts WHERE hotel_resort_id=1')->fetch(PDO::FETCH_ASSOC);
};
$request = static function (int $id) use ($pdo): array {
    $stmt = $pdo->prepare('SELECT * FROM hotel_content_update_requests WHERE request_id=?');
    $stmt->execute([$id]); return $stmt->fetch(PDO::FETCH_ASSOC);
};
$before = $property(); $after = array_replace($before, ['description_text' => 'Approved description']);
$id = PropertyApprovalSubmit($pdo, 1, 11, 'save_description', $before, $after);
approvalCheck($property()['description_text'] === 'Original', 'Submission leaves public description unchanged.');
approvalCheck($request($id)['request_status'] === 'pending', 'Submission creates pending request.');
$notifications = $pdo->prepare("SELECT COUNT(*) FROM app_notifications WHERE booking_domain='property' AND booking_id=? AND event_type=?");
$notifications->execute([$id, 'property_update_pending']);
approvalCheck((int)$notifications->fetchColumn() === 2, 'Every administrator receives a pending notification.');
approvalThrows(fn() => PropertyApprovalSubmit($pdo, 1, 11, 'save_description', $before, $after), 'Duplicate pending section rejected.');
approvalThrows(fn() => PropertyApprovalSubmit($pdo, 1, 22, 'save_rules', $before, array_replace($before, ['rules_json' => '["Rule"]'])), 'Other property owner rejected.');
approvalThrows(fn() => PropertyApprovalSubmit($pdo, 1, 33, 'save_rules', $before, array_replace($before, ['rules_json' => '["Rule"]'])), 'Inactive owner rejected.');
$rulesId = PropertyApprovalSubmit($pdo, 1, 11, 'save_rules', $before, array_replace($before, ['rules_json' => '["Rule"]']));
PropertyApprovalReview($pdo, $id, 1, 'approved', 'Approved');
approvalCheck($property()['description_text'] === 'Approved description', 'Approval publishes requested description.');
approvalCheck($request($id)['pending_key'] === null && (int)$request($id)['reviewed_by'] === 1 && $request($id)['reviewed_at'] !== null, 'Approval releases pending key and records administrator/time.');
approvalCheck($request($rulesId)['request_status'] === 'pending' && $property()['rules_json'] === '[]', 'Approval preserves other pending section.');
$notifications->execute([$id, 'property_update_approved']);
approvalCheck((int)$notifications->fetchColumn() === 1, 'Submitting owner receives approval notification.');
approvalThrows(fn() => PropertyApprovalReview($pdo, $id, 1, 'approved', ''), 'Second decision rejected.');
approvalThrows(fn() => PropertyApprovalReview($pdo, $rulesId, 1, 'rejected', ''), 'Rejection requires a note.');
PropertyApprovalReview($pdo, $rulesId, 2, 'rejected', 'Please clarify the rule.');
approvalCheck($property()['rules_json'] === '[]' && $request($rulesId)['review_note'] === 'Please clarify the rule.', 'Rejection preserves listing and saves note.');
$notifications->execute([$rulesId, 'property_update_rejected']);
approvalCheck((int)$notifications->fetchColumn() === 1, 'Submitting owner receives rejection notification.');
$before = $property();
$owner = json_decode($before['owner_content_json'], true); $owner['tagline'] = 'Proposed tagline';
$taglineId = PropertyApprovalSubmit($pdo, 1, 11, 'save_property_info', $before, array_replace($before, ['owner_content_json' => json_encode($owner)]));
$owner['tagline'] = 'Original tagline'; $owner['contact_phone'] = 'New unrelated phone';
$pdo->prepare('UPDATE hotel_resorts SET owner_content_json=? WHERE hotel_resort_id=1')->execute([json_encode($owner)]);
PropertyApprovalReview($pdo, $taglineId, 1, 'approved', '');
$owner = json_decode($property()['owner_content_json'], true);
approvalCheck($owner['tagline'] === 'Proposed tagline' && $owner['contact_phone'] === 'New unrelated phone', 'Approval merges requested JSON fields without losing unrelated edits.');
$before = $property();
$staleId = PropertyApprovalSubmit($pdo, 1, 11, 'save_description', $before, array_replace($before, ['description_text' => 'Stale proposal']));
$pdo->exec("UPDATE hotel_resorts SET description_text='Changed elsewhere' WHERE hotel_resort_id=1");
approvalThrows(fn() => PropertyApprovalReview($pdo, $staleId, 1, 'approved', ''), 'Stale approval rejected.');
approvalCheck($request($staleId)['request_status'] === 'pending' && $property()['description_text'] === 'Changed elsewhere', 'Stale approval rolls back without publishing.');
$photoBefore = $property();
$photoId = PropertyApprovalSubmit($pdo, 1, 11, 'save_main_image', $photoBefore, array_replace($photoBefore, ['image_path' => 'uploads/hotel_contents/staged.webp']));
approvalCheck($property()['image_path'] === 'img/original.png', 'Staged photo path remains unpublished.');
$photoRequest = NotificationBooking($pdo, 'property', $photoId);
approvalCheck(NotificationCanAccess($photoRequest, 'property', 'hotel_admin', 11, 1), 'Submitting owner can open property notification.');
approvalCheck(!NotificationCanAccess($photoRequest, 'property', 'hotel_admin', 22, 2), 'Other owner cannot open property notification.');
approvalCheck(NotificationDestination($pdo, ['booking_domain'=>'property','booking_id'=>$photoId,'event_type'=>'property_update_pending'], $photoRequest, 'admin') === 'adhotelresorts.php?review_request=' . $photoId, 'Administrator notification opens exact request.');
approvalCheck(NotificationDestination($pdo, ['booking_domain'=>'property','booking_id'=>$photoId,'event_type'=>'property_update_approved'], $photoRequest, 'hotel_admin') === 'Hocontents.php?content_request=' . $photoId, 'Owner notification opens exact request.');
// A required-notification failure must roll back both decisions and submissions.
$pdo->exec('DROP TEMPORARY TABLE app_notifications');
$pdo->exec('CREATE TEMPORARY TABLE app_notifications (fixture_only INT) ENGINE=InnoDB');
approvalThrows(fn() => PropertyApprovalReview($pdo, $photoId, 1, 'approved', ''), 'Notification failure prevents partial approval.');
approvalCheck($property()['image_path'] === 'img/original.png' && $request($photoId)['request_status'] === 'pending', 'Failed approval preserves public photo and pending request.');
$countBefore = (int)$pdo->query('SELECT COUNT(*) FROM hotel_content_update_requests')->fetchColumn();
$before = $property();
approvalThrows(fn() => PropertyApprovalSubmit($pdo, 1, 11, 'save_highlights', $before, array_replace($before, ['owner_content_json'=>'{"highlights":["New"]}'])), 'Notification failure prevents partial submission.');
approvalCheck((int)$pdo->query('SELECT COUNT(*) FROM hotel_content_update_requests')->fetchColumn() === $countBefore, 'Failed submission leaves no orphan request.');
echo "PASS: $checks approval/migration checks; MySQL connection-private temporary tables only.\n";
