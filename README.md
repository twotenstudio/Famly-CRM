# Famly CRM

A WordPress plugin for the start of a nursery's customer pipeline. It collects enquiries on the website, tracks them in the back end, and exports the ones you choose as a CSV in the format of [Famly](https://www.famly.co)'s child import template.

## How it works

1. **Enquiry.** A parent fills in the short form (`[famly_enquiry_form]`): child, contact details, start date, funded childcare, days wanted.
2. **Pipeline.** The enquiry appears under **Enquiries** in wp-admin. Staff move it through stages (New, Contacted, Visit booked, Waiting list, Place offered, Accepted, Lost) and add notes.
3. **Full details.** Staff email the parent a personal, single-use link to the full form (`[famly_registration_form]`), which collects everything else in Famly's template: health, doctor, both parents, bill payer and bank details.
4. **Export.** Staff set the room, tick the enquiries they want, and choose **Download Famly CSV**. The file uploads straight into Famly.

## Setup

1. Install and activate the plugin.
2. Put `[famly_enquiry_form]` on the enquiry page and `[famly_registration_form]` on a separate page.
3. In **Enquiries > Settings**, choose the registration page and list the rooms exactly as they are spelled in Famly.

## Updates

The plugin updates itself from this repository. Each site compares its version with the `Version:` header of `famly-crm.php` on `main`.

To release: bump `Version:` and `FCRM_VERSION` in `famly-crm.php`, then push to `main`. Sites pick it up within about 12 hours, or straight away with **Check for updates** (on the settings page and on the Plugins screen). Automatic installation can be switched off in settings.

If the repository is ever made private, add a read-only GitHub token in settings or define `FCRM_GITHUB_TOKEN` in `wp-config.php`.

## Data protection

Enquiries hold children's health details and bank details.

- Enquiry data is encrypted in the database. The key comes from the site's WordPress salts. **If the salts change, existing enquiries become unreadable**, so on a live site define a fixed key in `wp-config.php`: `define( 'FCRM_ENCRYPTION_KEY', 'a long random string' );`
- Only administrators can see enquiries. Use the `fcrm_capability` filter to change that.
- Notification emails never contain health or bank details.
- Enquiries are included in WordPress's Export / Erase Personal Data tools, matched on parent 1's email.
- Bank details can be removed from the public form in settings.

## Styling

`assets/form.css` matches The Working Mums Club's existing forms and uses the fonts that site's theme loads. Override the CSS variables on `.fcrm` to re-skin it.

## Tests

`php tests/export-test.php` checks the export against Famly's template (`tests/famly-import-template.csv`).
