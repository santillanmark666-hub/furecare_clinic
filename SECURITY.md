# Security and privacy

This system holds personal data of pet owners and the clinic's financial records. The clinic is the personal information controller under the Data Privacy Act of 2012 (RA 10173). **Confirm your obligations with your legal adviser; this file is a practical checklist, not legal advice.**

## What the system does

- Staff sign in with their own account (no shared accounts); admins must use two-step login. Five failed logins lock the account for 15 minutes; idle sessions sign out.
- Every role can reach only what the permission matrix allows, enforced on the server for every page, action and download.
- Every view, create, update, upload, download, print, export and import of personal records is written to the access log (tamper-evident hash chain). Application logs never hold personal data or message contents.
- Uploaded files are stored outside the web folder, encrypted, and served only through links that expire within 5 minutes.
- HTTPS only in production; secure, httpOnly, same-site cookies; CSRF protection; rate limits on login, public forms and reply links; security headers (CSP, HSTS, X-Frame-Options, Referrer-Policy).
- Two-step secrets and the SMS API key are encrypted in the database. Seeders and tests use fake data only.
- Owners' rights: **Data requests** (admin) exports an owner's data as a ZIP, handles corrections and anonymises an owner (name, contact details and notes replaced; clinical and financial records stay linked to an anonymous owner).

## Keep safe

- `.env` and `APP_KEY` live only on the server and in the clinic's password manager. Never email or commit them.
- Export files from the old system and owner data exports are personal data: delete them once used; never put them in the web folder or the repository.
- Remove staff accounts the day someone leaves. Remove the developer's server access when support ends (HANDOVER.md).

## If you suspect a breach

1. **Contain**: change the passwords of affected accounts (Admin → Staff), deactivate suspicious accounts, rotate the database password and `SEMAPHORE_API_KEY` if exposed, and take the site offline with `php artisan down` if needed.
2. **Preserve evidence**: keep the access log (Admin → Access log, CSV export) and server logs. Do not delete anything.
3. **Assess**: use the access log to see who opened which owner's records and when. Decide what data was involved and how many owners.
4. **Notify**: if the breach involves sensitive personal information or other information that may enable identity fraud, and there is a real risk of serious harm, the National Privacy Commission and the affected owners generally must be notified within 72 hours of knowledge or reasonable belief of the breach. Ask your legal adviser or data protection officer to confirm and to file.
5. **Fix and record**: close the cause, restore from backup if needed (docs/HOSTING.md section 5), and write down what happened, what was done and when.

Report a vulnerability in this software to the developer named in HANDOVER.md.
