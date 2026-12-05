<?php
declare(strict_types=1);

function PropertyApprovalAvailable(PDO $pdo): bool
{
    try {
        $pdo->query('SELECT request_id, pending_key, changes_json, request_status FROM hotel_content_update_requests LIMIT 0');
        return true;
    } catch (Throwable $error) { return false; }
}

function PropertyApprovalFields(): array
{
    return [
        'image_path' => 'Cover image', 'description_text' => 'Description',
        'amenities_json' => 'Amenities', 'rules_json' => 'House rules', 'gallery_images_json' => 'Gallery images',
        'owner.tagline' => 'Tagline', 'owner.contact_phone' => 'Contact phone', 'owner.contact_email' => 'Contact email',
        'owner.website_url' => 'Website', 'owner.facebook_url' => 'Facebook page', 'owner.address' => 'Address',
        'owner.checkin_time' => 'Check-in time', 'owner.checkout_time' => 'Check-out time',
        'owner.minimum_stay' => 'Minimum stay', 'owner.cancellation_policy' => 'Cancellation policy',
        'owner.child_policy' => 'Child policy', 'owner.pet_policy' => 'Pet policy', 'owner.highlights' => 'Highlights',
        'owner.transport_info' => 'Transport information', 'owner.parking_info' => 'Parking information',
        'owner.accessibility_info' => 'Accessibility information', 'owner.nearby_attractions' => 'Nearby attractions',
    ];
}

function PropertyApprovalSections(): array
{
    return [
        'save_description' => ['description_text'], 'save_facilities' => ['amenities_json'],
        'save_rules' => ['rules_json'], 'save_main_image' => ['image_path'], 'save_gallery' => ['gallery_images_json'],
        'save_property_info' => ['owner.tagline', 'owner.contact_phone', 'owner.contact_email', 'owner.website_url', 'owner.facebook_url', 'owner.address'],
        'save_guest_policies' => ['owner.checkin_time', 'owner.checkout_time', 'owner.minimum_stay', 'owner.cancellation_policy', 'owner.child_policy', 'owner.pet_policy'],
        'save_highlights' => ['owner.highlights'],
        'save_location_info' => ['owner.transport_info', 'owner.parking_info', 'owner.accessibility_info', 'owner.nearby_attractions'],
    ];
}

function PropertyApprovalValue(array $property, string $field): mixed
{
    if (str_starts_with($field, 'owner.')) {
        $owner = json_decode((string)($property['owner_content_json'] ?? '{}'), true);
        return is_array($owner) ? ($owner[substr($field, 6)] ?? null) : null;
    }
    if (str_ends_with($field, '_json')) return json_decode((string)($property[$field] ?? '[]'), true) ?: [];
    return (string)($property[$field] ?? '');
}

function PropertyApprovalChanges(array $before, array $after, string $section): array
{
    if (!isset(PropertyApprovalSections()[$section])) throw new InvalidArgumentException('Invalid content section.');
    $changes = [];
    foreach (PropertyApprovalSections()[$section] as $field) {
        $old = PropertyApprovalValue($before, $field);
        $new = PropertyApprovalValue($after, $field);
        if ($old !== $new) $changes[$field] = ['before' => $old, 'after' => $new];
    }
    return $changes;
}

function PropertyApprovalLock(PDO $pdo): string
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
}

/** Notifications share the existing inbox, using a distinct domain and request ID. */
function PropertyApprovalNotify(PDO $pdo, int $requestId, int $ownerId, string $status): void
{
    if ($status === 'pending') {
        $ids = $pdo->query('SELECT admin_id FROM admin_users')->fetchAll(PDO::FETCH_COLUMN);
        $role = 'admin'; $title = 'Property Update Requested';
        $message = 'A hotel or resort has requested property content changes. Review the proposed update.';
    } else {
        $ids = [$ownerId]; $role = 'hotel_admin';
        $title = $status === 'approved' ? 'Property Update Approved' : 'Property Update Rejected';
        $message = $status === 'approved' ? 'Your property update was approved and published.' : 'Your property update was rejected. Open to read the administrator note.';
    }
    $stmt = $pdo->prepare('INSERT INTO app_notifications (recipient_role,recipient_id,event_key,event_type,booking_domain,booking_id,title,message) VALUES (?,?,?,?,?,?,?,?)');
    foreach ($ids as $id) {
        $stmt->execute([$role, (int)$id, hash('sha256', "property|$requestId|$status"), 'property_update_' . $status, 'property', $requestId, $title, $message]);
    }
}

