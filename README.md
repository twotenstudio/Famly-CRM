# Famly CRM

A WordPress plugin for the start of a nursery's customer pipeline. It collects enquiries on the website, tracks them in the back end, and exports the ones you choose as a CSV in the format of [Famly](https://www.famly.co)'s child import template.

## How it works

1. **Enquiry.** A parent fills in the short form (`[fcrm_enquiry_form]`): child, contact details, start date, funded childcare, days wanted.
2. **Tour.** Inside that form, straight after it, or from a link staff email, the parent picks a free time. Free times come from Google Calendar and the booking is added to it.
3. **Pipeline.** The enquiry appears under **Enquiries** in wp-admin. Staff move it through stages (New, Contacted, Visit booked, Waiting list, Place offered, Accepted, Lost) and add notes.
4. **Hand-off to Famly.** Staff tick the enquiries they want and choose **Download Famly CSV**, then upload the file in Famly. Famly collects everything else from there.

The CSV always has every column of Famly's import template so the file matches; columns the plugin does not collect are left empty. Room, bank details and Direct Debit are never collected here.

### Optional second stage

**Enquiries > Settings > Second stage** switches on a longer form (`[fcrm_registration_form]`) for health, doctor, second parent and bill payer details, sent to a parent as a personal single-use link. It is off by default; while off, the back end shows only what the enquiry form asks for.

## Setup

1. Install and activate the plugin.
2. Put `[fcrm_enquiry_form]` on the enquiry page and `[fcrm_tour_booking]` on a separate page.
3. In **Enquiries > Settings**, choose the tour page and connect Google Calendar.

## More than one nursery

List the nurseries in **Enquiries > Settings > Nurseries**, one per line as `short code | name | address`, and name the nursery in each form's shortcode: `[fcrm_enquiry_form site="deptford"]`. Each enquiry is tagged with its nursery. The back end has a Nursery column and filter, notification emails and calendar events name the nursery, and a nursery's address is used for its tours. Filter by nursery before exporting to get one Famly file per nursery.

## Tour booking and Google Calendar

The plugin reads when the connected calendars are busy and adds tour events to one of them. A time is offered only when every connected calendar is free.

### Sign in with Google (recommended)

Each calendar owner signs in once. You need an OAuth client from a Google Cloud project:

1. In [Google Cloud Console](https://console.cloud.google.com/), create a project and enable the **Google Calendar API**.
2. Under **Google Auth Platform** (OAuth consent screen), set the audience to **External** and add the scopes `.../auth/calendar.events` and `.../auth/calendar.freebusy`. Then **publish the app** (status "In production"). Left in "Testing", every sign-in lapses after seven days.
3. Create an **OAuth client ID** of type **Web application**. Under "Authorised redirect URIs" add the Redirect URI shown in **Enquiries > Settings > Google sign-in setup**.
4. Paste the client ID and secret into those settings and save.
5. Press **Sign in with Google** to connect your own calendar, or **Get a link to send to someone** for a calendar owner who has no login on the site. The link works once and expires after seven days.

Until Google has verified the app, people signing in see an "unverified app" warning and click through it once (Advanced > Go to ...). They must tick both calendar permissions. If their Google Workspace blocks unverified apps, their admin has to allow this one.

If someone later withdraws access, tours stop being offered until they sign in again; the plugin emails the alert address and shows a warning in wp-admin.

### Service account (alternative)

1. In the same Cloud project, create a **service account** and download a JSON key.
2. Either share each calendar with the service account's email address ("Make changes to events"), or have a Workspace admin grant it domain-wide delegation for `https://www.googleapis.com/auth/calendar.events` and `https://www.googleapis.com/auth/calendar.freebusy` and fill in "Act as".
3. Paste the key and list the calendar IDs in settings.

### Tour settings

Tours can be offered in three ways (**Offer tours** in settings): inside the enquiry form, where picking a time is optional; on the tour page straight after the enquiry is sent; or only by a link staff send.

Tour length is 15, 30 or 60 minutes. The days and hours in settings are outer limits; inside them a time is offered whenever the calendars are free. With more than one calendar connected, choose which one tours are added to.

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

## Emails

All emails share one design: the logo on a coloured band, a heading, a panel of key details and a button where there is something to do. A plain-text version is sent alongside. **Enquiries > Settings > Emails** sets the logo (the site's own logo by default) and the colour behind it, and has a preview and a "send me a test" button. Colours can also be changed with the `fcrm_email_colours` filter.

## Testing with form-filler tools

The public forms have three spam traps: a hidden field, a four-second minimum before sending, and a limit of 10 submissions an hour per visitor. Form-filler tools trip them, and a tripped hidden field looks like a success but saves nothing. **Enquiries > Settings > Spam protection** switches the traps off for testing; wp-admin shows a warning while they are off.

## Styling

`assets/form.css` matches The Working Mums Club's existing forms and uses the fonts that site's theme loads. Override the CSS variables on `.fcrm` to re-skin it.

## Tests

`php tests/export-test.php` checks the export against Famly's template (`tests/famly-import-template.csv`).
