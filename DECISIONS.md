# Decisions

Choices made where SPEC.md was open or where the local setup forced a choice (SPEC section 3: "make a sensible choice and record it"). Newest milestone last.

## Milestone 0: Foundation

### Local environment

| # | Decision | Why |
| --- | --- | --- |
| 0.1 | ~~The project lives in `C:\projects\vetrecords`, outside `C:\xampp\htdocs`.~~ Superseded by 0.50. | SPEC 2.1: Apache must never serve the project root (it would expose `.env`). Served with `php artisan serve`. |
| 0.2 | PHP 8.4 was installed separately (winget `PHP.PHP.NTS.8.4`) and Composer in `C:\tools\composer`; XAMPP's own PHP 8.2 was left untouched. | The installed XAMPP ships PHP 8.2, below Laravel 13's minimum. Replacing XAMPP would have put the other databases on this machine at risk. |
| 0.3 | Local database is XAMPP's **MariaDB 10.4**, not 10.11. | That is what this XAMPP ships. Everything used works on 10.4 and on MySQL 8 (production). CI tests against MySQL 8. |
| 0.4 | XAMPP's `mysql.db` and `mysql.proxies_priv` system tables had corrupt pages. They were backed up to `C:\projects\db-backup` and repaired with `REPAIR TABLE`. The repair dropped 3 unreadable default rows; the phpMyAdmin `pma` grant was restored, the anonymous `test` database grants were not. | Needed before any user could be created. Backup kept in case anything else depended on them. |
| 0.5 | `log_bin_trust_function_creators=ON` on the local server (and in CI). | Needed to create triggers when binary logging is on. Hosts that refuse triggers set `ACCESS_LOG_TRIGGERS=false` (see 0.19). |
| 0.6 | Tests use the `mysql` driver against `vetrecords_test` on MariaDB locally and MySQL 8 in CI. | SPEC 2: never SQLite. Same database features as production. |

### Schema

| # | Decision | Why |
| --- | --- | --- |
| 0.7 | All migrations for every SPEC 5 entity are in Milestone 0, grouped by area in six files dated 2026-12-17. | SPEC 10 Milestone 0. Later milestones add behaviour, and new migrations only where a feature needs a column the spec did not list. |
| 0.8 | Primary keys are ULIDs (`char(26)`), including `users`. | Spec allows UUIDs or ULIDs; ULIDs sort by time, which helps the access log and indexes. |
| 0.9 | Status and type fields are `varchar` columns holding enum names, with PHP backed enums in `app/Enums`. No database `ENUM` type. | Adding a value later needs no ALTER TABLE; same behaviour on MariaDB and MySQL. |
| 0.10 | Required event times (`recorded_at`, `received_at`) are `DATETIME`, not `TIMESTAMP`. | MariaDB 10.4 refuses a NOT NULL `TIMESTAMP` without a default; `DATETIME` also avoids the 2038 limit. |
| 0.11 | Money is stored as integer centavos (`bigint`). Settings screens convert pesos to centavos. | SPEC 5. |
| 0.12 | "Archive" uses Laravel soft deletes with an `archived_at` column (trait `Archivable`). | SPEC 5: nothing clinical or financial is hard-deleted. |
| 0.13 | `booking_requests` has a `branch_id`. | Requests need to land on the right branch's calendar once there is more than one. |
| 0.14 | Invoice numbers come from an `invoice_sequences` table (one row per branch and year), locked with `SELECT … FOR UPDATE` when used. | Gap-free numbers per branch per year even with two cashiers at once (Milestone 6). |
| 0.15 | `clinic_settings` stores `sms_api_key` encrypted with the app key and hidden from arrays/JSON. | The key is set in Settings (SPEC 6.4) and must not leak into logs or exports. |

### Access log

| # | Decision | Why |
| --- | --- | --- |
| 0.16 | Each access log row stores `previous_hash` and `row_hash` (SHA-256 over a canonical JSON of the row). A single-row table `access_log_heads` is locked for each write, so rows are numbered (`seq`) and chained one at a time even under concurrent requests. | SPEC 5/6.8 hash chain. The head row also lets the verifier detect rows removed from the end. |
| 0.17 | `php artisan accesslog:verify` checks the whole chain and runs nightly at 02:30. Failures exit non-zero (visible in the scheduler log). Alerting the admin by email comes with the Milestone 4 notification work. | Tampering is detected even if triggers are missing. |
| 0.18 | BEFORE UPDATE and BEFORE DELETE triggers that raise SQLSTATE 45000 are created on `access_logs`, **and also on `visit_addenda` and `controlled_drug_logs`**. The models also refuse updates and deletes (`AppendOnly`). | SPEC calls all three append-only; one mechanism for all. |
| 0.19 | `ACCESS_LOG_TRIGGERS=false` skips trigger creation for hosts that refuse it. | Some shared hosts forbid triggers; the hash chain still detects changes there. |
| 0.20 | Sign-in events are logged: `LOGIN`, `LOGIN_FAILED` (with reason, and the account id when the email exists), `LOGOUT`. Failed sign-ins for unknown emails are logged without storing the typed email. | Security monitoring without recording personal data that isn't a staff account. |

### Sign-in and accounts

| # | Decision | Why |
| --- | --- | --- |
| 0.21 | Laravel 13 Livewire starter kit, with **public registration and passkeys removed**, and the self-service "delete account" removed. | Staff accounts are created by the admin only (SPEC 4). Deleting your own account would break the audit trail. Passkeys can be added later if wanted. |
| 0.22 | Accounts lock for 15 minutes after 5 wrong passwords in a row (counter resets on success and on lock). Fortify's per-minute throttle stays on as well. | SPEC 7.2. The lock is per account, the throttle per email and IP. |
| 0.23 | The "account locked" message is shown only once the right account is involved; unknown emails get the same generic error as a wrong password, and a dummy hash check keeps timing similar. | Does not reveal which emails have accounts. |
| 0.24 | Admins must set up two-step login (authenticator app, Fortify TOTP) before they can use anything except their security page and sign-out, and cannot turn it off. Vets and front desk may turn it on. | SPEC 7.2 requires 2FA for ADMIN. |
| 0.25 | New staff accounts and password resets get a random temporary password shown once to the admin on screen; the user must choose a new one at first sign-in. Admin-created accounts count as email-verified. | No email needed to onboard staff (clinic may not have mail set up yet); nothing secret is stored or emailed. |
| 0.26 | Inactivity timeout is enforced on the server from `clinic_settings.session_timeout_minutes` (default 15, allowed 5–480) by tracking the last request time in the session. Sessions are stored in the database and encrypted. | SPEC 7.2. |
| 0.27 | `OWNER` accounts exist in the schema and seeders but are signed out of the staff app with a message. | The owner portal is phase 2. |
| 0.28 | Deactivated accounts are signed out on their next request, and their sessions are deleted when deactivated. A deactivated user gets no permission at all (Gate check before every ability). | SPEC 4. |
| 0.29 | Password rules in production: at least 12 characters with mixed case, numbers and symbols, plus a breach check (`uncompromised`). In development and tests Laravel's default (8 characters) applies. | Strong in production; tests need no internet access. |

### Permissions

