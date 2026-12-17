You are building a production-ready web application in PHP: a veterinary clinic records system for a small clinic in the Philippines. The clinic is moving off a vendor's system and wants to own its data. I develop on Windows with XAMPP.

This spec comes in two messages. Save this first message, unchanged, as SPEC.md at the repository root, then reply only: Ready for part B. Do not write any code yet.

# 1. Product summary
One place for each pet's medical history, the clinic's daily schedule, stock and billing. The main screen is the owner profile page: one click on an owner shows their pets, every bill with what was paid and what is owed, and every pet's medical records, lab results such as CBC, and uploaded PDFs. Owners never need an app: vaccine and appointment reminders go by SMS, with email as backup, and owners confirm through a link. All production data lives in accounts the clinic owns.

Users: veterinarians, front desk staff, a clinic admin, and (phase 2) pet owners through a portal.
First release (MVP): owner and pet profiles, the owner profile page, medical records with lab panels and PDF uploads, vaccines with SMS-first reminders, appointments with walk-ins and an online booking request form, prescriptions with inventory, billing, staff roles and an access log, data migration from the current vendor, clinic-owned hosting with backups.
Phase 2: owner portal, multi-branch support, reports.

# 2. Tech stack
- PHP 8.4 and Laravel 13 (composer constraint ^13.0). Code must also run on PHP 8.3.
- Database: MySQL 8 in production; MariaDB 10.11 (bundled with XAMPP) in development. Write every migration and query to work on both: no database-specific SQL except where noted, utf8mb4 everywhere, JSON columns through Laravel casts.
- Screens: Blade with Livewire and Alpine.js, styled with Tailwind CSS built by Vite. Start from Laravel's official Livewire starter kit.
- Login: Laravel Fortify (from the starter kit) with email and password; two-factor (TOTP) required for ADMIN, optional for others. Authorization through Laravel Policies and Gates using a role column; no extra permissions package.
- Validation: Form Requests or Livewire rules on every input.
- Jobs: Laravel queue with the database driver; Laravel scheduler for daily and periodic jobs (section 2.2).
- Files: Laravel Storage. A private disk outside the public folder, with file contents encrypted by the app before writing (Laravel encrypter, streamed in chunks for large files); or a clinic-owned S3-compatible bucket with server-side encryption, selected by FILESYSTEM_DISK. Files are never served from the public folder.
- PDF viewer: PDF.js in the browser; images in a lightbox.
- PDF generation: barryvdh/laravel-dompdf for receipts, invoices, prescriptions and vaccination certificates.
- Imports: maatwebsite/excel for CSV and xlsx.
- Backups: spatie/laravel-backup.
- SMS: an SmsProvider interface with SemaphoreSmsProvider (default, using Laravel's Http client) and LogSmsProvider (development and tests). Email: Laravel Mail with SMTP; the log mailer in development.
- Tests: Pest for unit and feature tests; Pest browser tests (or Laravel Dusk if browser testing is not available) for end-to-end flows. Tests run against a separate MySQL or MariaDB database, not SQLite, so triggers and JSON behave as in production.
- Locale: app timezone Asia/Manila; currency PHP shown as ₱, stored as integer centavos; dates like 17 Dec 2026; weight in kg; temperature in °C; mobile numbers stored in +63 format.
- Provide .env.example and a README with setup steps for XAMPP on Windows and for the production server. Composer scripts for test, lint (Laravel Pint) and static analysis (Larastan, level 6).

## 2.1 Local development on XAMPP (Windows)
- XAMPP 8.4 (PHP 8.4, Apache, MariaDB 10.11), Composer and Node.js are installed; C:\xampp\php is on the PATH.
- The project lives outside htdocs (for example C:\projects\vetrecords). Serve it with php artisan serve, or with an Apache virtual host whose DocumentRoot is the project's public folder. Never point Apache at the project root, because that would expose .env.
- In C:\xampp\php\php.ini enable the extensions Laravel and the packages need (including intl, zip, gd, fileinfo, mbstring, openssl, pdo_mysql, sodium) and set upload_max_filesize = 30M, post_max_size = 35M, memory_limit = 512M. List these steps in the README.
- Create the databases vetrecords and vetrecords_test in phpMyAdmin or the mysql command line, with utf8mb4_unicode_ci. Use a dedicated database user, not root without a password.
- MAIL_MAILER=log and SMS_PROVIDER=log in development, so nothing real is sent.

## 2.2 Scheduler and queue
- All recurring work is defined in routes/console.php with Laravel's scheduler: reminder sending at the configured time, delivery status checks every 15 minutes, missed dose checks daily, stock and expiry checks daily, backups nightly. Use withoutOverlapping and onOneServer where relevant.
- Development on Windows: run php artisan schedule:work and php artisan queue:work in two terminals. The README also explains how to add a Windows Task Scheduler task that runs C:\xampp\php\php.exe artisan schedule:run every minute in the project folder.
- Production: one cron line, * * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1, plus a Supervisor-managed queue worker on a VPS. On shared hosting without Supervisor, the scheduler starts queue:work --stop-when-empty every minute instead. Document both.
- Provide php artisan reminders:send --dry-run to preview who would be texted today without sending.

# 3. Assumptions (defaults until the client confirms)
1. Size: 1 to 5 vets, 2 to 3 front desk staff, up to 60 patients a day, up to 50,000 pets over time.
2. Branches: one clinic at launch. Every operational record has a branch_id so multi-branch can be added in phase 2 without migration pain.
3. Budget: open-source PHP packages only; runs on one small PHP 8.4 and MySQL server.
4. Current tools: the clinic uses a vendor's system today. Its full export (CSV, Excel or JSON files plus attachment files) is imported in Milestone 8.
5. Services: consultations, vaccinations, deworming, flea and tick treatment, minor surgery, basic in-house lab. Grooming and boarding exist as service categories but are inactive by default.
6. Reminders: SMS first through Semaphore on the clinic's own account and approved sender name; email as backup. Defaults: 7 days before, 1 day before and the morning of the due date; appointment reminders 1 day before and the morning of. All editable in settings.
7. Payments: cash, card, GCash, Maya, bank transfer, other. VAT off by default, with a setting for 12% VAT. System receipts are labelled acknowledgement receipts, not BIR official receipts; add a setting placeholder for BIR invoicing to be built later.
8. Devices: web app on desktops and tablets; no native mobile app; owners only ever receive texts and emails and open short links.
9. Internet: online only, no offline mode; show a clear message when the connection drops and never lose a form in progress (autosave drafts).
10. Hosting: XAMPP is for development only. Production runs on a clinic-owned server in Singapore with PHP 8.4, MySQL 8, HTTPS, cron and a queue worker (default: a VPS managed with Laravel Forge or Ploi). Every production account (server, database, file storage, email, SMS, domain) is in the clinic's name and paid by the clinic; the developer is added as a removable team member.
11. Controlled drugs: inventory items can be flagged as controlled; every use is logged.
12. Online booking: a public booking request form in the MVP (owner submits, front desk confirms). Full owner portal in phase 2.
13. Retention: records are kept. Inactive owners can be archived. An admin can anonymise an owner on request with a reason; invoices and the access log are kept.

# 4. Roles and permissions
Roles: ADMIN, VET, FRONT_DESK, OWNER (phase 2 portal only). Enforce permissions in Policies and Gates on the server for every route, Livewire action and download, not only in the UI. Write tests for the matrix.

| Action | ADMIN | VET | FRONT_DESK | OWNER |
| --- | --- | --- | --- | --- |
| Owner profile page | view all sections | view all sections | view; medical section limited as below | none (portal in phase 2) |
| Owner and pet profiles | view, edit | view, edit | view, edit | own pets, view; edit own contact details |
| Visit notes and diagnoses | view | create, edit until signed, add addenda | visit reason only | summary of own pets |
| Lab results (CBC and others) | view | create, edit until signed | view | own pets, view |
| Attachments (PDF uploads) | view, upload, archive | view, upload | view, upload (setting, default on) | own pets' lab reports, view |
| Vaccinations and next dose | view | create, edit | view, set next dose | own pets, view |
| Reminders board | view, manage | view | view, mark replies and calls | confirm or reschedule by link |
| Prescriptions | view | create | view, dispense | own pets, view |
| Appointments | manage all | manage own schedule | manage all, confirm online requests | book, move, cancel own |
| Inventory | manage | view | view, dispense | none |
| Billing and payments | manage, void, refund | view | create invoices, take payments | own invoices, view and pay |
| Discounts above threshold | approve | none | request | none |
| Data import | run, roll back | none | none | none |
| Staff accounts and settings | manage | none | none | none |
| Access log | view, export | none | none | none |
| Reports (phase 2) | all | own workload | daily list | none |

# 5. Data model
Eloquent models and migrations. All tables: id (ULID), created_at, updated_at, created_by, updated_by. Imported tables also have legacy_id and import_run_id. Use soft deletes (archived_at) instead of hard deletes for clinical and financial records. Money is integer centavos. Field names below are camelCase for readability; use snake_case columns.

- Branch: name, address, phone, email, active
- ClinicSettings (per branch): clinicName, logo, address, contact phone, TIN, vatRegistered (default false), vatRate (default 12), receiptFooter, sessionTimeoutMinutes (15), discountApprovalThreshold, frontDeskCanViewAttachments (default true), smsProvider (SEMAPHORE), smsApiKey (encrypted cast), smsSenderName, careReminderOffsetsDays [7, 1, 0], appointmentReminderOffsetsDays [1, 0], reminderSendTime (07:00), quietHoursStart (20:00), quietHoursEnd (08:00), missedDoseFollowUpDays [3, 14], monthlySmsBudget, privacyNoticeText
- User: name, email, password (hashed), role, branchIds, active, two-factor columns from Fortify, mustChangePassword, lastLoginAt, failedLoginCount, lockedUntil
- Owner: fullName, mobile, email, address, preferredChannel (SMS, EMAIL, BOTH; default SMS), secondaryContactName, secondaryContactMobile, notes, smsOptOutAt, anonymisedAt
- ConsentRecord: ownerId, type (DATA_PROCESSING, REMINDERS), given, recordedAt, recordedById, method (PAPER_FORM, VERBAL, ONLINE, IMPORTED)
- Pet: ownerId, name, species (DOG, CAT, BIRD, RABBIT, OTHER), speciesOther, breed, sex (MALE, FEMALE, UNKNOWN), neutered, dateOfBirth, dateOfBirthEstimated, colourMarkings, microchipNumber (unique when present), photoPath, alerts, allergies, status (ACTIVE, DECEASED, TRANSFERRED), statusDate
- WeightRecord: petId, recordedAt, weightKg, recordedById
- ServiceType: name, category (CONSULT, VACCINE, DEWORMING, PARASITE, SURGERY, LAB, GROOMING, BOARDING, OTHER), defaultDurationMinutes, price, active
- Appointment: branchId, vetId, room, ownerId, petId, serviceTypeId, startsAt, durationMinutes, source (PHONE, WALK_IN, ONLINE, REMINDER_LINK), status (REQUESTED, BOOKED, CONFIRMED, CHECKED_IN, IN_CONSULTATION, DONE, NO_SHOW, CANCELLED), queueNumber, notes, cancelReason
- BookingRequest (public form or reminder link): ownerName, mobile, email, petName, species, preferredDate, preferredTime, reason, reminderId, status (NEW, CONFIRMED, DECLINED), handledById, appointmentId
- Visit: branchId, petId, appointmentId, vetId, startedAt, reason, weightKg, temperatureC, heartRate, respiratoryRate, subjective, objective, assessment, plan, followUpDate, status (OPEN, SIGNED), signedAt, signedById, imported
- Diagnosis: visitId, text
- ProcedureDone: visitId, serviceTypeId, quantity, notes
- VisitAddendum: visitId, authorId, text, createdAt (append only)
- LabPanelTemplate: name (for example CBC, Blood chemistry, Urinalysis), species, analytes (list of name, unit, referenceLow, referenceHigh, displayOrder), active. Ship CBC, blood chemistry and urinalysis templates with analyte names and units only; reference ranges are entered by the clinic per species, never hardcoded.
- LabPanel: visitId, petId, templateId, resultDate, attachmentId, notes, enteredById
- LabResult: panelId (or visitId for a single test), testName, value, unit, referenceLow, referenceHigh, abnormal (LOW, NORMAL, HIGH)
- Attachment: petId, ownerId, visitId, labPanelId, type (LAB_REPORT, XRAY, ULTRASOUND, PHOTO, CONSENT_FORM, OTHER), title, documentDate, disk, path, fileName, mimeType, sizeBytes, sha256, encrypted, uploadedById. Allow pdf, jpg, png, heic; max 25 MB; check the real file type, not only the extension.
- VaccineProduct: name, manufacturer, species, kind (VACCINE, DEWORMING, FLEA_TICK), defaultIntervalDays, inventoryItemId
- CareRecord: petId, visitId, vaccineProductId, kind, lotNumber, expiryDate, givenAt, givenById, nextDueDate, noFollowUp, followUpReason
- Reminder: ownerId, petId, kind (CARE_DUE, CARE_MISSED, APPOINTMENT, BOOKING_CONFIRMATION), relatedId, offsetDays, channel (SMS, EMAIL), scheduledFor, status (SCHEDULED, QUEUED, SENT, FAILED, REFUNDED, CANCELLED), sentAt, providerMessageId, providerStatus, credits, error, attempts, responseTokenHash, responseStatus (NONE, CONFIRMED, RESCHEDULE_REQUESTED, DONE_ELSEWHERE, OPTED_OUT, CALLED_NO_ANSWER, CALLED_CONFIRMED), respondedAt, handledById
- InventoryItem: branchId, name, category (DRUG, VACCINE, FOOD, SUPPLY), unit, strengthValue, strengthUnit (for example mg per tablet, mg per ml), doseMgPerKgMin, doseMgPerKgMax, costPrice, sellingPrice, reorderLevel, supplier, isControlled, active
- StockBatch: itemId, lotNumber, expiryDate, quantityOnHand, receivedAt, costPrice
- StockMovement: itemId, batchId, type (RECEIVE, DISPENSE, ADJUST, EXPIRED, TRANSFER_OUT, TRANSFER_IN, IMPORT), quantity, reason, visitId, prescriptionId, userId
- ControlledDrugLog: itemId, batchId, quantity, petId, visitId, usedById, reason, balanceAfter (append only)
- Prescription: visitId, petId, vetId, itemId, weightUsedKg, suggestedDose, dose, doseUnit, frequency, route, durationDays, quantity, instructions, dispensedAt, dispensedById
- Invoice: branchId, number (per branch, yearly sequence, for example INV-2027-000123, generated inside a transaction with a row lock so numbers never repeat; imported invoices keep their original number), issuedAt, ownerId, petId, visitId, subtotal, discountTotal, vatAmount, total, amountPaid, balance, status (DRAFT, UNPAID, PARTLY_PAID, PAID, VOID), voidReason, voidedById, imported
- InvoiceLine: invoiceId, sourceType (SERVICE, ITEM, MANUAL), sourceId, petId, description, quantity, unitPrice, discount, lineTotal
- DiscountApproval: invoiceId, requestedById, approvedById, amount, status (PENDING, APPROVED, REJECTED)
- Payment: invoiceId, paidAt, amount, method (CASH, CARD, GCASH, MAYA, BANK_TRANSFER, OTHER), reference, receivedById
- Refund: paymentId, amount, reason, approvedById, refundedAt
- ImportRun: source, startedById, mappingProfile (json), mode (DRY_RUN, LIVE), status (RUNNING, DONE, FAILED, ROLLED_BACK), countsBySource (json), countsImported (json), errors (json), startedAt, finishedAt, rolledBackAt
- DataRequest: ownerId, type (EXPORT, CORRECTION, ANONYMISE), status, handledById, notes, completedAt
- AccessLog: userId, role, action (VIEW, CREATE, UPDATE, DELETE, PRINT, EXPORT, UPLOAD, DOWNLOAD, IMPORT, LOGIN, LOGIN_FAILED, LOGOUT), entityType, entityId, ownerId, at, ipAddress, userAgent, details (json), previousHash, rowHash. Append only: the model refuses updates and deletes; a MySQL trigger (BEFORE UPDATE and BEFORE DELETE, SIGNAL SQLSTATE 45000) blocks them in the database. Each row also stores a hash chained to the previous row, and php artisan accesslog:verify reports any break, so tampering is detectable even where the host does not allow triggers.

This is part B of the spec. Append it, unchanged, to SPEC.md after part A. Then build ONLY Milestone 0 from section 10. Do not ask me questions. Where something is unclear, follow section 3 (Assumptions), make a sensible choice, and record it in DECISIONS.md.

# 6. Features and acceptance criteria

## 6.1 Owner and pet profiles (MVP)
- Search by owner name, mobile, pet name or microchip; results in under 1 second with 50,000 pets (add the indexes this needs).
- One owner, many pets; second contact per owner.
- Pet header shows photo, age, latest weight, alerts and allergies in a warning banner, and vaccine status (up to date, due soon, overdue).
- Weight history list and a simple line chart.
- Registration form shows the privacy notice and records both consents with method and date; reminders are never sent without reminder consent.
- Setting a pet to DECEASED or TRANSFERRED cancels its future reminders and appointments after confirmation.

## 6.2 Owner profile page (MVP, the clinic's main screen)
- One click on an owner anywhere (search result, calendar, queue, invoice, reminders board) opens the owner profile page. Everything below is on that one screen, with no further navigation needed. Loads in under 1.5 seconds for an owner with 5 pets and 10 years of history (eager-load relations, paginate or lazy-load long lists with Livewire).
- Header: owner name, mobile, email, address, reminder channel, consent status, and total balance owed (highlighted when above zero). Quick actions: new appointment, new visit, take payment, upload PDF.
- Pets: one card per pet (tabs on narrow screens) with photo, species, breed, age, latest weight, alerts, vaccine status and next dose due. Deceased and transferred pets are greyed at the end. Selecting a pet filters the medical section; an All pets option shows everything.
- Billing section: every invoice for this owner, newest first, with date, invoice number, pet, total charged, amount paid, balance and status. A totals row shows total charged, total paid and current balance. Clicking an invoice expands its lines and payments in place, with print and email receipt buttons. Includes imported invoices from the old system.
- Medical records section: for the selected pet, newest first: visits (date, vet, reason, diagnoses), vaccines and preventive care with next due dates, lab panels such as CBC, prescriptions, and uploaded files. Filter by type and date range. Expand a visit in place to read its notes, per role permissions.
- Lab panels: CBC and other panels show as a grid of analyte, value, unit and reference range, with values outside the range highlighted. A compare view shows the same panel's results across dates side by side.
- PDF uploads: drag and drop on the owner page, a pet card or a visit (Livewire file uploads). Staff choose the pet, the visit (defaults to the latest), the type (lab report, X-ray, ultrasound, photo, consent form, other), a date and a short title. A lab report PDF can be linked to a lab panel. PDFs open in the in-browser viewer and images in a lightbox, without downloading. Upload, view and download are each written to the access log.
- For ADMIN only, a Recent access panel shows who opened this owner's records and when, from the access log.
- Every opening of the page writes a VIEW row to the access log.

## 6.3 Medical records (MVP)
- Pet timeline of visits, vaccinations, prescriptions, lab panels and attachments, newest first, filterable by type.
- Visit form: vitals, SOAP notes, diagnoses, procedures, lab panels, follow-up date. Autosave every 10 seconds.
- Lab entry uses the panel templates: pick CBC, enter values in a grid, abnormal flags computed from the clinic's reference ranges for that species.
- Vet signs the visit. Signed visits are read only; corrections are addenda shown under the original with author and time.
- Saving a visit with a weight adds a WeightRecord.
- Files are served only through a controller that checks the Policy, decrypts if needed and streams the file, reached by temporary signed routes that expire within 5 minutes.

## 6.4 Vaccines, preventive care and reminders (MVP; owners never need an app)
- At the visit, the vet or front desk sets the next dose for every vaccine, deworming or flea and tick treatment given, before the owner leaves. The next due date is prefilled from the product's interval and editable. A visit cannot be signed until each care item has a next due date or is marked no follow-up with a reason.
- Recording a care item deducts it from stock and adds it to the visit's invoice.
- A scheduled command runs at the reminder send time (default 07:00 Asia/Manila). It finds doses due in 7 days, in 1 day and today, and appointments tomorrow and today, and queues the reminders. No texts go out during quiet hours.
- Channel: SMS first. Email is sent when the owner chose email or both, has no valid mobile, or the SMS still fails after 3 retries.
- Message: clinic sender name, owner first name, pet name, the item due, the date, a short reply link and the clinic phone. Keep each SMS within 160 characters (one credit); show the character count in the template editor.
- Replies: Semaphore's API sends texts and reports their status but does not receive replies. So each reminder includes a short link to a public reply page. The link carries a random single-use token (store only its hash) that expires 14 days after the due date. The page needs no login and shows only the pet's name, the item, the date and the clinic's details. Buttons: Confirm, Reschedule (pick from open slots or ask for a callback, which creates a BookingRequest), Already done elsewhere, and Stop reminders. Rate limit the page and log every response.
- Keep the SmsProvider interface ready for inbound messages (an optional webhook handler that maps replies such as YES or RESCHED to the same response statuses), so a two-way SMS provider can be added later without changing the rest of the system.
- Front desk reminders board: today's and tomorrow's due list with sent status, delivery status, response and last action. A No response filter lists owners who have not answered by 1 day before, so staff can call. One click marks called and confirmed, called no answer, or rescheduled.
- Delivery status: a scheduled command polls the provider every 15 minutes for messages sent in the last 48 hours, within the provider's rate limits, and updates status. Failed messages are retried, then fall back to email and are flagged on the board.
- Missed doses: if no matching care record exists 3 days after the due date, send one follow-up text and flag the pet as overdue on the board, the Today dashboard and the owner profile page. Send a second follow-up at 14 days, then stop.
- Reminders stop when the dose is recorded, the pet is deceased or transferred, reminder consent is withdrawn, or the owner taps Stop reminders.
- Settings (ADMIN): SMS provider, API key (encrypted cast, never shown again after saving, never logged), sender name, offsets, send time, quiet hours, follow-up days, message templates with placeholders, and a monthly SMS budget with a warning at 80% and sending paused at 100% until an admin raises it.
- SemaphoreSmsProvider: build it from Semaphore's current API documentation at build time (send endpoint, single-message status endpoint, statuses, rate limits, sender name parameter). Wrap all calls with retries and backoff, and keep the API key on the server only. Never send to a number without reminder consent.
- Printable and emailable vaccination certificate PDF with clinic details, pet details, vaccine, lot number, date given, next due date and vet name.

## 6.5 Appointments (MVP)
- Day and week calendar with a column per vet; drag to move; colour by status.
- Book, move, cancel with reason; overlapping bookings for the same vet are blocked unless overridden by ADMIN.
- Walk-in queue with queue numbers; check-in moves the pet into the vet's queue and creates an OPEN visit.
- Public booking request page (no login, rate limited, with a honeypot field against spam): owner submits details; front desk confirms into an appointment or declines, and the owner is notified by SMS.
- No-show count shown on the owner profile page.

## 6.6 Prescriptions and inventory (MVP)
- Prescribe from active inventory drugs. Suggested dose = latest weight x dose per kg, shown with the weight used and its date. If the latest weight is older than 30 days, warn. The vet must confirm or change the dose; never auto-submit.
- Printable prescription and owner instructions.
- Dispensing deducts stock first from the batch expiring soonest (inside a database transaction) and adds the item to the invoice.
- Receive stock by batch with lot number, expiry and cost. Manual adjustments need a reason.
- Daily scheduled command flags items below reorder level and batches expiring within 60 days; dashboard list for ADMIN.
- Controlled items: every use writes a ControlledDrugLog row; ADMIN can view and export the log.

## 6.7 Billing (MVP)
- Procedures, care items, lab panels and dispensed items from a visit flow into a DRAFT invoice automatically.
- Front desk can add services, items or manual lines, apply discounts (above the threshold needs ADMIN approval), and finalise.
- Full or partial payments with method and reference; the balance shows on the owner profile page.
- VAT computed only when vatRegistered is on.
- Receipt and invoice PDFs; print, or email to the owner.
- Void needs ADMIN and a reason; refunds need ADMIN approval. Voided invoices stay visible.
- End-of-day summary: totals by payment method, for cash count.

## 6.8 Staff accounts and access log (MVP)
- ADMIN creates, deactivates and resets staff accounts; no shared accounts.
- Lockout after 5 failed logins for 15 minutes; logout after the inactivity timeout.
- Every view, create, update, upload, download, print and export of owner, pet, visit, lab, attachment and invoice records writes an AccessLog row through one shared service called from middleware, Livewire components and controllers.
- ADMIN can filter the access log by user, date, owner, record and action, and export it to CSV (the export itself is logged).

## 6.9 Data migration from the current vendor (MVP)
- ADMIN import tool that accepts CSV, Excel (xlsx) or JSON files, plus a ZIP of attachment files referenced by file name or legacy id. Large imports run as queued jobs with a progress bar.
- Import order: owners, pets, weights, visits and diagnoses, care records with next due dates, lab results, attachments, invoices with lines, payments.
- Mapping screen per file: map source columns to fields, convert dates and money, map source codes (species, status, payment method) to ours. Save mappings as profiles so a fresh export can be re-imported.
- Dry run first: validate everything without writing and show a report with rows ok, errors per row, duplicates (by mobile, email and microchip, with a merge choice), and orphans such as a pet with no owner or a payment with no invoice.
- Live import keeps each source id in legacy_id, so running the same import again updates records instead of duplicating them.
- Imported visits are marked imported and treated as signed. Imported invoices keep their original numbers, totals and balances, and no receipts or reminders are sent for past items. Future due dates from the old system create scheduled reminders only for owners with reminder consent (imported consents use method IMPORTED and are listed for staff to confirm at the next visit).
- Reconciliation report after each run: record counts per type in the source versus imported, and the total outstanding balance in the source versus in the new system. These must match before go-live. Downloadable as PDF and CSV.
- ADMIN can roll back a whole import run before go-live.
- Export files are personal data: never commit them to the repository or copy them into htdocs, keep them in the clinic's storage only, and delete local copies after import. Document this in the README.

## 6.10 Owner portal (phase 2)
- Owner signs up with mobile or email verified by one-time code, linked to their existing Owner record by front desk.
- Sees own pets, visit summaries (not full SOAP notes), vaccine history, upcoming due dates, lab reports and invoices.
- Downloads vaccination certificates; books, moves and cancels appointments within clinic rules; updates own contact details and reminder preferences.
- Online payment left as an integration point (interface only).

## 6.11 Multi-branch (phase 2)
- Staff assigned to one or more branches and switch between them.
- Owners and pets shared across branches; schedules, stock, invoices, SMS budget and settings are per branch.
- Stock transfers between branches with TRANSFER_OUT and TRANSFER_IN movements.

## 6.12 Reports (phase 2)
- Visits per day and per vet; revenue by service category and payment method; unpaid balances with ageing; vaccines due next 30 days; reminder results (sent, confirmed, no response, missed doses that came back); SMS credits used per month; stock value and expiring batches; no-show rate; new owners per month.
- Date range and branch filters; CSV export (logged).

# 7. Hosting, data ownership, privacy and security

## 7.1 Clinic-owned hosting
- XAMPP is used only on the developer's computer, with fake data. Production never runs on XAMPP.
- Production: a clinic-owned server in Singapore with PHP 8.4, MySQL 8, Nginx or Apache with HTTPS, cron and a queue worker. Default: a VPS managed with Laravel Forge or Ploi. Document alternatives in HANDOVER.md: Laravel Cloud, or cPanel shared hosting with PHP 8.4, SSH and cron (with the shared-hosting queue setup from 2.2).
- Every production account (server, database, file storage, email service, SMS gateway, domain, Forge or Ploi) is created in the clinic's name and paid by the clinic. The developer is added as a team member with developer access that the clinic admin can remove at any time.
- No production data is stored on the developer's own computer or accounts. The developer works against a staging site that holds fake data only; production access is for deployment and support.
- Secrets live in the production .env on the server (or the host's secret settings), never in the repository. APP_KEY encrypts files and settings, so it is also kept in the clinic's password manager; losing it means losing the encrypted files. State this clearly in HANDOVER.md.
- Database: MySQL with daily backups. spatie/laravel-backup creates a nightly encrypted (password-protected) archive of the database and uploaded files and copies it to a separate clinic-owned storage bucket, keeping at least 30 days. Use the host's own snapshots too where offered. Backup failures email the clinic admin.
- File storage: private, never in the public folder, encrypted, served only through temporary signed routes that expire within 5 minutes.
- A documented restore procedure (php artisan commands plus steps), tested before go-live and then monthly, with a log of each test.
- HANDOVER.md lists every account, who owns it, how to remove the developer's access, how to deploy, and how to restore from backup, so another developer can take over.

## 7.2 Privacy and security (Philippine Data Privacy Act of 2012, RA 10173)
- Collect and store consent as in 6.1. Privacy notice on the registration form, booking page and reminder reply page; text editable in settings.
- Server-side Policies on every route, Livewire action and file download; tests prove each role cannot reach what the matrix denies.
- HTTPS only in production; APP_DEBUG=false; secure, httpOnly, same-site session cookies; Laravel CSRF protection; rate limiting on login, public forms and reply links; security headers (CSP, HSTS, X-Frame-Options, Referrer-Policy) through middleware.
- Encrypt two-factor secrets and the SMS API key with Laravel's encrypted casts, in addition to encryption at rest by the host.
- Never log personal data or message contents in application logs; the AccessLog is the only place that records who saw what.
- Owner data requests: ADMIN can export an owner's full data as a ZIP (JSON plus PDFs), correct fields, or anonymise (replace name, mobile, email, address with placeholders; keep clinical and financial records linked to an anonymous id).
- Seed and test data must be fake. Never use real names, numbers or addresses.
- SECURITY.md describes the breach response steps the clinic should follow, including notifying the National Privacy Commission when required, and notes that the clinic should confirm its obligations with its legal adviser.

# 8. Non-functional requirements
- Pages load in under 2 seconds on a normal clinic connection.
- Keyboard friendly forms; labels on every input; readable contrast.
- English UI; all text in Laravel language files so it can be translated later.
- Clean, consistent design: sidebar navigation (Today, Calendar, Owners and pets, Reminders, Inventory, Billing, Reports, Settings).

# 9. Working rules for you, Claude Code
- Build one milestone per request. Do not start the next milestone until I ask.
- At the end of each milestone: run migrations on a fresh database, Pint, Larastan, and all Pest tests, and fix failures. Update README.md and DECISIONS.md. Then stop and give me a short summary: what was built, how to try it on XAMPP, and anything I should check.
- Keep secrets in .env only; commit .env.example, never .env.
- Write seeders for every milestone so I can try it right away (fake data only).
- Never connect to production or use real clinic data while building.

# 10. Build order
- Milestone 0: Foundation. New Laravel 13 project with the Livewire starter kit, XAMPP setup steps in the README (section 2.1), MySQL and MariaDB compatible migrations for ALL entities in section 5, roles with Policies, Fortify two-factor for ADMIN, lockout and session timeout, branch and ClinicSettings, the access log service with trigger and hash chain, storage, SMS and email provider interfaces with log implementations, scheduler and queue setup (section 2.2), app layout and navigation, staff management, seeders with a user for each role, Pest setup with the test database, and a GitHub Actions workflow running Pint, Larastan and Pest against MySQL.
- Milestone 1: Owner and pet profiles, consents, weight history, search (6.1). Also the first version of the owner profile page (6.2): header and pet cards, opened by one click from search.
- Milestone 2: Appointments, walk-in queue, check-in, public booking request page (6.5).
- Milestone 3: Medical records, lab panel templates and CBC entry, signing and addenda, PDF uploads with encrypted storage and the in-browser viewer, pet timeline (6.3). Add the medical records section and uploads to the owner profile page.
- Milestone 4: Vaccines and preventive care, next dose at the visit, SemaphoreSmsProvider, the scheduled reminder command with reply links, the reminders board, delivery status checks, missed dose follow-ups, SMS budget, certificates (6.4).
- Milestone 5: Inventory, batches, dosing suggestion, prescriptions, dispensing, controlled drug log, alerts (6.6).
- Milestone 6: Billing, payments, receipts, voids, refunds, discount approval, end-of-day summary (6.7). Add the billing section and balance to the owner profile page.
- Milestone 7: Owner profile page complete (6.2): one click from everywhere, lab compare view, Recent access panel, performance target met with seeded long histories, browser tests for every role.
- Milestone 8: Data migration from the current vendor (6.9): import tool, mapping profiles, dry run, live import as queued jobs, reconciliation report, roll back. Test it with a realistic fake export.
- Milestone 9: Clinic-owned hosting and privacy hardening (7.1 and 7.2): staging and production setup guide for a Forge or Ploi managed VPS (plus notes for Laravel Cloud and cPanel), cron and queue worker, spatie/laravel-backup with a tested restore, data requests and anonymise, security headers and rate limits, full permission test suite, HANDOVER.md, SECURITY.md.
- Milestone 10: MVP polish: Today dashboard, error and empty states, accessibility pass, performance check with 50,000 seeded pets (section 8).
- Milestone 11: Owner portal (6.10).
- Milestone 12: Multi-branch (6.11).
- Milestone 13: Reports (6.12).
