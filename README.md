# Famly CRM

A WordPress plugin for the start of a nursery's customer pipeline. It collects enquiries on the website, tracks them in the back end, and exports the ones you choose as a CSV in the format of [Famly](https://www.famly.co)'s child import template.

## How it works

1. **Enquiry.** A parent fills in the short form (`[fcrm_enquiry_form]`): child, contact details, start date, funded childcare, days wanted.
2. **Pipeline.** The enquiry appears under **Enquiries** in wp-admin. Staff move it through stages (New, Contacted, Visit booked, Waiting list, Place offered, Accepted, Lost) and add notes.
3. **Tour.** Straight after enquiring, or from a link staff email, the parent picks a free time (`[fcrm_tour_booking]`). Free times come from Google Calendar and the booking is added to it.
4. **Full details.** Staff email the parent a personal, single-use link to the full form (`[fcrm_registration_form]`), which collects the rest: health, doctor, both parents and the bill payer.
5. **Export.** Staff tick the enquiries they want and choose **Download Famly CSV**, then upload the file in Famly.

Room, bank details and Direct Debit are managed in Famly, so the plugin does not collect them. Their columns are in the CSV, empty, so the file still matches Famly's template.

## Setup

1. Install and activate the plugin.
2. Put `[fcrm_enquiry_form]`, `[fcrm_tour_booking]` and `[fcrm_registration_form]` each on its own page.
3. In **Enquiries > Settings**, choose the tour and registration pages.

## More than one nursery

List the nurseries in **Enquiries > Settings > Nurseries**, one per line as `short code | name | address`, and name the nursery in each form's shortcode: `[fcrm_enquiry_form site="deptford"]`. Each enquiry is tagged with its nursery. The back end has a Nursery column and filter, notification emails and calendar events name the nursery, and a nursery's address is used for its tours. Filter by nursery before exporting to get one Famly file per nursery.

## Tour booking and Google Calendar

The plugin reads when the chosen calendar is busy and adds tour events to it. It uses a Google service account, so nobody has to stay signed in.

1. In [Google Cloud Console](https://console.cloud.google.com/), create a project, enable the **Google Calendar API**, and create a **service account**. Under its Keys tab, add a JSON key and download it.
2. Give the service account access to the calendar, one of two ways:
   - **Share the calendar** with the service account's email address, with "Make changes to events". Google Workspace may block this for addresses outside the organisation; if so, use the next option or ask the Workspace admin to allow it.
   - **Domain-wide delegation** (Google Workspace). In the Admin console under Security > API controls > Domain-wide delegation, a Workspace admin adds the service account's client ID with these scopes: `https://www.googleapis.com/auth/calendar.events` and `https://www.googleapis.com/auth/calendar.freebusy`. Then put the calendar owner's email in the plugin's "Act as" setting.
3. In **Enquiries > Settings**: paste the JSON key, enter the calendar ID (for a person's main calendar, their email address), choose the tour page, save, and press **Test connection**.

Tour length is 15, 30 or 60 minutes. The days and hours in settings are outer limits; inside them a time is offered whenever the calendar is free. Several calendars can be listed: a time is then offered only when all are free, and tours go on the first.

The parent gets a confirmation email with a calendar file. Staff can cancel a tour from the enquiry, which removes it from the calendar.

## Updates

The plugin updates itself from this repository. Each site compares its version with the `Version:` header of `famly-crm.php` on `main`.

To release: bump `Version:` and `FCRM_VERSION` in `famly-crm.php`, then push to `main`. Sites pick it up within about 12 hours, or straight away with **Check for updates** (on the settings page and on the Plugins screen). Automatic installation can be switched off in settings.

If the repository is ever made private, add a read-only GitHub token in settings or define `FCRM_GITHUB_TOKEN` in `wp-config.php`.

## Data protection

Enquiries hold children's health details.

- Enquiry data is encrypted in the database. The key comes from the site's WordPress salts. **If the salts change, existing enquiries become unreadable**, so on a live site define a fixed key in `wp-config.php`: `define( 'FCRM_ENCRYPTION_KEY', 'a long random string' );`
- Only administrators can see enquiries. Use the `fcrm_capability` filter to change that.
- Notification emails never contain health details.
- Enquiries are included in WordPress's Export / Erase Personal Data tools, matched on parent 1's email.

## Styling

`assets/form.css` matches The Working Mums Club's existing forms and uses the fonts that site's theme loads. Override the CSS variables on `.fcrm` to re-skin it.

## Tests

`php tests/export-test.php` checks the export against Famly's template (`tests/famly-import-template.csv`).