| # | Decision | Why |
| --- | --- | --- |
| 0.30 | The SPEC 4 matrix lives in one place, `app/Auth/Permissions.php`, and each ability is a Gate. Policies (for record-level rules such as "a signed visit cannot be edited") call into it. A test restates the matrix independently and checks every role/ability pair. | One source of truth that is easy to compare with the spec; any drift fails CI. |
| 0.31 | Routes use `can:` middleware, Livewire pages authorize again in `mount()` and in each action. | The menu only hides items; the server is what enforces (SPEC 7.2). |
| 0.32 | Admins see full medical notes (spec: "Admin: view all"); front desk sees the visit reason only. | SPEC 4. |

### Files, SMS, email, backups

| # | Decision | Why |
| --- | --- | --- |
| 0.33 | Uploaded files go to a `private` disk (`storage/app/private/vault`), never under `public/`. Each 1 MB chunk is encrypted with the app key (Laravel `Crypt`), so large files never need to be in memory at once. The real file type is checked from the content (finfo), not the extension. Allowed: PDF, JPEG, PNG, HEIC; max 25 MB. | SPEC 7.1. |
| 0.34 | `ATTACHMENTS_ENCRYPT=false` is allowed only for an S3 bucket with server-side encryption. | Avoids double encryption on S3; the default is always encrypted. |
| 0.35 | SMS goes through an `SmsProvider` interface. Only `LogSmsProvider` exists now: it writes to `storage/logs/sms.log`, keeps messages in memory for tests, and refuses to run in production. Semaphore comes in Milestone 4. | SPEC 2/6.4. The SMS log contains message text, which is acceptable only because development data is fake. |
| 0.36 | Development email goes to a separate `storage/logs/mail.log`. | Keeps fake emails out of the main application log. |
| 0.37 | Backups (spatie/laravel-backup) include the database and the encrypted file vault only; never `.env` or code. Archive password from `BACKUP_ARCHIVE_PASSWORD`. Daily 01:30, clean 01:00, monitor 08:00, keep 30 days. Locally they go to `storage/app/backups`; production uses a separate clinic-owned bucket. | SPEC 7.3. Code is in Git; `.env` lives in the clinic's password manager. |

### Scheduler, queue, UI

| # | Decision | Why |
| --- | --- | --- |
| 0.38 | The full SPEC 2.2 timetable is in `routes/console.php` now. Jobs built in later milestones (`reminders:check-delivery`, `reminders:missed-doses`, `inventory:check-stock`) are placeholders that do nothing yet; `reminders:send --dry-run` already lists due reminders. The send time follows `clinic_settings.reminder_send_time`, in Asia/Manila. | One place to read the schedule; later milestones only fill in the commands. |
| 0.39 | `QUEUE_RUN_FROM_SCHEDULER=true` makes the scheduler start `queue:work --stop-when-empty` every minute, for shared hosting without Supervisor. | SPEC 2.2. |
| 0.40 | The home page after sign-in is "Today" (`/today`). Menu items for later milestones are visible, open a "coming in Milestone N" page, and already obey the permission matrix. | Staff can see the shape of the app from day one. |
| 0.41 | All UI text is in `lang/en/vet.php`. | SPEC asks for plain English now; Filipino can be added later. |
| 0.42 | Single clinic with one seeded branch. `CurrentClinic` picks the user's first branch (or the first active one). | SPEC 5 keeps branch_id for later multi-branch use. |

### Tooling

| # | Decision | Why |
| --- | --- | --- |
| 0.43 | Larastan at level 6 (the spec's level; the starter kit shipped 7), with `parseModelCastsMethod` so enum casts are understood. | SPEC 8. |
| 0.44 | CI: GitHub Actions on PHP 8.4 with a MySQL 8.4 service; runs a fresh migration, Pint check, Larastan, Pest. | SPEC 8/10. |
| 0.45 | Pest browser tests (Playwright) are deferred to Milestone 7, when there are flows worth testing end to end. | Keeps Milestone 0 CI light. |
| 0.46 | Seeders refuse to run in production. All seeded people, emails (`*.test`) and numbers (`+63917000000x`) are fake. The shared dev password is in `StaffSeeder` and the README. | SPEC 9. |

### After Milestone 0

| # | Decision | Why |
| --- | --- | --- |
| 0.47 | ~~Superseded by 0.50 and 0.51.~~ `http://localhost/clinic_furcare` (`C:\xampp\htdocs\clinic_furcare`) holds a public clinic landing page in plain PHP and CSS (no outside fonts or scripts) plus `staff.php`, which redirects to the app's log-in page at `http://localhost:8000` when the app is running and otherwise shows how to start it. The app code and `.env` stay in `C:\projects\vetrecords`. `start-furcare.bat` starts the app with PHP 8.4. | Asked for access through the XAMPP folder. Apache here runs PHP 8.2, which cannot run Laravel 13, and the project must stay outside htdocs (SPEC 2.1). A redirect needs no changes to Apache's configuration. |
| 0.48 | The landing page shows sample clinic details (name, address, phone and email from the seeders; opening hours made up) under a "Demo site" banner, and says online booking is coming soon. It has `noindex` so search engines skip it. | Fake data only while building (SPEC 9). Booking is a later milestone, so the page doesn't offer it yet. Replace the details in `index.php` before real use. |
| 0.49 | All landing page content is stored in the database: clinic name, address, phone, headline, tagline and holiday note in `clinic_settings` / `branches`; services in `service_types` (`public_description`, `show_on_website`, `website_sort`); opening hours in a new `branch_hours` table (one row per branch and ISO weekday, with `closed`, `opens_at`, `closes_at`, `note`). Seeded with dummy data. Consecutive days with the same hours are grouped ("Monday to Friday"). | Asked for all the page's data to be in the database. Per-branch hours can feed the booking calendar later. |
| 0.50 | At the clinic's request the whole project now lives in `C:\xampp\htdocs\clinic_furcare`. Its root `.htaccess` denies all web access, and Apache serves only `public/` through an `Alias /clinic_furcare` in `conf/extra/httpd-furcare.conf`, limited to this computer (`Require local`). Checked: `.env`, `composer.json` and log files return 403 or 404. | Keeps SPEC 2.1's rule (never serve the project root, never expose `.env`) while meeting the request. The Alias avoids mod_rewrite subfolder problems. |
| 0.51 | XAMPP's Apache was switched from PHP 8.2 to the official PHP 8.4.28 Thread Safe build (VS17 x64, SHA-256 checked) in `C:\xampp\php84`, with its own php.ini (deprecation notices hidden so older sites in htdocs don't print warnings). Original PHP and config backups are kept (`C:\xampp\php`, `C:\xampp\apache\conf\backup-before-php84`). This affects every site in htdocs; phpMyAdmin was checked and works. `start-furcare.bat` and the plain-PHP forwarding pages were removed. | Laravel 13 cannot run on PHP 8.2, and the clinic chose to run the app directly through Apache. |
| 0.52 | Tests set `APP_URL=http://localhost` in `phpunit.xml`. | `.env` now has the `/clinic_furcare` subfolder in `APP_URL`, which would make test URLs miss every route. |

## Milestone 1: Owner and pet profiles

