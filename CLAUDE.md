# Famly CRM: working notes

Hand-off notes for continuing this work in Claude Code. Written 11 December 2026 at the end of a long build session. Read this before changing anything.

## Read this first

- **Pushing to `main` deploys to the live site.** This plugin self-updates from `main`: each site compares its version with the `Version:` header in `famly-crm.php`. Bump the version and push, and the live client site installs it within about 12 hours (automatic updates are on by default). Do development on a branch. A staging site can follow a branch with `add_filter( 'fcrm_update_branch', fn() => 'your-branch' );`.
- **The plan is to merge this plugin into `twotenstudio/wp-famly`**, not to keep developing it separately. See "The merge" below. Nothing of the merge has been built.
- **The owner wants to plan before building.** Several decisions below are still open. Ask, don't assume.
- Both repos are public. Keep client secrets, tokens and personal email addresses out of commits.

## What this is

A WordPress plugin for a nursery client (The Working Mums Club, two nurseries: Deptford and Surrey Quays), built by TwoTen Studio. It covers the start of the customer pipeline:

1. **Enquiry form** on the website (`[fcrm_enquiry_form site="deptford"]`).
2. **Tour booking** against Google Calendar, inside the form, on a separate page (`[fcrm_tour_booking]`), or by a link staff send.
3. **Pipeline** in wp-admin: stages, notes, a nursery filter.
4. **Hand-off to Famly** (the nursery's management system) as a CSV in Famly's child import format.

Current version: 1.7.0.

## Code map

| File | What it does |
|---|---|
| `famly-crm.php` | Bootstrap, version, capability (`fcrm_capability` filter, default `manage_options`) |
| `includes/class-fcrm-fields.php` | Field schema. `template()` is all 64 columns of Famly's import file; `all()` drops the ones managed in Famly; `extras()` are enquiry-only questions; `enquiry_form()` defines the short form; `admin_fields()` is what staff see |
| `includes/class-fcrm-db.php` | Table `{prefix}fcrm_enquiries`. Enquiry data is one encrypted JSON blob plus plain index columns for the list |
| `includes/class-fcrm-crypto.php` | libsodium encryption. Key from `FCRM_ENCRYPTION_KEY`, else WordPress salts |
| `includes/class-fcrm-form.php` | Public forms, spam traps, personal link keys |
| `includes/class-fcrm-tours.php` | Free-time calculation, the week-strip chooser, booking, cancelling, tour emails |
| `includes/class-fcrm-google.php` | Google Calendar: "Sign in with Google" (OAuth) and a service account alternative |
| `includes/class-fcrm-email.php` | The shared HTML email design |
| `includes/class-fcrm-export.php` | Famly CSV |
| `includes/class-fcrm-admin.php`, `class-fcrm-list-table.php` | wp-admin screens and settings |
| `includes/class-fcrm-updater.php` | Self-update from this repo |
| `includes/class-fcrm-privacy.php` | WordPress export/erase personal data hooks |
| `tests/export-test.php` | Standalone check of the CSV against Famly's template: `php tests/export-test.php` |

## Decisions already made (and why)

- **Room, bank details and Direct Debit are not collected.** They are managed in Famly. Their CSV columns are exported empty so the header still matches. Famly marks Room as required in its template; whether its importer rejects an empty Room has not been tested.
- **The "second stage" is off by default** (`full_details` setting). That is the long registration form for health, doctor, second parent and bill payer details. The owner does not want it for now; the code is kept behind the setting.
- **Shortcodes are prefixed `fcrm_`.** They were originally `famly_*`, which overrode wp-famly's `[famly_enquiry_form]` on the live site and replaced its button with this plugin's form. Do not register any `famly_*` shortcode here.
- **Tour chooser is "option A", the week strip.** Chosen by the owner from three mocked-up options.
- **Calendar checks fail closed.** If any connected calendar cannot be read, no times are offered. Free/busy is cached for three minutes and re-checked live at the moment of booking.
- **Spam traps** are a honeypot (`fcrm_website`), a four-second minimum, and 10 submissions an hour per IP. A tripped honeypot shows a fake success and saves nothing. The `spam_off` setting disables all three for testing with form-filler tools.
- **Emails** all go through `FCRM_Email::send()`. Staff alerts never include health details.

## State of the live site (as last seen)

- This plugin is installed and active on the live site, on a test page only. The real "Book a tour" pages still use wp-famly's button.
- Spam traps are switched **off** there for testing and tours are set to "inside the enquiry form". Switch the traps back on before real use.
- Google sign-in has been connected with a real account and the connection saved. It is the only part of the Google work proven against real Google. "Test connection", a real booking and real email delivery have not been confirmed by me.
- The alert email address is still the developer's, not the nursery's.
- There is one test enquiry ("Test Claude-Check") that can be deleted.

## What has and hasn't been tested

Everything was tested on a throwaway WordPress (SQLite) in a sandbox, with Google's token and Calendar endpoints replaced by a stand-in, and mail captured to a file. That covered forms, booking, clashes, cancelling, OAuth connect and refresh, updates from GitHub, and the emails' content.

Not tested: MySQL-specific behaviour beyond one successful live submission; real Google free/busy and event creation; real email delivery and rendering in mail clients (Outlook especially); Famly accepting the CSV.

## The merge

`twotenstudio/wp-famly` ("Famly Enquiry Form", v1.4.0) is the plugin already live on the client site. Read its README first; it is thorough.

**What wp-famly has that this lacks:** a working Famly Public API connection (`inquiries.create`, site listing, token test), per-nursery settings (key, Famly site ID, token, the nursery's Famly form link, link mode vs API form mode), Cloudflare Turnstile, GTM events, and a poller that emails the nursery about new enquiries made in Famly.

**What this has that wp-famly lacks:** the pipeline, tour booking with Google Calendar, the week-strip chooser, and the designed emails.

**Recommended direction (not yet agreed):** use wp-famly as the base and port those four things into it, then retire this plugin. wp-famly's shortcode is on the live pages and its nursery settings and token are already filled in.

Differences to reconcile:

| | wp-famly | Famly CRM |
|---|---|---|
| Code style | Procedural, `famly_ef_` prefix | Classes, `FCRM_` prefix |
| Updates | GitHub Releases (needs a tagged release) | `Version:` header on `main` |
| Personal data | Wiped from WordPress once sent to Famly or emailed | Kept, encrypted, for the pipeline |
| Form submit | AJAX | Plain POST and redirect |
| Gender | Asked ("Legal gender"), sent as `FEMALE`/`MALE` | Not on the short form |

### Open questions for the owner

1. **Keeping personal details.** A pipeline needs them while an enquiry is being worked; wp-famly deletes them on purpose. Proposed: keep while in the pipeline, wipe after hand-off to Famly.
2. **When Famly hears about an enquiry:** on arrival (wp-famly's API mode does this) or only when the parent wants to sign up (the owner's described flow).
3. **Does the nursery have Famly's paid API add-on?** Deptford is on link mode, which suggests maybe not.
4. **Which Famly form is the "sign-up form"** staff should email to parents, and does it create a new record or attach to an existing child? Risk: pushing an enquiry through the API and also sending a form that creates an enquiry gives Famly the same child twice.

### The owner's intended flow

Enquiry and tour stay as built here. When a parent wants the place, staff press a button that emails the parent their Famly sign-up form for the parent portal, and Famly takes over. The owner asked whether the API can return a per-family link to Famly's form; nothing in the API docs seen so far shows one.

Famly API reference: https://docs.famly.co/ (GraphQL at `https://famlyapi.famly.co/v1/graphql`, header `X-Famly-Accesstoken`).

## Google Cloud setup (for staging)

The OAuth client lives in TwoTen's Google Cloud project, user type External, published ("In production") and unverified, so people signing in click through Google's warning once. Left in "Testing", sign-ins lapse after seven days.

A staging site needs its own redirect URI added to that OAuth client: the value shown under Enquiries > Settings > Google sign-in setup on the staging site.

## Working preferences seen in this session

- Plain language; the owner is a developer but wants answers short and direct.
- Show UI options before building them.
- Do not change the live site without being asked. Anything on public pages is sensitive: an earlier mistake here replaced a live page's content.
