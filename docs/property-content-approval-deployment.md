# Property Content approval workflow

Implemented 19 November 2026 (Asia/Manila).

## Scope and behavior

Only changes submitted through `Hocontents.php` (Property Content) require review:
description, amenities, house rules, cover photo, gallery, contact information,
tagline, highlights, guest policies, location and accessibility information.
The existing page does not edit the property's registered name or type.
Room management, owner settings, profile changes and other pages keep their
existing save behavior.

Each editor now uses **Send Update Request**. The published listing remains
unchanged until an administrator approves. There may be one pending request per
property section; other sections may be submitted while one awaits review.
Requests capture the previous and proposed values for changed fields only.
Opening the content page no longer saves default descriptions or rules.

Every administrator receives a **Property Update Requested** inbox notification.
Clicking it opens the exact review modal in Hotels & Resorts. The property's
Actions menu also shows **Review (count)** while pending requests exist, in both
the initial directory and filtered results. The modal compares previous and
requested text, lists and photos.

Approval publishes only the proposed fields and records who reviewed the request
and when. Other pending sections and unrelated listing fields are preserved.
If a requested field changed since submission, approval stops; reject with a note
asking the owner to refresh and resubmit. A request can be decided only once.
Rejection requires a note of 1–2000 characters and leaves the listing unchanged.

The submitting owner receives an approval or rejection notification in the normal
hotel-panel inbox. Clicking it opens the exact request, including any rejection
note. The Property Content page also shows recent requests. Ownership and active
sessions are checked on reads and clicks; only administrators can decide requests,
and decisions require a CSRF token. Owners cannot read other properties' requests.

## Manual Hostinger database update

1. Back up the live database through Hostinger/phpMyAdmin.
2. Select the website's live database. Do not assume its name matches localhost.
3. Confirm the existing notification system is deployed: `app_notifications` must
   exist with the structure documented in
   `HOSTINGER_NOTIFICATION_DATABASE_UPDATE.sql`. This release relies on it.
4. Open `docs/property_content_approval_migration.sql` and run it in phpMyAdmin's
   SQL tab. It creates only `hotel_content_update_requests`; no existing table is
   altered and no existing property, booking or payment is updated.
5. Check the final `SHOW CREATE TABLE` output against the file. `IF NOT EXISTS`
   allows rerunning an already matching migration; it does not repair a table
   with a different definition. Do not empty an existing request table.
6. Deploy the application files listed below together after the SQL succeeds.

New table fields: request ID, property ID, submitting owner ID, editor section,
pending-section key, JSON changes, status, review note, reviewing administrator ID,
submission time and decision time. A unique nullable `pending_key` prevents
duplicate pending requests for the same section and is cleared on review so
history is retained. The table uses InnoDB/utf8mb4 and no foreign keys.

The existing `app_notifications` table receives new inbox rows using
`booking_domain='property'`; `booking_id` stores the **request ID** for this domain.
Its existing VARCHAR columns already support this; no ALTER TABLE is required.
Property notifications are explicitly resolved and authorized separately from
booking notifications. Do not run the old booking backfill again for this feature.

## Files to deploy

- `Hocontents.php`
- `admin/adhotelresorts.php` (keep the existing root `adhotelresorts.php` wrapper)
- `php/property_content_approval.php`
- `php/property_content_review.php`
- `php/notification_helper.php`
- `php/notification_inbox.php`
- `includes/components/property-content-review.php`
- `js/property-content-review.js`
- `styles/property-content-review.css`

Retain the site's existing upload directory permissions and upload protections.
Requested photos are stored in `uploads/hotel_contents` but are not referenced by
the public listing until approval. Staged/rejected and failed-submission uploads
are retained; no automatic media cleanup is included. Do not remove media that a
pending or approved request still references. Review access is authenticated;
uploaded media URLs themselves follow the existing public-media behavior.

## Verification after deployment

1. As a hotel owner, edit a description and send the update request. Check that
   the public listing still has its original description and the request is pending.
2. As an administrator, open the notification and review the before/requested
   values. Also check the property's Review action in the directory.
3. Approve: verify the public listing changes, the owner gets an approval notice,
   and Review disappears when the property has no other pending requests.
4. Submit a second edit and reject it with a note. Verify the public listing is
   unchanged and the owner notification opens that note.
5. Confirm room and system-settings saves still work as before.

## Local application record and checks

Applied the additive migration to localhost `db_itourmercedes` on 19 November 2026.
The new table was absent and is now present with 11 columns and zero request rows.
SHA-256 comparisons of ordered rows before and after confirmed unchanged data in
`hotel_resorts`, `hotel_rooms`, `hotel_room_bookings`, `admin_system_settings` and
`app_notifications`. No Hostinger database was accessed or modified.

Service checks passed on SQLite and connection-private MySQL temporary tables,
including submission without publication, section deduplication, approval,
rejection notes, stale-change protection, JSON merge behavior, staged photos,
ownership, notification destinations, read permissions and transaction rollback.
The review modal passed DOM fixture checks for decisions, notes, error handling
and owner access. Existing notification regression suites passed. Anonymous HTTP
access to both administrator and owner review endpoints returned 401. Browser
visual verification was unavailable in this session.

## Rollback

Keep the new table and its request/audit data. Do not drop it or overwrite the live
database with a local export. Avoid restoring the old immediate-save Property
Content page while requests are pending: it would bypass approval. Resolve pending
requests before an application rollback, or temporarily disable Property Content
submissions until the reviewed workflow is restored. Approved listing changes are
normal property data; do not restore older snapshots over newer edits blindly.