| # | Decision | Why |
| --- | --- | --- |
| 1.1 | Mobile numbers are stored in E.164 (`+639XXXXXXXXX`) and must be Philippine mobiles; staff can type them any common way (`0917…`, `917…`, `+63 917…`). Shown as `+63 917 123 4567`. | One format for search and for SMS sending (Milestone 4). |
| 1.2 | Search (one box) matches the start of the owner's name or any later word in it, email prefix, mobile digits (with or without 0/63), the start of a pet's name or any later word, and microchip exact/prefix. At least 2 characters, up to 25 results; anonymised owners never appear. LIKE wildcards typed by staff are matched literally. | SPEC 6.1. Prefix matches can use the name indexes; the 50,000-pet timing is measured in Milestone 10. |
| 1.3 | A consent change always adds a new `consent_records` row (never edits one), so the history shows who recorded what, how and when. Registration requires data-processing consent; reminder consent is optional. Staff screens offer the methods "paper form" and "verbal"; ONLINE is used by public forms and IMPORTED by the import tool. | SPEC 6.1, RA 10173. |
| 1.4 | Withdrawing reminder consent immediately cancels the owner's scheduled reminders. | SPEC 6.4: reminders are never sent without consent. |
| 1.5 | Vaccine status: for each product only the latest dose counts. Overdue = a latest vaccine dose's next due date has passed; due soon = within 14 days; up to date otherwise; "no vaccine records" when none. "Next due" is the earliest open due date of any care kind. | SPEC 6.1 names the three states; 14 days matches the reminder offsets (7 and 1 day) with a margin. |
| 1.6 | Pet photos are stored in the encrypted file vault like attachments; `pets.photo_path` holds `disk|encrypted|mime|path`. They are shown through a signed link valid for 5 minutes, after the Pet policy check. HEIC photos are accepted but only display in browsers that support HEIC (Safari). | SPEC 6.3, 7.2: files only through a controller with a policy check and short-lived signed routes. |
| 1.7 | Marking a pet deceased or transferred (after a confirmation dialog) cancels its SCHEDULED/QUEUED reminders and future REQUESTED/BOOKED/CONFIRMED appointments, and logs how many. Setting it back to active does not restore them. | SPEC 6.1. |
| 1.8 | Owner page quick actions (new appointment, new visit, take payment, upload PDF) are shown but disabled, with a tooltip naming the milestone that builds them. | SPEC 6.2 lists them; they arrive in Milestones 2, 3 and 6. |
| 1.9 | Demo data: 40 owners and about 70 pets with weight histories and consents. Mobiles use the unassigned `+63 900` prefix, emails `.test`, microchips start with zeros, names are random combinations of common Filipino first names and surnames. | SPEC 9: fake data only. |
| 1.10 | Each feature area has its own language file (`lang/en/owners.php`, …) instead of one large file. | Easier to translate and maintain. |
| 1.11 | After pulling new screens, run `npm run build`: Tailwind only includes styles used by the views it has seen. | New pages looked unstyled until assets were rebuilt. |
| 1.12 | During this milestone the local MariaDB crashed (a killed `ALTER TABLE` on the test database), and `mysql.db` was damaged again. Files were backed up to `C:\projects\db-backup\after-crash-*`, the table was rebuilt with `REPAIR TABLE mysql.db USE_FRM` (all 5 rows kept) while the server ran with grant checks off and networking off, `mysql.roles_mapping` was repaired, and the test database was recreated. All databases then checked OK. `composer test` no longer has Composer's 5-minute timeout, so a test run is never cut off mid-migration again. | Local environment only; no app data was lost. |

## Milestone 2: Appointments, walk-in queue, booking requests

| # | Decision | Why |
| --- | --- | --- |
| 2.1 | Two appointments overlap when one starts before the other ends. REQUESTED, BOOKED, CONFIRMED, CHECKED_IN, IN_CONSULTATION and DONE take the vet's time; NO_SHOW and CANCELLED do not. Unassigned appointments never conflict. | SPEC 6.5. |
| 2.2 | The vet's appointments for that day are locked (`SELECT … FOR UPDATE`) while checking for overlap, so two people cannot book the same slot at the same moment. | Front desk and vets book at the same time. |
| 2.3 | The overlap override is a separate tick box that appears only after a clash, and only for ADMIN. Each override is noted in the access log. | SPEC 6.5 and the permission matrix (`appointments.override-overlap`). |
| 2.4 | Walk-ins join the queue without a calendar overlap check: they are seen in queue order, and the calendar shows them side by side with booked appointments. | A walk-in should never be refused because a vet's calendar is full. |
| 2.5 | Queue numbers restart at 1 each day per branch and are given at check-in (in check-in order, not booking order). The branch row is locked while numbering. | SPEC 6.5. |
| 2.6 | Check-in opens an OPEN visit for the appointment's vet, with the service or notes as the reason. Visit notes and signing arrive in Milestone 3. | SPEC 6.5. |
| 2.7 | Vets may book, move and change status only for their own or unassigned appointments; front desk and admin for all (AppointmentPolicy). | Permission matrix (`appointments.manage-own`). |
| 2.8 | Drag and drop snaps to 15 minutes. In the week view dragging to another day keeps the time and vet. Clicking an empty slot in the day view opens a new booking at that time and vet. The calendar shows the branch opening hours for that day (08:00–18:00 if none), widened to fit any appointment outside them. | SPEC 6.5. |
| 2.9 | The public form (`/book`) is a plain HTML form, not Livewire, so it works without JavaScript. Limits: 5 sends per 10 minutes per IP, and a hidden `website` field; a filled honeypot gets the normal "thank you" page but nothing is saved. | SPEC 6.5. |
| 2.10 | The booking form collects consent (data processing required, SMS reminders optional) with the privacy notice from settings. When front desk confirms into a new owner, these become ConsentRecord rows with method ONLINE. A request without data consent cannot create an owner. | SPEC 7.1, RA 10173. |
| 2.11 | Front desk is offered existing owners whose mobile or email matches the request, and a same-name pet is preselected; otherwise a new owner and/or pet is created. | Avoids duplicate owners. |
| 2.12 | The confirmation or decline SMS answers the owner's own request, so it is sent without reminder consent. A confirmation is stored as a BOOKING_CONFIRMATION reminder row (status, credits, provider id); a decline is recorded in the access log only. | SPEC 6.4 forbids reminders without consent; this is a transactional reply. |
| 2.13 | Appointments booked by staff in the calendar use source PHONE; confirmed online requests use ONLINE, or REMINDER_LINK when the request came from a reminder link (Milestone 4). | SPEC section 5 sources. |

## Milestone 3: Medical records, labs, signing, files, timeline

