# Facebook page name setting

Added 19 November 2026 (Asia/Manila).

## Behavior

System Settings > About details > Map and social links now includes a required
Facebook page name field beside the existing Facebook page link. Saving the form
updates the Facebook contact label in the shared public footer. The name is entered
manually; changing the URL does not retrieve a name from Facebook.

The name is trimmed, limited to 160 characters, and escaped when displayed in the
form and footer. The default is `Mercedes Tourism`. Existing settings with a missing
or blank name use this default. Resetting system settings restores this default;
the settings export includes the name.

## Database impact

No schema migration, new table, or new column is required. The new
`office_facebook_name` key is stored in the existing JSON object in
`admin_system_settings.settings_json`, on the row with `settings_id = 1`.
The existing settings save process also updates `updated_by` and `updated_at`.
Existing saved settings continue to load without this key.

No database was changed as part of this code update. No manual SQL is needed on
Hostinger, and the local database must not be imported over the live database.

## Hostinger deployment

1. Deploy these files together, keeping their directory paths:
   - `admin/adsystemsettings.php`
   - `php/office_details_helper.php`
   - `footer.php`
2. Sign in as an administrator on the deployed website and open System Settings >
   About details > Map and social links.
3. Confirm the Facebook page link and set Facebook page name to `Mercedes Tourism`
   (or the current page name). Click Save changes. This writes the new JSON key
   through the normal settings workflow; no phpMyAdmin update is required.
4. Reload a public page and check that the footer shows the saved name and opens
   the configured Facebook link.

This change affects the Facebook contact label only. The office brand caption and
copyright wording are separate footer text.
