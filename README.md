# FurCare Vet Records

Veterinary clinic records system for a small clinic in the Philippines: owner and pet profiles, medical records, vaccine reminders by SMS, appointments, inventory and billing. The full specification is in [SPEC.md](SPEC.md); choices made where the spec was open are in [DECISIONS.md](DECISIONS.md).

**Status: Milestones 0–3 (foundation; owners and pets; appointments; medical records).** Sign-in with roles, the permission matrix, staff accounts, clinic settings, the access log, the database schema for every entity, the file, SMS and email plumbing, and the scheduler. The clinic features arrive milestone by milestone (SPEC section 10); their menu items already exist and say which milestone builds them.

Stack: PHP 8.4, Laravel 13, Livewire 4 with Flux, Tailwind CSS, MySQL 8 in production, MariaDB on XAMPP, Pest.

---

## 1. Set up on Windows with XAMPP (development)

XAMPP is for development only, with fake data. Production never runs on XAMPP.

### 1.1 Install the tools

- **PHP 8.4 or 8.3.** XAMPP 8.4 ships PHP 8.4. If your XAMPP has an older PHP, install PHP 8.4 separately (`winget install PHP.PHP.NTS.8.4`) and keep using XAMPP for MariaDB.
- **Composer** (getcomposer.org), **Node.js 22+**, and **Git**.
- Check in a new terminal:

  ```powershell
  php -v
  composer --version
  node -v
  ```

### 1.2 Configure php.ini

Open the php.ini that `php --ini` reports, and the one Apache uses (on this machine `C:\xampp\php84\php.ini`), and:

- Enable these extensions (remove the leading `;`): `curl`, `fileinfo`, `gd`, `intl`, `mbstring`, `openssl`, `pdo_mysql`, `sodium`, `zip`, `bcmath`.
- Set:

  ```ini
  upload_max_filesize = 30M
  post_max_size = 35M
  memory_limit = 512M
  date.timezone = Asia/Manila
  ```

### 1.3 Project in htdocs, served safely through Apache

The project lives in `C:\xampp\htdocs\clinic_furcare`, but Apache **never serves the project folder itself**: it holds `.env` (database password, app key) and all the code.

- `C:\xampp\htdocs\clinic_furcare\.htaccess` contains `Require all denied`, so every file in the project root returns 403 Forbidden.
- `C:\xampp\apache\conf\extra\httpd-furcare.conf` (included at the end of the XAMPP section of `httpd.conf`) maps http://localhost/clinic_furcare to the project's `public` folder only, for this computer only (`Require local`):

  ```apache
  Alias /clinic_furcare "C:/xampp/htdocs/clinic_furcare/public"
  <Directory "C:/xampp/htdocs/clinic_furcare/public">
      Options -Indexes +FollowSymLinks
      AllowOverride None
      Require local
      DirectoryIndex index.php
      FallbackResource /clinic_furcare/index.php
      SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1
  </Directory>
  ```

- Apache must run **PHP 8.3 or newer**. On this machine Apache uses the official PHP 8.4 Thread Safe build (VS17 x64, matching Apache Lounge VS17) in `C:\xampp\php84`, with its own `C:\xampp\php84\php.ini`. In `C:\xampp\apache\conf\extra\httpd-xampp.conf` the `LoadFile`, `LoadModule php_module`, `PHPINIDir` and `PHPRC` lines point to `C:/xampp/php84`. XAMPP's original PHP 8.2 is still in `C:\xampp\php`; the original config files are in `C:\xampp\apache\conf\backup-before-php84` (copy them back and restart Apache to undo).
- After changing Apache's config, restart Apache in the XAMPP Control Panel (**Stop**, then **Start**).

### 1.4 Create the databases

Start MySQL in the XAMPP Control Panel. Then in phpMyAdmin (SQL tab) or `C:\xampp\mysql\bin\mysql.exe -u root`, run (choose your own password):