| # | Decision | Why |
| --- | --- | --- |
| 3.1 | Autosave runs every 10 seconds while the visit is open and only writes (and logs) when something changed. Invalid input is not autosaved; "Save now" shows the errors. | SPEC 6.3; avoids an access-log row every 10 seconds. |
| 3.2 | Only vets create, edit and sign visits (permission matrix). Signing first saves the form, then sets SIGNED with the signer and time, and marks the linked appointment DONE. | SPEC 4, 6.3. |
| 3.3 | Signed and imported visits are read only. Corrections are addenda (author and time), shown under the original; the database refuses UPDATE and DELETE on `visit_addenda` (trigger from Milestone 0). | SPEC 6.3. |
| 3.4 | Diagnoses and procedures removed from an open visit are archived, not deleted. | SPEC 5: clinical records are never hard-deleted. |
| 3.5 | A weight on the visit creates one WeightRecord linked to the visit (`weight_records.visit_id`, unique); later saves update it and clearing the weight archives it. | SPEC 6.3 without duplicate weights from autosave. |
| 3.6 | Lab templates ship for dogs and cats (CBC, blood chemistry, urinalysis) with names and units only. Admins enter reference ranges under **Lab templates**. Templates with no species apply to all species. | SPEC section 5: ranges are never hardcoded. |
| 3.7 | The reference range is copied onto each LabResult when it is entered, so changing a range later never changes past flags. Non-numeric results ("trace", "1+") get no flag; "12,5" counts as 12.5. | Medical records must not change after the fact. |
| 3.8 | The demo seeder (never in production) fills sample ranges so flags show in the demo, and the Lab templates page warns outside production to replace them with the clinic's own lab ranges. | Fake data only; ranges must come from the clinic. |
| 3.9 | Front desk sees the visit reason only. Notes and diagnoses are not just hidden in the page: they are never loaded into the Livewire state sent to the browser. | SPEC 4. Found while testing: hidden fields would still have been in the page data. |
| 3.10 | Files are stored encrypted in chunks by the FileVault (Milestone 0) under `storage/app/private/vault/attachments/YYYY/MM`, never in `public/`. The real type is read from the file's bytes (PDF, JPG, PNG, HEIC); max 25 MB. | SPEC 5, 6.3. |
| 3.11 | The viewer page (`/files/{id}`) shows PDFs in the browser's built-in PDF viewer and images directly; the file itself comes from a signed link valid for 5 minutes that checks the policy again, decrypts while streaming, sends `no-store`, and logs VIEW or DOWNLOAD. | SPEC 6.3. |
| 3.12 | The timeline shows the newest 100 entries of each type, merged newest first, with a type filter. Vaccinations and prescriptions appear once Milestones 4 and 5 add them. | SPEC 6.3; keeps the owner page fast. |
| 3.13 | Tests compile Blade views into `storage/framework/views-testing`, so running the tests while Apache serves the app cannot collide on Windows file locks. | A test run during browsing caused one "Access is denied" error. |
| 3.14 | Model ids are declared as `string` (ULIDs) in each model's docblock so Larastan checks them correctly. | Larastan cannot read the shared column helper. |

## Milestone 4: Vaccines, reminders, Semaphore, certificates

