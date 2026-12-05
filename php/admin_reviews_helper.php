<?php
declare(strict_types=1);
require_once __DIR__ . '/reviews_feedback_helper.php';

/** Stable source keys prevent a hotel review ID from selecting tourism feedback. */
function adminReviewTarget(string $source): array
{
    return match ($source) {
        'feedback' => ['feedback', 'feedback_id'],
        'hotel' => ['hotel_resort_reviews', 'review_id'],
        default => throw new InvalidArgumentException('Select a valid review source.'),
    };
}

function adminReviewSelection(array $values): array
{
    if (!$values || count($values) > 100) throw new InvalidArgumentException('Select between 1 and 100 reviews.');
    $groups = [];
    foreach ($values as $value) {
        if (!is_string($value) || !preg_match('/^(?:(feedback|hotel):)?([1-9]\d*)$/D', $value, $match)) throw new InvalidArgumentException('Select valid reviews.');
        $source = $match[1] ?: 'feedback';
        $id = filter_var($match[2], FILTER_VALIDATE_INT);
        if ($id === false) throw new InvalidArgumentException('Invalid review ID.');
        $groups[$source][$id] = $id;
    }
    return array_map('array_values', $groups);
}

function adminReviewBulkModerate(PDO $pdo, array $selection, string $status, int $adminId): int
{
    if (!in_array($status, ['published','hidden','flagged'], true)) throw new InvalidArgumentException('Select a valid visibility status.');
    $groups = adminReviewSelection($selection);
    $pdo->beginTransaction();
    try {
        $count = 0;
        foreach ($groups as $source => $ids) {
            [$table, $key] = adminReviewTarget($source);
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $pdo->prepare("UPDATE $table SET moderation_status=?,moderated_by=?,moderated_at=CURRENT_TIMESTAMP WHERE $key IN ($marks)");
            $stmt->execute([$status, $adminId, ...$ids]); $count += $stmt->rowCount();
        }
        $pdo->commit(); return $count;
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
}

function adminReviewSave(PDO $pdo, string $source, int $id, string $status, string $note, string $reply, int $adminId): void
{
    [$table, $key] = adminReviewTarget($source);
    if ($id < 1 || !in_array($status, ['published','hidden','flagged'], true)) throw new InvalidArgumentException('Select a valid review status.');
    $note = trim($note); $reply = trim($reply);
    if (mb_strlen($note) > 3000 || mb_strlen($reply) > 2000) throw new InvalidArgumentException('The note or reply is too long.');
    $stmt = $pdo->prepare("UPDATE $table SET moderation_status=?,admin_note=?,admin_reply=?,moderated_by=?,moderated_at=CURRENT_TIMESTAMP WHERE $key=?");
    $stmt->execute([$status, $note !== '' ? $note : null, $reply !== '' ? $reply : null, $adminId, $id]);
    if (!$stmt->rowCount()) {
        $check = $pdo->prepare("SELECT COUNT(*) FROM $table WHERE $key=?"); $check->execute([$id]);
        if (!(int)$check->fetchColumn()) throw new OutOfBoundsException('Review not found.');
    }
}

/** Normalized read-only union: replies/notes belong to their own source table. */
function adminReviewSourceSql(): string
{
    $type = reviewTypeSql('v');
    $tourism = "SELECT v.feedback_id, 'feedback' review_source, ($type) review_type, v.tourist_id,
        v.rating, v.comment, v.moderation_status, v.admin_reply, v.admin_note,
        v.moderated_by, v.moderated_at, v.created_at,
        COALESCE(tp.package_title,g.fullname,b.name,sp.service_name,CONCAT('Service #',NULLIF(v.service_id,0)),'Unavailable listing') item_name,
        NULL reviewer_name, NULL owner_reply, NULL hotel_booking_id, NULL room_name,
        NULL location_rating, NULL service_rating, NULL value_rating, NULL cleanliness_rating, NULL facilities_rating, NULL room_comfort_rating
        FROM feedback v
        LEFT JOIN tour_packages tp ON tp.package_id=COALESCE(v.package_id,IF(($type)='package',NULLIF(v.service_id,0),NULL))
        LEFT JOIN tour_guides g ON g.guide_id=COALESCE(v.tourguide_id,IF(($type)='tourguide',NULLIF(v.service_id,0),NULL))
        LEFT JOIN boats b ON b.boat_id=COALESCE(v.boat_id,IF(($type)='boat',NULLIF(v.service_id,0),NULL))
        LEFT JOIN service_prices sp ON sp.price_id=IF(($type)='service',NULLIF(v.service_id,0),NULL)
        WHERE ($type) IS NOT NULL";
    $hotel = "SELECT r.review_id feedback_id, 'hotel' review_source, 'hotel' review_type, r.tourist_id,
        r.rating, r.review_message comment, r.moderation_status, r.admin_reply, r.admin_note,
        r.moderated_by, r.moderated_at, r.created_at, COALESCE(h.name,'Unavailable property') item_name,
        r.reviewer_name, r.owner_reply, r.hotel_booking_id, COALESCE(room.room_name,hb.room_type) room_name,
        r.location_rating, r.service_rating, r.value_rating, r.cleanliness_rating, r.facilities_rating, r.room_comfort_rating
        FROM hotel_resort_reviews r
        LEFT JOIN hotel_resorts h ON h.hotel_resort_id=r.hotel_resort_id
        LEFT JOIN hotel_room_bookings hb ON hb.hotel_booking_id=r.hotel_booking_id AND hb.hotel_resort_id=r.hotel_resort_id
        LEFT JOIN hotel_rooms room ON room.hotel_room_id=hb.hotel_room_id AND room.hotel_resort_id=r.hotel_resort_id";
    // Existing hotel and tourism tables may use different utf8mb4 collations.
    $fields = ['feedback_id','review_source','review_type','tourist_id','rating','comment','moderation_status','admin_reply','admin_note','moderated_by','moderated_at','created_at','item_name','reviewer_name','owner_reply','hotel_booking_id','room_name','location_rating','service_rating','value_rating','cleanliness_rating','facilities_rating','room_comfort_rating'];
    $text = ['review_source','review_type','comment','moderation_status','admin_reply','admin_note','item_name','reviewer_name','owner_reply','room_name'];
    $projection = implode(',', array_map(static fn(string $field): string => in_array($field, $text, true)
        ? "CONVERT(c.$field USING utf8mb4) COLLATE utf8mb4_unicode_ci $field" : "c.$field", $fields));
    return "(SELECT $projection FROM ($tourism) c UNION ALL SELECT $projection FROM ($hotel) c)";
}