```sql
CREATE DATABASE vetrecords CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE vetrecords_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'vetrecords'@'localhost' IDENTIFIED BY 'choose-a-password';
CREATE USER 'vetrecords'@'127.0.0.1' IDENTIFIED BY 'choose-a-password';
GRANT ALL PRIVILEGES ON vetrecords.* TO 'vetrecords'@'localhost', 'vetrecords'@'127.0.0.1';
GRANT ALL PRIVILEGES ON vetrecords_test.* TO 'vetrecords'@'localhost', 'vetrecords'@'127.0.0.1';
FLUSH PRIVILEGES;
```

Use this dedicated user, not `root` with no password. If MySQL reports `Read page with wrong checksum` on `mysql.db`, back up `C:\xampp\mysql\data\mysql\db.*` and run `REPAIR TABLE mysql.db;` as root.

### 1.5 Install and run

```powershell
cd C:\xampp\htdocs\clinic_furcare
composer install
npm install
npm run build
copy .env.example .env
php artisan key:generate
```

Edit `.env`: set `DB_PASSWORD` to the password above, `APP_URL=http://localhost/clinic_furcare` and `DB_DUMP_BINARY_PATH=C:\xampp\mysql\bin`. Save `.env` as UTF-8 **without** a byte-order mark (Notepad: "UTF-8", not "UTF-8 with BOM"). Keep `MAIL_MAILER=log` and `SMS_PROVIDER=log`, so nothing real is sent. Then:

```powershell
php artisan migrate:fresh --seed
```

Start **Apache** and **MySQL** in the XAMPP Control Panel and open **http://localhost/clinic_furcare**. That is the public clinic landing page; its details (clinic name, address, phone, tagline, services and opening hours) all come from the database (`clinic_settings`, `branches`, `service_types` where `show_on_website` is on, and `branch_hours`). Its **Staff log in** button opens the app's log-in page. Nothing else needs to be running.

Without Apache you can also run `php artisan serve` and open http://localhost:8000.

### 1.6 Demo accounts (fake, development only)

All use the password `FurCareDemo!2026` (set in `database/seeders/StaffSeeder.php`).

| Email | Role | Notes |
| --- | --- | --- |
| admin@example.test | Clinic admin | Must turn on two-step login at first sign-in: have an authenticator app ready (Google Authenticator, Microsoft Authenticator, 1Password…). |
| vet@example.test, vet2@example.test | Veterinarian | |
| frontdesk@example.test | Front desk | |

Texts and emails that would have been sent appear in `storage/logs/sms.log` and `storage/logs/mail.log`.

### 1.7 Scheduler and queue on Windows

For development, run these in two extra terminals:

```powershell
php artisan schedule:work
php artisan queue:work
```

Or let Windows run the scheduler every minute: open **Task Scheduler** › **Create Task**:

- Trigger: Daily, repeat every 1 minute for a duration of Indefinitely.
- Action: Start a program. Program: the full path of `php.exe` (on this machine: `C:\xampp\php84\php.exe`). Arguments: `artisan schedule:run`. Start in: `C:\xampp\htdocs\clinic_furcare`.

Useful commands:

```powershell
php artisan schedule:list           # the full timetable
php artisan reminders:send --dry-run  # who would be texted today, without sending
php artisan accesslog:verify        # check the access log hash chain
```

### 1.8 Tests and checks

The tests use the `vetrecords_test` database (MariaDB/MySQL, never SQLite, so triggers and JSON behave as in production).

```powershell
composer test          # Pint check, Larastan, then all Pest tests
php artisan test       # Pest only
composer lint          # fix code style with Pint
composer types:check   # Larastan (level 6)
```

GitHub Actions (`.github/workflows/tests.yml`) runs Pint, Larastan and Pest against MySQL 8 on every push and pull request.

---

## 2. Production server (summary)