| # | Decision | Why |
| --- | --- | --- |
| 4.1 | Care items (vaccine, deworming, flea and tick) are added on the visit by vets. The next due date is prefilled from the product's interval; the vet can change it. Signing is refused while any item on the visit has no next due date and is not marked "no follow-up" with a reason. Front desk can set or change the next dose (`care.set-next-dose`) but not record a dose. | SPEC 4, 6.4. |
| 4.2 | Vaccine products ship with generic names and common intervals (no brands, no doses). Admins edit them under **Vaccine products**. Stock deduction and invoice lines from a vaccine are added with inventory and billing (Milestones 5 and 6). | Intervals are a clinic decision; inventory does not exist yet. |
| 4.3 | Recording a dose cancels the planned reminders of earlier doses of the same product (or the same kind when no product is chosen). The planner also skips doses that a newer dose has replaced, so a pet vaccinated elsewhere and entered later is not texted. | SPEC 6.4: no reminders for doses already given. |
| 4.4 | One reminder per (kind, record, offset), enforced by a unique index, so running the job twice never texts twice. Missed-dose follow-ups use negative offsets (-3, -14). | Safe reruns after a crash or a manual run. |
| 4.5 | Consent, pet status and relevance are checked when the reminder is planned and again just before sending; reminders that no longer apply are cancelled, not sent. | Owners may withdraw consent or the dose may be given between planning and sending. |
| 4.6 | Quiet hours default to 20:00 to 08:00 Manila time. Inside them nothing is sent; reminders wait for the next run. | SPEC 6.4. |
| 4.7 | Channel: SMS unless the owner chose email (and has an address) or has no valid mobile. "Both" sends SMS plus an email copy. An SMS that still fails after 3 tries is flagged on the board and, if there is an email address, sent by email. | SPEC 6.4. |
| 4.8 | SemaphoreSmsProvider follows Semaphore's API v4 docs (read December 2026): `POST /messages` with `apikey`, `number`, `message`, `sendername`; response is an array of message objects; `GET /messages/{id}` for status; statuses queued, pending, sent, failed, refunded. Retries 3 times with backoff on connection errors, 429 and 5xx. | Docs say messages starting with "TEST" are silently dropped, so the client refuses them instead of paying for nothing. |
| 4.9 | The API key is stored encrypted in clinic settings (or `SEMAPHORE_API_KEY` as a fallback), is never sent back to the browser, and is masked out of any error text stored on a reminder. | SPEC 5. |
| 4.10 | Semaphore has no inbound SMS or webhooks, so `supportsInbound()` is false and owners answer through the reply link only. | Not in Semaphore's docs; confirm with Semaphore before relying on text replies. |
| 4.11 | Reply links: 24 random characters, only the SHA-256 hash is stored, single use (the hash is cleared on answer), expire 14 days after the due date, rate limited, `noindex`. The page shows only the pet's name, the item, the date and the clinic's contact details. | SPEC 6.4. |
| 4.12 | "I need another time" offers up to 8 open times in the next 7 days (or "please call me") and creates a booking request linked to the reminder, which front desk confirms as in Milestone 2. "Stop reminders" records the withdrawal of reminder consent (method ONLINE). | Reuses the existing booking request flow. |
| 4.13 | Delivery check every 15 minutes for texts sent in the last 48 hours that are not final, at most 200 lookups a run (Semaphore limits only sending, but lookups are kept modest). Failed or refunded texts are retried; refunded texts count 0 credits. | SPEC 6.4. |
| 4.14 | Budget: spend = credits this month × ₱0.56 (`SEMAPHORE_CREDIT_CENTAVOS`, Semaphore's price incl. VAT in December 2026). Warning on the board at 80%; at 100% texts are held (status "waiting to send", flagged) until an admin raises the budget. Empty budget = no limit. | SPEC 6.4. |
| 4.15 | Templates are editable per kind with placeholders `{clinic} {owner} {pet} {item} {date} {time} {link} {phone}`. The settings page counts characters with long sample values; the defaults fit in 160 characters (1 credit). Only the owner's first name is used. | Keeps texts to one credit and shares the least personal data. |
| 4.16 | The `log` provider writes texts to `storage/logs/sms.log` only (development); the application log never contains message text. | SPEC 5. |
| 4.17 | The vaccination certificate is a one-page PDF (dompdf) opened in the browser and logged as PRINT. Outside production it says "DEMO — NOT A VALID CERTIFICATE". | SPEC 6.4. |
| 4.18 | The reminder commands do nothing (and do not fail) before a clinic is set up. | The scheduler may run before the first seed. |

## Milestone 5: Inventory, prescriptions, dispensing, controlled drugs

| # | Decision | Why |
| --- | --- | --- |
| 5.1 | Every stock change goes through one Stock service and writes a StockMovement inside a transaction with the batch rows locked (`SELECT … FOR UPDATE`), so two people dispensing at once cannot take the same units. | SPEC 6.6. |
| 5.2 | Dispensing takes from unexpired batches only, soonest expiry first, then oldest received; batches without an expiry come last. Expired batches are never dispensed and are written off with **Write off expired** (an EXPIRED movement). | SPEC 6.6: soonest-expiring batch first. |
| 5.3 | Quantities are decimals with 3 places (half tablets, 0.5 ml) and the arithmetic uses bcmath strings, never floats. `ext-bcmath` is now required in composer.json (it is built into PHP for Windows). | Avoids rounding errors in stock counts. |
| 5.4 | Not enough usable stock stops the dispense with a clear message and changes nothing. Adjustments need a reason and cannot make a batch negative. | SPEC 6.6. |
| 5.5 | Controlled items write one append-only ControlledDrugLog row per batch used (dispense, adjust, write-off), with the balance on hand after it. The database trigger from Milestone 0 refuses UPDATE and DELETE. Only admins view and export the log; viewing and exporting are recorded in the access log. | SPEC 6.6, 6.8. |
| 5.6 | Dose suggestion = latest weight × the item's mg/kg range, shown with the weight and its date; a warning shows when that weight is older than 30 days or missing. Tablets or ml per dose are shown when the strength is in mg per unit. | SPEC 6.6. |
| 5.7 | The dose field is never filled in automatically. **Use … mg** fills it only when clicked, and saving needs **I checked the dose**. The suggestion and the weight used are stored on the prescription next to the dose the vet chose. | SPEC 6.6: the vet must confirm or change the dose; never auto-submit. |
| 5.8 | Only DRUG items can be prescribed. Vets prescribe; front desk dispenses (permission matrix). A prescription can be removed only before it is dispensed, and is archived, not deleted. | SPEC 4. |
| 5.9 | Dispensed prescriptions are the source for invoice lines in Milestone 6 (`source_type` PRESCRIPTION). No invoice exists yet, so nothing else is written now. | Billing is Milestone 6. |
| 5.10 | A vaccine product linked to a stock item uses one unit when a dose is recorded. If stock is short the dose is still recorded (it was given) and the vet sees a warning. | Medical records must not depend on a stock count. |
| 5.11 | The daily `inventory:check-stock` stores a summary (low, expiring within 60 days, expired with stock left) for the dashboard in Milestone 10; the inventory page shows the live lists to admins. | SPEC 6.6. |
| 5.12 | Starter dose ranges are seeded only by the demo seeder and are sample numbers; the item form says dose ranges come from the clinic. | Same rule as lab reference ranges (3.6, 3.8). |
| 5.13 | Printed prescriptions and certificates say "DEMO — NOT A VALID …" outside production. | Fake data must never look like a real document. |

## Milestone 6: Billing, payments, receipts

| # | Decision | Why |
|---|---|---|
| 6.1 | Prices include VAT. When the clinic is VAT registered, the VAT shown is total × rate ÷ (100 + rate); otherwise no VAT is shown. | Philippine retail prices are quoted VAT-inclusive; the clinic's accountant can change the rate in settings. |
| 6.2 | Receipts are labelled "Acknowledgement receipt — not a BIR official receipt". | SPEC 3.7: the app is not BIR-accredited. The clinic keeps issuing its official receipts as it does now. |
| 6.3 | Invoice numbers are INV-YEAR-000123 per branch and year, taken under a row lock when the invoice is finalised. Drafts have no number, so deleted drafts leave no gaps. | No gaps or repeats, even with two front-desk PCs. |
| 6.4 | Signing a visit (and dispensing after it) creates or updates a draft from the visit. Items added to a visit after its invoice is final go on a second draft; nothing is ever billed twice. | Front desk should not retype what the vet recorded. |
| 6.5 | Medicines dispensed from a prescription are already out of stock, so their quantity cannot be changed on the invoice (price and discount can). Counter items leave stock when the invoice is finalised; if stock is short it is not finalised. | Stock must match what left the clinic. |
| 6.6 | Discounts above `discount_approval_threshold` need an admin before finalising. An admin's own discounts are approved automatically. | SPEC 6.7. |
| 6.7 | Only admins refund and void. A refund cannot exceed what is left of the payment; an invoice is voided only after its payments are refunded, and always with a reason. Nothing is deleted. | Money records must add up and be traceable. |
| 6.8 | Payments by card, GCash, Maya and bank transfer need a reference number. | Makes end-of-day reconciliation possible. |
| 6.9 | End of day counts payments and refunds by the day they happened, by method; imported history is left out. | Matches the cash drawer. |
| 6.10 | Drugs are not sold over the counter in the invoice page; they go through a prescription. | Prescription-only medicines need a vet. |
| 6.11 | Printing and emailing invoices and receipts are recorded in the access log (PRINT and EXPORT). | They contain personal data. |

## Milestone 7: Owner page complete

| # | Decision | Why |
|---|---|---|
| 7.1 | The records section shows the newest 100 entries (per pet, or merged for All pets); the date range narrows it. | Keeps the page under the 1.5 second target for 5 pets and 10 years of history; a test checks the query count and time. |
| 7.2 | Expanding a visit or lab panel writes a VIEW row to the access log, and front desk sees only the reason (never the notes). | SPEC 4 and 7.2. |
| 7.3 | The lab compare view shows the 12 most recent panels of the same template for one pet, oldest first. | Keeps the table readable. |
| 7.4 | "Take payment" on the owner page opens the oldest invoice with a balance rather than taking money without an invoice. | Every payment belongs to an invoice (SPEC 5). |
| 7.5 | Browser checks for each role were done by hand against the seeded demo, and the role rules are covered by Pest tests; no browser-automation package is installed. | Avoids adding a heavy test dependency without the client's approval. |

## Milestone 8: Data migration

| # | Decision | Why |
|---|---|---|
| 8.1 | A dry run is the live import run inside a database transaction that is rolled back, so its report is exactly what the live import will do. File storage for attachments is skipped in a dry run, but the file is checked to exist. | The most accurate preview, with one code path to maintain. |
| 8.2 | Every source row needs an id column (stored as `legacy_id`). A row without one is rejected; for a file with no ids, add a row-number column. | Re-importing must update, not duplicate (SPEC 6.9). |
| 8.3 | Duplicates (owner by mobile or email, pet by microchip) are handled by one choice for the whole run: use the existing record (default) or create another. Each duplicate is listed in the report. | A per-row merge screen is too heavy for a first release; the list lets staff review afterwards. |
| 8.4 | Row error messages and the report hold only the file name, row number and a reason, never the row's data. | Logs and reports must not contain personal data (SPEC 7.2). |
| 8.5 | Invoices keep their original number, total and status. Paid amount and balance come from the payment rows when there are any; otherwise from an optional "amount paid" column. Voided source invoices count as zero. No receipt or reminder is created for imported invoices. | SPEC 6.9. |
| 8.6 | Lab result rows are grouped into one panel per pet, date and panel name. Flags (low, normal, high) are computed from the file's reference range. | Source files list one row per analyte. |
| 8.7 | Care records with a next due date become reminders through the normal reminder planner, which already skips owners without reminder consent. A vaccine product named in the file that does not exist is created. | Reuses the Milestone 4 rules. |
| 8.8 | Imported consents (when the file has a consent column) are recorded with method IMPORTED and are only counted on the import page for staff to confirm. | SPEC 6.9; the clinic must not assume consent. |
| 8.9 | Rollback hard-deletes what the run created, children first, and removes stored files; allowed only for a finished live run. Imported records are not yet in clinical use, which is why a hard delete is acceptable here. | SPEC 6.9: roll back before go-live. |
| 8.10 | Uploaded export files live in `storage/app/private/imports/<run folder>` and are deleted by an admin button. ZIP entries with `..` or absolute paths are skipped. | Export files are personal data; zip-slip protection. |
| 8.11 | A column mapping is stored as an import profile (column names and code words); dates and money formats are part of it. | SPEC 6.9: re-import a fresh export. |

## Milestone 9: Hosting, backups, privacy

| # | Decision | Why |
|---|---|---|
| 9.1 | The CSP allows inline and eval scripts because Livewire and Alpine need them; everything else is same-origin. The file viewer keeps its own stricter policy. | A stricter CSP would break the interface without Livewire's CSP build. |
| 9.2 | The restore test verifies the newest archive (opens it with the password, finds the dump and files, counts tables) every month by schedule; the `--load` test into a scratch database is run by hand, because it needs database privileges the app's user should not normally have. | A tested restore (SPEC 7.1) without giving the app account broad rights. |
| 9.3 | Backups go through `BACKUP_DB_CONNECTION` (default: the app's connection). On XAMPP set it to `mysql`, because XAMPP ships `mysqldump` but not `mariadb-dump`. | Makes backups work on the development machine. |
| 9.4 | Data export is a ZIP built in a temporary file, streamed to the admin and deleted, and logged as EXPORT. Anonymise replaces the name, contact details and notes, cancels scheduled reminders, keeps pets, visits and invoices on the same owner id, and cannot be undone. | SPEC 7.2. Pet names are kept because they are clinical record data, not the owner's identity. |
| 9.5 | Correction requests send the admin to the owner page to edit the details, then they mark the request done. | The owner edit form already validates and logs changes. |
| 9.6 | A route audit test lists every route reachable without signing in and fails on any not in a short allowlist (login, public booking, reply link, health check, signed file links). | Proves nothing was left open by accident. |
| 9.7 | SECURITY.md describes the 72-hour notification expectation in general terms and tells the clinic to confirm with its legal adviser. | The developer is not giving legal advice (SPEC 7.2). |

## Milestone 10: Polish and performance

| # | Decision | Why |
|---|---|---|
| 10.1 | Today shows only blocks the role may use; a vet sees their own appointments and open visits, front desk sees everyone's. Stock numbers come from the cached daily check, not a live query. | Fast page, and each role sees what it should (SPEC 4). |
| 10.2 | Overdue pets on Today counts distinct pets with a "missed dose" follow-up in the last 30 days. | Matches the Reminders board tab. |
| 10.3 | The performance check times real page requests through the app against a database seeded with fake data; it is a command, not a Pest test, so normal test runs stay fast and not machine-dependent. | Time limits vary between computers. |
| 10.4 | Error pages are plain HTML without the app layout or any database access. | They must still work when the database is down. |
| 10.5 | The CSP keeps inline scripts (see 9.1), so the accessibility pass focused on landmarks, the skip link, labels and focus; a full audit with assistive technology should be done with the clinic's staff. | Honest about what was verified. |

## Milestone 11: Owner portal

| # | Decision | Why |
|---|---|---|
| 11.1 | Portal sign-in is separate from staff accounts: a one-time code checked against the owner record, kept in the session as an owner id. The demo `owner@example.test` staff-table account stays blocked from the staff app. | Owners have no password to lose; staff and owner sessions can never mix. |
| 11.2 | Only owners that front desk enabled can sign in; the page answers the same for unknown numbers. Codes are stored hashed, expire in 10 minutes and lock after 5 wrong tries. | Stops guessing who is a client. |
| 11.3 | Owners can change email, address, channel and reminder consent, not their mobile number. | The mobile is how we prove who they are. |
| 11.4 | Online appointment asks become booking requests that front desk confirms; owners can cancel themselves up to 24 hours ahead. | "Within clinic rules" (SPEC 6.10); same flow as the public form. |
| 11.5 | Visit summaries show date, reason, vet and diagnoses only. | SPEC 6.10: no full SOAP notes. |
| 11.6 | Sessions end after 30 minutes idle. Demo codes show on screen only outside production. | Shared family computers; no real SMS in development. |

## Milestone 12: Multi-branch

| # | Decision | Why |
|---|---|---|
| 12.1 | A global `BranchScope` on appointments, booking requests, inventory items and invoices filters by the working branch for signed-in staff. Guests, the owner portal and background jobs have no staff user and see all branches. | One rule in one place, so no screen can forget it. Owners see their own whole history in the portal. |
| 12.2 | Visits, lab results and files are shared across branches (not scoped). | A pet seen at either branch needs one complete record (SPEC 6.11). |
| 12.3 | Staff with no branch list can work in every active branch; otherwise only the listed ones. The chosen branch is kept in the session. | Backwards compatible with the single-branch launch. |
| 12.4 | Reminders get a `branch_id` (appointment reminders use the appointment's branch; care reminders use the original branch). Old reminders were assigned to the first branch. | SMS budget and sending rules are per branch. |
| 12.5 | Stock alerts are cached and checked per branch every morning. | Each branch manages its own reorder levels. |
| 12.6 | A transfer matches the other branch's item by name, unit and category and creates it if missing (reorder level 0). Controlled drugs are logged in the controlled-drug log on both sides. | No manual set-up before the first transfer; the legal log stays complete. |
| 12.7 | Invoice numbers already restart per branch (Milestone 6), so the same number can exist in two branches. | Per-branch books. |
| 12.8 | The End-of-day report and billing list show the working branch only. Reports for all branches are in Milestone 13 (branch filter). | Cash is counted per till. |

## Milestone 13: Reports

| # | Decision | Why |
|---|---|---|
| 13.1 | One `Reports` service produces plain tables for both the screen and the CSV export. | The two can never disagree. |
| 13.2 | Revenue by category uses invoiced lines of unpaid, part-paid and paid invoices issued in the period (service category from the service; items and manual lines have their own rows). "Collected" is payments minus refunds by method. | Matches how the books are read: what was billed versus what came in. |
| 13.3 | "Came back" for a missed-dose follow-up means a later dose of the same product was recorded for that pet. | Simple, checkable definition of the follow-up working. |
| 13.4 | No-show rate = no-shows ÷ appointments that were due and went ahead or were missed (done, in consultation, checked in, no-show). Cancelled and online requests are excluded. | A cancelled slot is not a no-show. |
| 13.5 | Vets see only their own visits; front desk sees only the call lists; everything else is admin only. | SPEC 4 permissions. |
| 13.6 | CSV cells that start with `=`, `+`, `-` or `@` get a leading apostrophe; the file starts with a UTF-8 mark so Excel shows peso and dash characters. | Prevents spreadsheet formula injection from names typed by owners. |
| 13.7 | Pet lists (vaccines due) and new owners are not split by branch, because owners and pets are shared. | SPEC 6.11. |

## Feedback after the clinic owner's demo (UAT)

| # | Decision | Why |
|---|---|---|
| U.1 | Staff stay signed in for 24 hours of inactivity (was 15 minutes). The admin can still lower it in Settings (5 minutes to 24 hours). "Remember me" was removed so nobody stays signed in for longer than that. | The clinic owner asked for it; staff kept being logged out between patients. Shared computers should still be logged out by hand. |
| U.2 | The clinic's real name, logo, three branches (addresses and phones from their poster), main email, Facebook page and ten services replace the demo clinic. Pet and owner records stay fake. | The clinic wants to continue with the system. |
| U.3 | Announcements are public notices (website and owner portal) with an optional poster, a type (notice, closed, promo), an optional branch and show-from/until dates. Admin and front desk can post them. Pictures are served by a public route only while the announcement is visible. | Replaces posting closures only on Facebook; front desk usually posts these. |
| U.4 | Opening hours are still the placeholder hours until the clinic confirms them. Service prices are examples. | Not given yet. |
| U.5 | The admin two-step login requirement is switched off locally (`REQUIRE_ADMIN_TWO_FACTOR=false` in `.env`); keep it on for the live site. | Requested for the demo period. |
| U.6 | No separate "Waiting" step: checking in (or adding a walk-in) puts the pet straight into consultation. Older checked-in rows show in the In consultation lane. | The clinic sees the vet right away; the waiting lane only added a click. |
| U.7 | Walk-ins: front desk types the owner's name and picks the pet from the matches. If the owner is not found, the window offers "Register new owner": owner's name, mobile (optional), pet's name and species, plus a tick that the owner agreed verbally to the clinic keeping the details (stored as a VERBAL data-processing consent, no reminder consent). A known owner with a new pet gets "New pet for <name>" instead of a second owner record. The consultation can only start once a pet is picked or registered. | After the demo the clinic asked for the owner to be registered first rather than created silently; this also avoids duplicate owners from spelling differences. |
| U.8 | Inventory columns sort by clicking the heading (click again to reverse); clicking a category in a row shows only that category. A Filters panel adds stock level, expiry window, supplier, active/inactive, selling price range and controlled drugs only. Sort and most filters are kept in the address bar. | Requested after the demo. |
| U.9 | Long pick lists are searchable (`<x-search-select>`): vaccine/treatment product, prescription drug, lab template, the billing service and item pickers, and the calendar service. Every word typed must appear in the option; arrow keys and Enter work, Esc closes only the list. Built with Alpine (bundled with Livewire) because the searchable Flux select is a paid Flux Pro feature. | The clinic has many medicines and products. |
| U.10 | The owner portal is switched off by default (`OWNER_PORTAL_ENABLED=false`): the `/portal` pages return "not found", the owner page hides the portal button, and the Staff list no longer shows portal accounts. The demo owner account was removed from the seeder. Tests run with the portal on so it stays working for later. | The clinic does not plan to give pet owners logins yet. |
| U.11 | Online booking requests ask which branch. With one active branch it is chosen automatically; each branch card on the website links to the form with that branch already picked (`/book?branch=…`). Only active branches are accepted. | Clients choose the branch nearest to them. |
| U.12 | Clean-up from the UAT review: "Check in" is now "Start consultation" everywhere, the calendar's leftover "start consultation" button for old checked-in rows was removed, and the queue's empty text no longer says "waiting". | One wording for one action. |
| U.13 | Announcement details window: picture on the left and text on the right on wide screens (picture on top on phones), the text scrolls inside the window, the kind shows as a coloured label, details show as an icon list, and buttons to call the clinic or request an appointment (not shown for closure notices). | Owner feedback that the window looked off. |
| U.14 | Spacing pass: every staff page uses the same 24px gap between sections; Announcements rows have an icon, labels above the title and buttons on one line; long table columns (reminders, inventory, billing) no longer wrap into narrow strips; the visit vitals use 3 columns on medium screens; the Today tiles use 2–3 columns. | Owner feedback on spacing. |
| U.15 | All printed documents (invoice, receipt, prescription, vaccination certificate) share one letterhead: logo, clinic name in clinic red, address, phone, and TIN on billing documents. The invoice shows "INVOICE" and its number at the top right, numbers line up under their headings, and the Discount column only appears when a line has a discount. The logo is embedded in the PDF, so no web access is needed while printing. | Owner asked for the logo on invoices. |
| U.16 | Inventory clean-up: the yellow "Stock alerts" box (a text list repeating what the table already showed, counting batches rather than items) was replaced by three cards (Needs reordering, Expiring soon, Expired stock). Each card counts items with the same rule as the matching filter, and one click shows exactly those items. "Low" and "Out of stock" were joined into "Needs reordering" in the filters. Columns renamed: In stock, Reorder at, Expires first. Item names show an arrow to say they open. "Receive stock" is now "Receive delivery", with hints in its window. The batches panel has headings and units. The nightly stock check (`inventory:check-stock`) is unchanged. | Owner asked for less repetition and plainer wording. |
| U.17 | Billing and Today only show discount approvals for invoices of the branch being worked in (a request from another branch had crashed the Billing page). | Each branch handles its own invoices. |
| U.18 | Vets can add, change and remove prescriptions on signed visits too, until the prescription is dispensed. The signed notes stay unchanged; prescriptions added after signing show "Added <date>", and every change is in the access log (which fields, by whom). Once dispensed (stock taken, item billed) a prescription can no longer be changed; add a new one instead. Not allowed on visits imported from the old system. A prescription always shows its drug, even when the visit is opened from another branch. | Owner asked to add and edit prescriptions after a visit; follow-up phone calls often change medication. |
| U.19 | "Print visit" on every visit prints the whole record as one PDF: patient and owner, vitals, SOAP notes, diagnoses, procedures, vaccines, prescriptions with instructions, lab results, the list of files, addenda and a signature line. The letterhead is the branch where the visit happened. Front desk gets the printout without clinical notes (as on screen). Each print is in the access log. Attached PDFs are listed, not merged into the printout; open them from the Files list. | Owner asked to print everything at once. |
| U.20 | The owner page's medical records are grouped by type (Visits, Vaccines and care, Prescriptions, Lab results, Files), each with a heading and count; tabs with counts replace the type dropdown. Prescriptions show "Dispensed" or "Not dispensed yet" and open their visit; doses no longer show trailing zeros. The list still loads at most the latest 100 records; use the dates to look further back. | Owner asked for records that are easier to read. |
| U.21 | Typed-in lab panels are switched off (`LAB_PANELS_ENABLED=false`): the visit page no longer has a "Lab panels" box and "Lab templates" is hidden from the menu. Lab results are uploaded as files with the type "Lab report"; on the owner page those files are listed under **Lab results**, all other files under **Files**. Panels entered earlier still show where they exist. Tests run with panels on so the feature keeps working if the clinic wants it later. | Owner: one place for lab results, through the file upload. |
| U.22 | Pages opened from a list have a "← Back to …" link at the top: owner page and Register owner (Owners and pets), visit (the owner), invoice and end of day (Billing), controlled drug log (Inventory), booking requests (Calendar), file viewer (its visit or owner). Pages in the menu need none. | Owner: there were no back buttons. |
| U.23 | Reports redesigned: summary numbers at the top (e.g. total visits, invoiced vs collected, unpaid balance, no-show rate), worked out from the report's own tables so they always agree. Each section has a chart: columns over time for day/month reports (quiet days show as zero across the chosen range), horizontal bars for vets, categories, payment methods, ageing and reminder types. The exact numbers stay under "Show the numbers" and in the CSV. One colour (blue) for all bars: each chart has one measure, so colour never stands for a category. Payment methods and service categories show their names ("Bank transfer", "Consultations") instead of codes, in the CSV too. Stock and vaccines-due stay as tables: they are lists, not trends. | Owner: "make a design and with graph". |
| U.24 | Inventory shows the branch whose stock is on screen ("Stock kept at", with the address), and staff with more than one branch can switch from there. Switching here is the same as "Working in" in the menu: stock, deliveries and adjustments always belong to one branch, so there is no mixed "all branches" stock list (the Reports page has stock value across branches). | Owner: inventory should show which branch it is. |
| U.25 | The visit page header lists the visit's facts with labels (Date, Time, Handled by, Patient) instead of one line joined by dots. Time is shown as 1:30 PM. | Owner: "categorize this, like Date:, Handled by:". |
| U.26 | Compiled page templates are saved with a Windows-safe method (`App\Support\SafeFilesystem`): if another request has the file open, it retries briefly or uses the copy that request just saved, instead of failing with "Access is denied". On Linux nothing changes. | Owner saw 500 errors on Calendar/Owners when two requests rebuilt the same template on XAMPP. |
| U.27 | Calendar made easier: a date bar with Previous/Today/Next, "Go to date", the number of appointments and a "Today"/"This week" tag; one-line help that says what clicking and dragging do; 12-hour times; a red line for the current time on today's day view; "Checked in" uses the same colour as "In consultation" (they already share that label), so the colour key lists each once. In the week view today is outlined, past days are greyed, each day shows its count, empty future days have a "Book" button, and busy days show 8 appointments and "+ N more — open the day". | Owner: "make sure it's easy to operate and user friendly". |
| U.28 | The calendar's "Go to date" box is tied to the day on screen (it always shows that day) instead of keeping its own value. Before, an old picked date stayed in the box after using the arrows and could pull the calendar back to it when booking. Saving an appointment still moves the calendar to the day it was booked for, so you can see it. | Owner: the calendar kept jumping back to 23 Dec. |
| U.29 | Calendar date bar: the arrows sit on both sides of the date they change; under the date it says how far it is from today ("Today", "Tomorrow", "In 5 days", "In 2 weeks"). The "Today" button was replaced by "Back to today" / "Back to this week", shown only when you are not already there, so a "Today" label never sits next to another date. | Owner: "why today here and beside it is the date — it gets confused". |
| U.30 | The calendar showed the day before the one just chosen: go() read the cached day before changing the date, and Livewire kept that cached value for the page it drew. The page now clears the cached day, hours and appointments just before drawing, so the heading, address and picker always change together. | Found while checking the owner's "it changes all the time" report; a test now covers it. |
| U.31 | New page **Administration → Services and prices** (admins only): add a service with name, category, price, usual length and whether it shows on the website; edit it; switch it off or on. Services are shared by all branches. They are never deleted, because past appointments and invoices point to them: a switched-off service disappears from booking and invoices but stays on old records. A price of ₱0 means "set on the invoice"; a length of 0 means it is not booked by time (e.g. boarding). Admins also get an "Add or change services" link under the Service box when booking; it opens in a new tab so the booking in progress is not lost. Changes are written to the access log. | Owner: "if they had another service, how do they add?" — there was no screen for it. |
| U.32 | SMS settings page regrouped into cards (account, when reminders go out, sending hours, budget with a usage bar, messages) with a sticky Save bar; the three timing settings are rows with the explanation on the left and the box (with "days before/after") on the right, so nothing is misaligned. | Owner: "fix lining here and designs". |
| U.33 | Access log shows plain words: actions ("Viewed", "Changed", "Printed"), record names ("Service", "Staff account"), details as sentences ("Switched off", "Moved from Sat 19 Dec, 9:30 AM to …", "Vet: Dr. …"), and "This computer" for local addresses. Record ids inside details are hidden. The stored rows and the CSV export are unchanged, so audits still have the exact data. | Owner asked what the raw details meant. |
| U.34 | Friendlier default SMS wording, starting with "Hi {owner}!" and signed "-{clinic}". All stay within 160 characters with long sample values and use plain letters only, because an emoji, curly quote or ₱ makes a text hold only 70 characters per credit. The settings page shows what the owner receives, warns about such characters, and offers "Use suggested wording". Clinics that saved their own wording keep it. | Owner: "put the best messages and more approaching". |
| U.35 | Login page made easier on the eyes: the brand panel is a soft warm off-white with dark text instead of full red, with red kept for a thin top line, the logo word "CARE", the branch pins and the Log in button. The red is a little deeper (#c81e24 instead of #d71920). Branches are listed under "Our branches" as light cards. | Owner: the login page was hard on the eyes. |
| U.36 | SMS account settings (API key, sender name) use the same row layout as the timing settings, explanation on the left and box on the right, so labels and boxes line up; the key box has no "show" eye because a saved key is never shown. The blue note only says that test mode sends nothing. | Owner: "what happened to the design here". |
| U.37 | "New visit" on an owner's page asks "Which pet is being seen?" when the owner has more than one active pet (photo, species and an alert reminder per pet); with one active pet it starts straight away. Each pet card also has its own "Start visit" button. Before, the button silently used the pet selected in the records filter (usually the first pet). | Owner: with 3-4 pets, New visit should ask which pet first. |
| U.38 | Pet photo box: the file box is replaced after each save, so it never shows a file that was already used; a spinner says "Uploading photo… please wait" and Save waits for it; a "Photo ready" preview shows what will be saved. Livewire's own 12 MB upload limit is raised to the 25 MB the forms promise. The vaccine window's Save can't be pressed twice. An opened visit on the owner page now lists the reason, diagnoses, vaccines and care (with next due date), prescriptions and files, and links to the visit; an empty visit says "Nothing recorded at this visit yet." | Owner: photos and vaccines had to be added twice, and the visit "was lost" when opened. The data showed each vaccine was saved once but was not visible on the owner page. |
| U.39 | Booking requests page: "New requests" and "Request details" headings sit on one line with a hint when nothing is picked; "Handled recently" is a full-width table (owner and pet, appointment, result, handled by). The front desk may now tick "Book anyway" on an overlap (before: admin only), because they check with the vet first; the tick is still required and stored on the appointment. The public "Request sent" page is a centred card with a check mark, what happens next, and Back to home / Call buttons. | Owner requests. |
| U.40 | Medical records on the owner page start every line with the pet's name (a small blue tag), also when only one pet is chosen, so it is clear which pet was seen, vaccinated or prescribed. | Owner: "kindly input pets name". |
| U.41 | Clicking a pet card's photo or name ("View profile") opens a pet profile window: photo, species, breed, sex, age and date of birth, latest weight, colouring, microchip, alerts and allergies, vaccine status with the next dose and the full list of vaccines and care, recent visits (reason only for roles that may see it), and weight history, with See all records / Edit pet / Start visit. Opening it is recorded in the access log. | Owner: pets should open like a profile or history. |
| U.42 | Vaccine window: closing it with the X, Esc or a click outside now saves what was entered (Save is no longer the only way); if something is missing the window opens again with a red box saying what to fix. A "Don't save" button throws an entry away on purpose. Auto-save on the visit page no longer redraws the page every 10 seconds when nothing changed, so it cannot disturb an open window. | Owner: vaccines sometimes were not recorded. |
| U.43 | The owner page's medical records start on "All pets". Before, the picker showed "All pets" but the list held only the first pet, so visits for other pets looked missing. | Owner: visits for Jarvis and Mochi did not show. |
| U.44 | Draft invoices can be deleted (trash button on the billing list, and "Delete draft" on the invoice) by staff who may create invoices, after a confirm. Only drafts with no payment and no medicine already taken from stock; finalised invoices are still only voided by an admin. The deletion is in the access log. A visit's charges come back if billing is opened for that visit again. | Owner: "make the draft deletable" (many empty drafts). |
| U.45 | New report "Pets and owners seen per week, month and year": tiles for this week (from Monday), this month, this year and the chosen dates, then tables and charts per week, month and year with pets seen, owners and visits. Each pet and owner counts once per period, so a pet seen twice in a week is one pet. Front desk may open it too (counts only, no names). Uses the branch filter like the other reports. | Owner request. |
| U.46 | "Who works where" on the Branches page is a table: staff in rows grouped as Admins, Veterinarians and Front desk, one column per branch with a short name (the part after the dash, or "Main branch"; the full name shows on hover), a tick in each cell. | Owner: "categorize this". |
