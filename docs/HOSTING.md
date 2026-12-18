# Hosting guide: staging and production

XAMPP is for development on the developer's computer, with fake data only. Production never runs on XAMPP.

## 1. What the clinic needs (all in the clinic's name, paid by the clinic)

| Item | Notes |
|---|---|
| Server | A VPS in Singapore: PHP 8.4, MySQL 8, Nginx, HTTPS, cron, Supervisor. Managed with Laravel Forge or Ploi. |
| Domain and DNS | For example `records.yourclinic.ph`. |
| Email service | SMTP or an API mailer (for reminders, receipts, backup alerts). |
| SMS gateway | Semaphore account, approved sender name. |
| Backup storage | A separate S3-compatible bucket (not on the same server). |
| Forge or Ploi account | The developer is added as a team member the clinic can remove. |

## 2. Staging (fake data only)

1. Create a second site, for example `staging.records.yourclinic.ph`, with its own database.
2. Deploy the same code. In `.env`: `APP_ENV=staging`, `APP_DEBUG=false`, `MAIL_MAILER=log`, `SMS_PROVIDER=log`.
3. Run `php artisan migrate --seed` (seeders refuse to run when `APP_ENV=production`). Only fake data lives here; this is where the developer works.

## 3. Production on Forge or Ploi

1. Create the server (Singapore region) and a site whose **web directory is `public`**. Never point the web server at the project root: that would expose `.env`.
2. Create a MySQL database and a **dedicated database user** (not root).
3. Enable the free HTTPS certificate (Let's Encrypt) and force HTTPS.
4. Set the `.env` (on the server only, never in the repository):

   ```
   APP_ENV=production
   APP_DEBUG=false
   APP_URL=https://records.yourclinic.ph
   DB_CONNECTION=mysql  DB_DATABASE=...  DB_USERNAME=...  DB_PASSWORD=...
   SESSION_SECURE_COOKIE=true
   MAIL_MAILER=smtp  (and the host, user, password)
   SMS_PROVIDER=semaphore  SEMAPHORE_API_KEY=...
   QUEUE_CONNECTION=database
   BACKUP_DISK=s3-backups  BACKUP_ARCHIVE_PASSWORD=<long random password>  BACKUP_NOTIFY_EMAIL=<clinic admin email>
   ```

5. **Save `APP_KEY` and `BACKUP_ARCHIVE_PASSWORD` in the clinic's password manager.** APP_KEY encrypts uploaded files and settings; losing it means losing them.
6. Deploy script (Forge "Deploy script"):

   ```
   cd /home/forge/records.yourclinic.ph
   git pull origin main
   composer install --no-dev --optimize-autoloader
   npm ci && npm run build
   php artisan migrate --force
   php artisan config:cache && php artisan route:cache && php artisan view:cache
   php artisan queue:restart
   ```

7. **Scheduler**: add the Forge scheduler, which runs `php artisan schedule:run` every minute (cron: `* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1`). It runs reminders, the stock check, backups and the monthly restore check.
8. **Queue worker**: add a Forge/Ploi daemon (Supervisor) for `php artisan queue:work --sleep=3 --tries=3 --max-time=3600`. Imports and emails run through it.
9. Create the first admin by hand: `php artisan tinker`, create the branch, clinic settings and an ADMIN user (the seeders do not run in production). The admin sets up two-step login at first sign-in.
10. MySQL with binary logging needs `log_bin_trust_function_creators=1` (or a user allowed to create triggers) for the access log; see README section 2.

## 4. Backups

- `backup:run` runs nightly at 01:30, `backup:clean` at 01:00 (keeps at least 30 days), `backup:monitor` at 08:00. Archives are password-protected and hold the database dump and the uploaded files. Failures email `BACKUP_NOTIFY_EMAIL`.
- Add a disk named like `BACKUP_DISK` in `config/filesystems.php` pointing to the clinic's bucket. Also enable the host's own server snapshots if offered.
- `php artisan backup:restore-test` opens the newest archive and checks the dump and files (monthly by schedule). `--load` also loads the dump into a scratch database and drops it. Each test is logged in `storage/logs/restore-tests.log`.

## 5. Restoring from a backup

1. Put the site in maintenance mode: `php artisan down`.
2. Download the newest archive from the backup bucket and unzip it with the archive password (`7z x archive.zip -p...`).
3. Load the dump into an empty database: `mysql -u USER -p DBNAME < db-dumps/mysql-DBNAME.sql`.
4. Copy the unzipped uploaded files back to `storage/app/private`.
5. Make sure `.env` has the **same `APP_KEY`** as before; otherwise the files cannot be decrypted.
6. `php artisan migrate --force`, `php artisan config:cache`, then `php artisan up`.
7. Sign in and open a pet's PDF to confirm the files read. Record the test in the restore log (below).

## 6. Alternatives

- **Laravel Cloud**: connect the repository, add a MySQL database and an object-storage bucket for backups, set the same environment variables, enable the scheduler and a queue worker. Choose a region near the Philippines (Singapore where offered).
- **cPanel shared hosting** (PHP 8.4, SSH and cron required): set the document root to `public`, run `composer install --no-dev`, add the cron line above, and set `QUEUE_RUN_FROM_SCHEDULER=true` so the scheduler starts `queue:work --stop-when-empty` every minute. Check that the host allows MySQL triggers (otherwise `ACCESS_LOG_TRIGGERS=false`).

## 7. Allowing the full restore test

`php artisan backup:restore-test --load` loads the newest dump into a throw-away database named `<database>_restore_test`. The app's database user must be allowed to manage only that one database. As the database administrator:

```sql
GRANT ALL PRIVILEGES ON `vetrecords\_restore\_test`.* TO 'vetrecords'@'localhost';
```

(use your real database and user names). The scratch database is dropped when the test ends.