Full staging and production steps are in docs/HOSTING.md, with HANDOVER.md (accounts, access, restore log) and SECURITY.md (privacy and breach steps). In short:

- A clinic-owned server in Singapore with PHP 8.4, MySQL 8, HTTPS, cron and a queue worker. Default: a VPS managed with Laravel Forge or Ploi. Every account (server, database, storage, email, SMS, domain) is in the clinic's name; the developer is a removable team member.
- `.env` lives on the server only: `APP_ENV=production`, `APP_DEBUG=false`, `DB_CONNECTION=mysql`, `SESSION_SECURE_COOKIE=true`, `MAIL_MAILER=smtp`, `SMS_PROVIDER=semaphore`, `BACKUP_ARCHIVE_PASSWORD` set. **Keep APP_KEY in the clinic's password manager: it encrypts uploaded files and settings, and losing it means losing them.**
- MySQL 8 with binary logging needs `log_bin_trust_function_creators=1` (or a user with privileges to create triggers) for the access log migration. If the host refuses triggers entirely, set `ACCESS_LOG_TRIGGERS=false`; the hash chain still detects tampering.
- **Cron**, one line:

  ```
  * * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
  ```

- **Queue worker** on a VPS, managed by Supervisor:

  ```ini
  [program:vetrecords-queue]
  command=php /path/to/app/artisan queue:work --sleep=3 --tries=3 --max-time=3600
  autostart=true
  autorestart=true
  stopwaitsecs=3600
  user=forge
  ```

- **Shared hosting without Supervisor:** set `QUEUE_RUN_FROM_SCHEDULER=true`; the scheduler then starts `queue:work --stop-when-empty` every minute.
- Seeders refuse to run in production; production starts with a real branch and admin created by hand (steps in HANDOVER.md, Milestone 9).

## 3. Data from the old system: personal data rules

Exports from the clinic's current vendor contain personal data (RA 10173):

- Never commit them to this repository and never copy them into htdocs or any web folder.
- Keep them in the clinic's own storage only. Import them on the clinic's server, not on a developer's computer.
- Delete any local copies after the import.

The import tool is built in Milestone 8.

## 4. Where things are

| Area | Location |
| --- | --- |
| Permission matrix (SPEC 4) | `app/Auth/Permissions.php`, plus model Policies in `app/Policies` |
| Access log writer and verifier | `app/Services/AccessLogger.php`, `app/Services/AccessLogVerifier.php`, `php artisan accesslog:verify` |
| Encrypted file storage | `app/Services/Files/FileVault.php` |
| SMS provider interface | `app/Services/Sms/` (`LogSmsProvider` now; Semaphore in Milestone 4) |
| Scheduler | `routes/console.php` |
| Login security (lockout, 2FA, timeout) | `app/Actions/Fortify/AuthenticateStaff.php`, `app/Http/Middleware/` |
| Public landing page | `app/Http/Controllers/LandingController.php`, `resources/views/landing.blade.php`, `public/css/landing.css` |
| Staff, settings and access log screens | `resources/views/pages/admin/` |
| UI text | `lang/en/vet.php` |
| App settings | `config/vet.php` |

## 5. Trying each milestone

Reset the demo data at any time with `php artisan migrate:fresh --seed` (deletes everything in the `vetrecords` database and reloads fake data).

### Milestone 1: Owners and pets

1. Sign in (for example `frontdesk@example.test`) and open **Owners and pets**.
2. Search by owner name or surname, mobile (`0900 000 1005`), pet name (`Bantay`) or microchip (`000000000000001`). One click on a result opens the owner page.
3. **Register owner**: read the privacy notice, tick the consents, choose how consent was given, and optionally add the first pet.
4. On the owner page: edit details, update consent (the history is kept), add or edit pets (with photo), open **Weight history** to add a weight and see the chart, and **Change status** to mark a pet deceased or transferred (this cancels its future reminders and appointments).
5. As admin, **Access log** shows a VIEW row for every owner page you opened.