function PropertyApprovalSubmit(PDO $pdo, int $propertyId, int $ownerId, string $section, array $before, array $after): int
{
    if (!PropertyApprovalAvailable($pdo)) throw new RuntimeException('Property update requests are not available yet. Please contact the administrator.');
    $changes = PropertyApprovalChanges($before, $after, $section);
    if (!$changes) throw new InvalidArgumentException('There are no changes to submit.');
    $pdo->beginTransaction();
    try {
        // Lock the property to serialize requests and approval with current listing data.
        $stmt = $pdo->prepare('SELECT * FROM hotel_resorts WHERE hotel_resort_id=?' . PropertyApprovalLock($pdo));
        $stmt->execute([$propertyId]); $current = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$current) throw new RuntimeException('This property is unavailable.');
        $owner = $pdo->prepare("SELECT hotel_admin_id FROM hotel_admin_accounts WHERE hotel_admin_id=? AND hotel_resort_id=? AND LOWER(status)='active'");
        $owner->execute([$ownerId, $propertyId]);
        if (!$owner->fetchColumn()) throw new RuntimeException('You no longer have access to this property.');
        foreach ($changes as $field => $change) {
            if (PropertyApprovalValue($current, $field) !== $change['before']) throw new RuntimeException('The property changed while you were editing. Reload and try again.');
        }
        $pendingKey = "$propertyId:$section";
        $pending = $pdo->prepare('SELECT request_id FROM hotel_content_update_requests WHERE pending_key=?');
        $pending->execute([$pendingKey]);
        if ($pending->fetchColumn()) throw new InvalidArgumentException('This section already has an update awaiting review. Please wait for the decision before submitting another.');
        $insert = $pdo->prepare('INSERT INTO hotel_content_update_requests (hotel_resort_id,submitted_by,section_key,pending_key,changes_json) VALUES (?,?,?,?,?)');
        $insert->execute([$propertyId, $ownerId, $section, $pendingKey, json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
        $id = (int)$pdo->lastInsertId();
        PropertyApprovalNotify($pdo, $id, $ownerId, 'pending');
        $pdo->commit(); return $id;
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
}

function PropertyApprovalReview(PDO $pdo, int $requestId, int $adminId, string $decision, string $note): void
{
    if (!in_array($decision, ['approved', 'rejected'], true)) throw new InvalidArgumentException('Select an approval decision.');
    $note = trim($note);
    if (mb_strlen($note) > 2000 || ($decision === 'rejected' && $note === '')) throw new InvalidArgumentException('A rejection note is required and must not exceed 2000 characters.');
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT * FROM hotel_content_update_requests WHERE request_id=?' . PropertyApprovalLock($pdo));
        $stmt->execute([$requestId]); $request = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$request || $request['request_status'] !== 'pending') throw new RuntimeException('This request has already been reviewed or is unavailable.');
        $stmt = $pdo->prepare('SELECT * FROM hotel_resorts WHERE hotel_resort_id=?' . PropertyApprovalLock($pdo));
        $stmt->execute([(int)$request['hotel_resort_id']]); $property = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$property) throw new RuntimeException('This property is unavailable.');
        if ($decision === 'approved') {
            $changes = json_decode($request['changes_json'], true, 512, JSON_THROW_ON_ERROR);
            $allowed = PropertyApprovalSections()[$request['section_key']] ?? [];
            if (!$changes) throw new RuntimeException('This request contains no changes.');
            $owner = json_decode((string)($property['owner_content_json'] ?? '{}'), true) ?: [];
            $columns = []; $values = []; $ownerChanged = false;
            foreach ($changes as $field => $change) {
                if (!in_array($field, $allowed, true)) throw new RuntimeException('Invalid request field.');
                if (PropertyApprovalValue($property, $field) !== $change['before']) throw new RuntimeException('A requested field has changed since submission. Reject this request with a note asking the owner to resubmit.');
                if (str_starts_with($field, 'owner.')) { $owner[substr($field, 6)] = $change['after']; $ownerChanged = true; }
                else {
                    $columns[] = "$field=?";
                    $values[] = str_ends_with($field, '_json') ? json_encode($change['after'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : $change['after'];
                }
            }
            if ($ownerChanged) { $columns[] = 'owner_content_json=?'; $values[] = json_encode($owner, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR); }
            $values[] = (int)$request['hotel_resort_id'];
            $update = $pdo->prepare('UPDATE hotel_resorts SET ' . implode(',', $columns) . ', updated_at=CURRENT_TIMESTAMP WHERE hotel_resort_id=?');
            $update->execute($values);
        }
        $update = $pdo->prepare('UPDATE hotel_content_update_requests SET request_status=?,review_note=?,reviewed_by=?,reviewed_at=CURRENT_TIMESTAMP,pending_key=NULL WHERE request_id=? AND request_status=\'pending\'');
        $update->execute([$decision, $note, $adminId, $requestId]);
        PropertyApprovalNotify($pdo, $requestId, (int)$request['submitted_by'], $decision);
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
}
