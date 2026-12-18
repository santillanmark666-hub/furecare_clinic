# Handover

This lets another developer (or the clinic admin) take over the system.

## Accounts: who owns what

Fill this in when the production accounts are created. Every account is in the **clinic's** name and paid by the clinic.

| Account | Owner (clinic contact) | Where the login is kept | Developer access |
|---|---|---|---|
| Server (VPS, Singapore) | | Clinic password manager | Team member on Forge/Ploi |
| Forge or Ploi | | | Team member, removable |
| Domain and DNS | | | None |
| Database (MySQL) | | `.env` on the server | Via the server only |
| Backup bucket | | | None (read-only if agreed) |
| Email service (SMTP) | | `.env` | None |
| SMS gateway (Semaphore) | | Admin → SMS and reminders | None |
| GitHub repository | | | Collaborator |

## Secrets that must never be lost

- **`APP_KEY`**: encrypts uploaded files and settings. Losing it means losing the files. Keep it in the clinic's password manager.
- **`BACKUP_ARCHIVE_PASSWORD`**: needed to open any backup.

## Removing the developer's access

1. Forge/Ploi: Team → remove the developer.
2. Server: delete the developer's SSH key from the server's authorized keys.
3. GitHub: remove the collaborator.
4. Change the database password and the `SEMAPHORE_API_KEY` if they were ever shared, then update `.env` and run `php artisan config:cache`.

## Deploying

See docs/HOSTING.md section 3 (deploy script). In short: pull, `composer install --no-dev`, `npm run build`, `php artisan migrate --force`, cache config and routes, `php artisan queue:restart`.

## Restoring from backup

See docs/HOSTING.md section 5. A restore must be tested before go-live and then **monthly**. Record each test here:

| Date | Who | Archive | Result |
|---|---|---|---|
| | | | |

`php artisan backup:restore-test` (and `--load`) adds a line to `storage/logs/restore-tests.log` for each check.

## Where things are

README.md section 4 maps the code. DECISIONS.md lists every decision made while building and why. SPEC.md is the original specification.

## Day to day

- Staff accounts: Admin → Staff. Reset passwords, deactivate leavers.
- Clinic settings, SMS and reminders, vaccine products, lab templates: the Admin menu.
- Privacy requests: Admin → Data requests.
- Problems with texts: Reminders → failed texts; SMS provider and budget are on SMS and reminders.