### Milestone 2: Appointments, walk-in queue and online booking

1. **Calendar** shows today with a column per vet. Use Day/Week, the arrows and **Today** to move around. Colours show status (legend at the bottom).
2. Click an empty slot (or **New appointment**) to book: search the owner, choose pet, vet, service and time. Booking over another appointment of the same vet shows a warning; only an admin sees the override tick box.
3. Drag an appointment to another time or vet to move it. Click it to confirm, check in, mark no-show or cancel (a reason is required).
4. **Walk-in queue** shows today's queue numbers: waiting, in consultation and done, plus expected appointments with a **Check in** button. **Add walk-in** searches the pet and gives the next number.
5. Open `http://localhost/clinic_furcare/book` (no login) to send a booking request. Front desk sees it under **Calendar → Booking requests** and confirms it into an appointment (new or matching owner) or declines it. The "SMS" is written to `storage/logs/sms.log` instead of being sent.
6. On an owner page, **New appointment** opens the calendar with that owner already chosen.

### Milestone 3: Medical records, lab results and files

1. Sign in as `vet@example.test`. Open **Walk-in queue** and click **Open visit** next to a waiting pet, or open an owner and click **New visit**.
2. Fill in vitals and the SOAP notes. The page saves by itself every 10 seconds ("Saved 10:42:13"). A weight entered here also appears in the pet's weight history.
3. Add diagnoses and procedures. **Add lab panel** opens the CBC grid: type results and the Low/High flag appears as you type.
4. **Sign visit** makes it read only. After signing, use **Add addendum** for corrections.
5. On the owner page, **Medical records** lists visits, lab panels and files for each pet, newest first, with a filter. **Upload PDF** adds a file (stored encrypted); click it to open the in-browser viewer.
6. As admin, **Lab templates** is where the clinic enters its own reference ranges for dogs and cats. The demo ranges are sample numbers only.
7. Sign in as `frontdesk@example.test` and open a visit: only the reason is shown.

### Milestone 4: Vaccines, SMS reminders and certificates

1. Sign in as `vet@example.test` and open a visit. Under **Vaccines and care** click **Add vaccine or treatment**, pick a product: the next due date fills in from the product's interval (you can change it). A visit cannot be signed while any item has no next due date (or "No follow-up needed" with a reason).
2. **Print certificate** on the visit opens the pet's vaccination certificate as a PDF.
3. Sign in as `frontdesk@example.test` and open **Reminders**: due today, due tomorrow, **No response** (owners to call), missed doses, and failed or held texts. The **…** menu records a call result.
4. Run the reminder job by hand: `php artisan reminders:send --dry-run` lists who would be texted; `php artisan reminders:send` plans and "sends" them. With `SMS_PROVIDER=log` nothing is sent; each text is written to `storage/logs/sms.log` instead. Open the `/r/...` link from that file to see the owner's reply page. Texts are never sent during quiet hours (20:00 to 08:00).
5. As admin (two-step login), **SMS and reminders** holds the Semaphore API key (saved encrypted, never shown again), the sender name, reminder days, quiet hours, the monthly budget and the message templates with a live 160-character count. **Vaccine products** is the list of products and their intervals.

Going live with Semaphore: get an API key and an approved sender name at semaphore.co, enter both under **SMS and reminders**, set `SMS_PROVIDER=semaphore` in `.env`, and make sure the scheduler runs every minute (section 1.7). Semaphore cannot receive replies, so owners answer through the reply link.

### Milestone 5: Inventory, prescriptions and dispensing

1. Sign in as `vet@example.test`, open a visit and click **Prescribe**. Pick a drug: the box shows the weight used and its date (with a warning if it is more than 30 days old) and the suggested dose range. The dose stays empty until you type it or click **Use … mg**, and you must tick **I checked the dose**. The quantity shows a suggestion for the whole course.
2. **Print** on a prescription opens the prescription with the owner's instructions as a PDF.
3. Sign in as `frontdesk@example.test`, open the same visit and click **Dispense**: stock is taken from the batch that expires first.
4. **Inventory** lists every item with usable stock, reorder level and next expiry. Click an item name to see its batches and recent movements.
5. As admin: add items, **Receive stock** (lot, expiry, cost), **Adjust** a batch (a reason is required), write off expired batches. The yellow **Stock alerts** box lists items below their reorder level and batches expiring within 60 days. **Controlled drug log** lists every use of controlled items, with a CSV export.
6. `php artisan inventory:check-stock` runs the daily stock check by hand.
7. Under **Vaccine products**, link a product to its stock item so each dose given uses one unit.

The demo dose ranges are sample numbers for trying the app only. Enter the clinic's own ranges before real use.

### Milestone 6: Billing, payments and receipts

1. Sign in as `vet@example.test`, sign a visit: a draft invoice is filled in from the visit (consultation, procedures, lab panels, vaccines, dispensed medicines). **Invoice** at the top of the visit opens it.
2. Sign in as `frontdesk@example.test` and open **Billing**. Drafts come first. On a draft you can change quantities, prices and discounts, add a service, a counter item (food, supplies) or any other line, then **Finalise**: it gets the next number (INV-2026-000123) and its lines are locked.
3. **Take payment** records cash, card, GCash, Maya, bank transfer or other (a reference is required except for cash and other). Partial payments are fine; the status moves from Unpaid to Partly paid to Paid.
4. **Receipt** prints an acknowledgement receipt PDF (not a BIR official receipt); **Email** sends it to the owner (written to the mail log in development).
5. A discount above the approval amount (₱500 in the demo settings) needs an admin: front desk asks, and the admin approves on the invoice or from the list on **Billing**. The demo has one waiting.
6. As admin: **Refund** a payment (with a reason) and **Void** an invoice (with a reason, after refunding its payments). Voided invoices stay visible, crossed out.
7. **End of day** totals payments and refunds by method for the cash count.
8. The owner page lists every invoice with charged, paid and balance totals; click one to see its lines and payments and to print or email receipts.
9. Under **Lab templates**, each panel has a price used on invoices.

### Milestone 7: The owner page, complete

1. Open any owner from search, the calendar, the queue, the reminders board, the billing list or an invoice: one click gets to the owner page.
2. **Medical records** has an **All pets** option, a type filter and a date range. Click the arrow on a visit to read its notes in place (front desk only sees the reason); click the arrow on a lab panel to see the analyte grid with out-of-range values in red, then **Compare over time** to see the same panel across dates side by side.
3. Drag a PDF or photo from your computer onto the medical records area: the upload form opens with the file attached.
4. **Take payment** (front desk and admin) opens the owner's oldest unpaid invoice; the **Billing** section lists every invoice with totals.
5. As admin, **Recent access** at the bottom lists who opened this owner's records and when.

### Milestone 8: Importing data from the old system

1. Run `php artisan import:sample` to write a **fake** export (CSV files and `attachments.zip`) to `storage/app/private/sample-export`. It has odd column names, `d/m/Y` dates, amounts like `₱1,500.00`, a duplicate owner, an orphan pet, an impossible date and a payment with no invoice, so you can see every kind of report line.
2. Sign in as `admin@example.test` and open **Import old data**. Choose the files (one per record type; use only the ones you have) and the ZIP, then **Read the files**.
3. Check the **column matching**: the tool guesses from the column names. For the sample set **Dates look like** to `31/03/2026`. Words such as Canine, Feline or GCash are matched to ours below; change any you disagree with. **Save mapping** keeps the setup so a fresh export can be re-imported later.
4. **Check the files (dry run)** reads everything and writes nothing. The report shows rows per record type, rows that failed (with the row number, never the data), possible duplicates, orphans (a pet with no owner, a payment with no invoice) and the outstanding-balance reconciliation.
5. **Import for real** is enabled after a good dry run. It runs as a background job with a progress bar, so a queue worker must be running: `php artisan queue:work --stop-when-empty`. Running it again updates the same records (each keeps its old-system id) instead of duplicating them.
6. Download the reconciliation as **CSV** or **PDF**. The outstanding balance must match before go-live. Imported owners with a consent column get consent records marked IMPORTED, to be confirmed with the owner at the next visit.
7. **Roll back this import** removes everything the run created (only before the clinic starts using the system). **Delete the uploaded files** when you are done.

Export files are personal data: keep them only in `storage/app/private/imports` (never commit them or copy them into `htdocs`), and delete them after the import. Large ZIPs may need `upload_max_filesize` and `post_max_size` raised in `php.ini`.

### Milestone 9: Hosting, backups and privacy

1. Read `docs/HOSTING.md` (Forge or Ploi setup, staging, deploy script, cron, queue worker, backups, restore, Laravel Cloud and cPanel notes), `HANDOVER.md` and `SECURITY.md`.
2. As admin, **Data requests**: record an owner's request, then **Download ZIP** (data.json plus their files), open the owner to correct details, or **Anonymise** (name, mobile, email, address and notes are replaced; pets, visits and invoices stay linked).
3. Backups: on XAMPP set `DB_DUMP_BINARY_PATH=C:\xampp\mysql\bin` and `BACKUP_DB_CONNECTION=mysql` in `.env`, then `php artisan backup:run --only-db`. `php artisan backup:restore-test` opens the newest archive and checks it; add `--load` to also load it into a scratch database (the app's database user needs access to that one database, see docs/HOSTING.md section 7). Results are appended to `storage/logs/restore-tests.log`.
4. Every response carries security headers (CSP, X-Frame-Options, Referrer-Policy, HSTS on HTTPS). A test fails if any route outside a short public list is reachable without signing in.

### Milestone 10: Today dashboard and polish

1. **Today** is the home page. It shows, for your role: appointments today (a vet sees their own), who is waiting, online booking requests, overdue pets and owners to call, unpaid invoices and drafts, what was collected today, discounts waiting for approval, and your open visits. Admins also see stock alerts and the SMS budget warning. Every tile opens the matching page and the page refreshes itself every minute.
2. Error pages (403, 404, 419, 429, 500, 503) are friendly and never show personal data. Keyboard users get a **Skip to main content** link, labelled inputs and visible focus.
3. Performance: `php artisan db:seed --class=PerformanceSeeder` adds about 20,000 owners, 50,000 pets, 50,000 visits and 50,000 vaccinations (fake). `php artisan perf:check` then times search, the owner page, the timeline, Today, Billing and Reminders against the limits (2 s, owner page 1.5 s). Use a throw-away database and reset with `php artisan migrate:fresh --seed`. With 50,000 pets the slowest check took about 130 ms.

### Milestone 11: Owner portal

1. Front desk opens an owner and presses **Enable owner portal** (the owner needs a mobile number or email on file).
2. The owner goes to `/portal/login`, enters that mobile or email and gets a 6-digit code (by SMS or email; valid 10 minutes, 5 tries). On the demo site the code is also shown on the page, because no real SMS is sent. The demo seed enables the portal for two owners: sign in with `0900 000 1002` (two pets) or `0900 000 1004`.
3. The owner sees their own pets and vaccine status, upcoming appointments (can cancel more than 24 hours ahead, or ask for a new one), vaccine history and the vaccination certificate PDF, visit summaries (date, reason, vet and diagnosis, never the SOAP notes), lab reports, invoices (PDF), and can update email, address and reminder preferences. Every open or download is written to the access log.
4. Online payment is an interface only (`App\Services\Payments\OnlinePaymentGateway`; the default does nothing and no Pay button shows).

### Milestone 12: Multi-branch

1. Admins open **Branches** in the sidebar to add or edit a branch, close or reopen it, and tick which branches each person can work in. A person with more than one branch gets a **Working in** box at the top of the sidebar to switch.
2. Owners, pets and medical history are shared by every branch. Appointments, booking requests, stock, invoices, settings and the SMS budget belong to each branch: what you see is always the branch you are working in.
3. In **Inventory**, a batch has a **Transfer** button (admin) that sends units to another branch. It writes `TRANSFER_OUT` here and `TRANSFER_IN` there, creating the item at the other branch if it is missing and joining the batch with the same lot and expiry.
4. The demo seed adds "FurCare Demo – North Branch" with a little stock. `admin@example.test` and `vet2@example.test` can work in both branches.
5. Reminders are sent per branch, with that branch's quiet hours, sender name and SMS budget (the budget counts texts of that branch only).

### Milestone 13: Reports

Open **Reports** in the sidebar. Choose a report, a date range and (with several branches) a branch, then **Download CSV** (each download is written to the access log).

- Admin: visits per day and per vet; revenue by service category and payment method; unpaid balances with ageing; vaccines due in the next 30 days; reminder results (sent, confirmed, no response, missed doses that came back); SMS credits used per month; stock value and expiring batches; no-show rate; new owners per month.
- Vet: their own visits per day. Front desk: the unpaid balances and vaccines-due lists to call from.

### After the clinic's demo (UAT changes)

- New sign-in page with the clinic logo and branch contacts. Staff stay signed in for 24 hours.
- The website shows the real clinic details, the three branches, the ten services and the Facebook page.
- **Announcements** (sidebar, admin and front desk): post a notice such as "We are closed tomorrow", optionally with the poster picture and the dates it should show. It appears at the top of the clinic website and in the owner portal.

## Troubleshooting: "Access denied for user 'vetrecords'@'localhost' to database 'vetrecords'"

The app's database user has lost its rights, usually because MariaDB's own grants table
(`mysql.db`) was damaged by an unclean shutdown (the PC was turned off or XAMPP closed while
MySQL was still running). The clinic data is not affected. To fix it:

```
C:\xampp\mysql\bin\mysqlcheck.exe --host=127.0.0.1 --user=root --check mysql
C:\xampp\mysql\bin\mysql.exe --host=127.0.0.1 --user=root -e "REPAIR TABLE mysql.db; FLUSH PRIVILEGES;"
```

To avoid it: press **Stop** next to MySQL in the XAMPP Control Panel before shutting the PC down.

## Speed

- Apache compresses the clinic pages and lets browsers keep the built CSS/JS
  (`C:\xampp\apache\conf\extra\httpd-furcare.conf`; `mod_deflate`, `mod_filter` and `mod_expires`
  are switched on in `httpd.conf`, backups saved next to them as `*.bak-2026-12-18`).
- After updating the code, pre-build the page templates so nobody waits on a first visit:
  `php artisan view:cache` (takes about a minute).
- PHP keeps compiled code in memory and on disk (`C:\xampp\php84\php.ini`: `opcache.memory_consumption=256`,
  `opcache.max_accelerated_files=30000`, `opcache.file_cache="C:\xampp\tmp\opcache"`; backup `php.ini.bak-2026-12-18`),
  so pages stay quick after Apache restarts.

## Switches in `.env`

| Setting | Default | What it does |
|---|---|---|
| `OWNER_PORTAL_ENABLED` | `false` | Turns on the pet-owner portal (`/portal`) and the "Enable owner portal" button on each owner page. While off, the portal pages show "not found". |
| `REQUIRE_ADMIN_TWO_FACTOR` | `true` (off locally for the demo) | Makes clinic admins set up two-step login before they can use the system. Keep it on for the live site. |

After changing `.env`, run `php artisan config:clear`.
