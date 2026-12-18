# Furcare Veterinary Clinic – User Acceptance Test (UAT) script

**What this is:** a list of everyday tasks for the clinic team to try in the new records system.
For each task, follow the steps, compare with **What should happen**, and tick **Pass** or **Fail**.
Write anything confusing in **Notes**, even if the test passed. "This was hard to find" is useful feedback.

**Important:** everything in this system is **fake demo data**. Do not type real client names, phone numbers or
medical details during the test.

| | |
|---|---|
| Date of test | |
| Branch | |
| Tested by (name and role) | |
| Computer / browser used | |

---

## Before you start

1. On the clinic computer, open the **XAMPP Control Panel** and make sure **Apache** and **MySQL** both show green.
2. Open Chrome and go to **http://localhost/clinic_furcare/**. You should see the clinic website.
3. Click **Staff log in** (top right).

**Demo logins** (password for all: `FurCareDemo!2026`)

| Person | Email | Can do |
|---|---|---|
| Clinic admin | admin@example.test | Everything, including staff, settings and reports |
| Veterinarian | vet@example.test | Medical records, vaccines, prescriptions, lab results |
| Second vet | vet2@example.test | Same as vet, works in all branches |
| Front desk | frontdesk@example.test | Clients, appointments, walk-ins, payments, announcements |

> If a vet login says the password is wrong, its password was changed during an earlier test.
> Log in as admin, open **Staff**, and reset that person's password.

---

## A. Signing in and staying signed in

| # | Steps | What should happen | Pass | Fail | Notes |
|---|---|---|---|---|---|
| A1 | Go to the login page. | Red Furcare page with the logo, the three branches and their phone numbers. Text is easy to read. | ☐ | ☐ | |
| A2 | Log in as **front desk** with a wrong password. | A clear message: the details do not match. You stay on the login page. | ☐ | ☐ | |
| A3 | Log in as **front desk** with the right password. | You land on **Today**. Your name is at the bottom of the left menu. | ☐ | ☐ | |
| A4 | Leave the computer for an hour (or over lunch), then click any menu item. | You are **still signed in**. You are only signed out after 24 hours, or when you click **Log out**. | ☐ | ☐ | |
| A5 | Click your name at the bottom left, then **Log out**. | You are back on the login page. | ☐ | ☐ | |

## B. Clinic website (what clients see)

| # | Steps | What should happen | Pass | Fail | Notes |
|---|---|---|---|---|---|
| B1 | Open **http://localhost/clinic_furcare/** | Clinic logo, services (Consultation, Deworming, Vaccination, Surgeries, Grooming, Confinement, X-ray, Fluoroscopy, Boarding, Supplies), the three branches, Facebook link. | ☐ | ☐ | |
| B2 | Under **Announcements**, click the closing-day notice. | A window opens with the full poster, message and dates. The picture itself does not open a new tab. Close it with **×**, **Close** or Esc. | ☐ | ☐ | |
| B3 | Under **Our branches**, click **Request an appointment here** on the Tagoloan branch. | The request form opens with **Tagoloan already chosen** as the branch. | ☐ | ☐ | |
| B4 | Fill in the form with fake details, tick the privacy box and send. | A thank-you page. | ☐ | ☐ | |
| B5 | Try sending the form without choosing a branch (open the form from the top menu instead). | It asks you to choose a branch. | ☐ | ☐ | |

## C. Announcements (front desk or admin)

| # | Steps | What should happen | Pass | Fail | Notes |
|---|---|---|---|---|---|
| C1 | Left menu → **Announcements** → **New announcement**. Type a title like "Closed on New Year's Day", choose **Closed**, add an end date, upload a poster picture, save. | It appears in the list with **Showing now**. | ☐ | ☐ | |
| C2 | Open the clinic website in a new tab. | Your announcement is at the top under **Announcements**. | ☐ | ☐ | |
| C3 | Back in Announcements, click **Hide** on it. Refresh the website. | It is no longer on the website. | ☐ | ☐ | |

## D. Online booking requests (front desk)

| # | Steps | What should happen | Pass | Fail | Notes |
|---|---|---|---|---|---|
| D1 | In the left menu at the top, **Working in**: choose the branch you booked for in B4. Go to **Calendar** → **Booking requests**. | The request from B4 is listed. A request made for another branch is **not** shown here. | ☐ | ☐ | |
| D2 | Open the request and confirm it into an appointment (choose a time and vet). | It appears on the calendar. | ☐ | ☐ | |

## E. Walk-in patients (front desk)

| # | Steps | What should happen | Pass | Fail | Notes |
|---|---|---|---|---|---|
| E1 | **Walk-in queue** → **Add walk-in**. Type an owner who has been here before (e.g. **Juan**). | Their pets are listed. Click one, choose a vet, click **Start consultation**. The pet appears under **In consultation** with a queue number. | ☐ | ☐ | |
| E2 | **Add walk-in** again. Type a new name, e.g. **Test Owner One**. | A yellow box says there is no client with that name, with a **Register new owner** button. | ☐ | ☐ | |
| E3 | Click **Register new owner**. Fill in the pet's name and species, tick that the owner agreed, click **Register owner**, then **Start consultation**. | The new pet is in **In consultation**. | ☐ | ☐ | |
| E4 | For a known owner, click **New pet for …** under the search results and add a second pet. | The pet is added to the same owner. No duplicate owner is created. | ☐ | ☐ | |
| E5 | Click **Mark done** on a patient. | It moves to **Done today**. | ☐ | ☐ | |
| E6 | Under **Expected today, not yet checked in**, click **Start consultation** for an appointment. | The pet moves straight to **In consultation**. | ☐ | ☐ | |

## F. Owners and pets (front desk)

| # | Steps | What should happen | Pass | Fail | Notes |
|---|---|---|---|---|---|
| F1 | **Owners and pets** → search by owner name, pet name, or mobile number. | The right owner is found. | ☐ | ☐ | |
| F2 | **Register a new owner** with one pet, and record their consent. | The owner page opens with the pet. | ☐ | ☐ | |
| F3 | On the owner page, **Upload PDF** → choose a pet, **Lab report**, a title, save. | The file is listed and opens when clicked. | ☐ | ☐ | |
| F4 | **Edit owner**: change the address, save. | The new address shows. | ☐ | ☐ | |

## G. Consultation and medical records (vet)

Log in as **vet**.

| # | Steps | What should happen | Pass | Fail | Notes |
|---|---|---|---|---|---|
| G1 | **Walk-in queue** → **Open visit** on a patient in consultation. | The visit page shows the pet, owner and history. | ☐ | ☐ | |
| G2 | Fill in the reason, findings, weight and diagnosis, save. | Saved; it shows in the pet's history on the owner page. | ☐ | ☐ | |
| G3 | **Add vaccine or treatment** → in **Product**, type part of a name (e.g. "rab"). | Only matching products show. Pick one with the arrow keys and Enter, or click it. The next due date fills in. Save. | ☐ | ☐ | |
| G4 | **Add prescription** → in **Drug**, type part of a medicine name. | The list narrows as you type. A dose suggestion appears for the pet's weight. Save. | ☐ | ☐ | |
| G5 | **Upload PDF** on the visit with type **Lab report** (e.g. a CBC result). | It shows under Files on the visit, and under **Lab results** on the owner page. | ☐ | ☐ | |
| G6 | **Upload PDF** on the visit (e.g. an outside lab result). | The file is attached to this visit. | ☐ | ☐ | |
| G7 | Print the vaccination certificate from the pet. | A PDF opens with the logo, clinic name, pet and vaccines. | ☐ | ☐ | |
| G8 | Sign the visit, then **Prescribe** again and **Edit** that prescription (change the dose). | The new prescription shows "Added <date>"; the change is saved; the signed notes are unchanged. | ☐ | ☐ | |
| G9 | Front desk: **Dispense** the prescription, then the vet tries to edit it. | After dispensing there is no Edit button. | ☐ | ☐ | |
| G10 | **Print visit**. | One PDF with the logo and every part of the visit: notes, vaccines, prescriptions, labs, files list, addenda. | ☐ | ☐ | |
| G11 | Open the owner page → **Medical records**; click the **Prescriptions** tab, then **All**. | Records are grouped under headings with counts; the tab shows only that type. | ☐ | ☐ | |
| G12 | From a visit, an invoice, the controlled drug log or booking requests, click **← Back to …** at the top. | You return to the page it belongs to. | ☐ | ☐ | |
| G13 | Open **Reports**, pick **Visits per day and per vet** for this month. | Totals at the top, a column chart per day and bars per vet; **Show the numbers** opens the table. Hover a column to see the exact count. | ☐ | ☐ | |
| G14 | Open **Inventory**. Under **Stock kept at**, pick another branch. | The page shows that branch's name, address and its own items; the menu's **Working in** changes too. | ☐ | ☐ | |
| G15 | Open **Calendar**, switch to **Week**, then use **Go to date** and **Today**. Click an empty future day's **Book**, and a busy day's **+ N more**. | Today is outlined; Book opens a new appointment on that day; + N more opens the day hour by hour with a red line at the current time. | ☐ | ☐ | |
| G16 | As admin, open **Services and prices**, click **Add a service**, enter a name, price and length, and save. Then book an appointment. | The new service is in the list and can be picked under **Service** when booking and when adding to an invoice. | ☐ | ☐ | |
| G17 | Click **Switch off** on that service. | It shows "Switched off" and can no longer be picked; old appointments that used it still show it. | ☐ | ☐ | |

## H. Billing (front desk)

| # | Steps | What should happen | Pass | Fail | Notes |
|---|---|---|---|---|---|
| H1 | Open the owner of the pet from G → **Take payment** (or **Billing** → the draft invoice). | The invoice already lists the visit's items. | ☐ | ☐ | |
| H2 | **Add service** → type to search (e.g. "groom"), add it. Add an item the same way. | Lines and total update. | ☐ | ☐ | |
| H3 | Issue the invoice and take a cash payment. | Status becomes **Paid**. The invoice and receipt PDFs show the logo and clinic details, and the amounts line up under their headings. | ☐ | ☐ | |
| H4 | **Billing** → **End of day**. | Today's payments are totalled by payment method. | ☐ | ☐ | |

## I. Inventory (admin)

Log in as **admin**.

| # | Steps | What should happen | Pass | Fail | Notes |
|---|---|---|---|---|---|
| I1 | **Inventory**: click the **Category** heading, then click it again. | The list sorts by category, then reverses. Other headings sort the same way. | ☐ | ☐ | |
| I2 | Click the **Needs reordering** card at the top, then click it again. | First only items that need reordering show (the count matches the card), then the full list again. | ☐ | ☐ | |
| I3 | Click the **Expiring soon** card, then **Clear filters**. | Only soon-to-expire items, then the full list again. | ☐ | ☐ | |
| I4 | **Receive delivery** on an item: how many arrived, lot number, expiry date. | "In stock" goes up; the new batch shows when you click the item name. | ☐ | ☐ | |
| I5 | Click an item name → **Adjust** a batch with a reason. | The quantity changes and the reason is recorded. | ☐ | ☐ | |

## J. Reminders, reports and admin

| # | Steps | What should happen | Pass | Fail | Notes |
|---|---|---|---|---|---|
| J1 | **Reminders**: look at who is due for vaccines. | Due-soon and overdue pets are listed. (No real SMS is sent in the demo.) | ☐ | ☐ | |
| J2 | **Reports**: open a few reports, then **Export CSV**. | Figures show; the file opens in Excel. | ☐ | ☐ | |
| J3 | **Staff** → add a new front desk person, then deactivate them. | They can no longer log in. | ☐ | ☐ | |
| J4 | **Settings**: check the clinic name, address, opening hours and privacy notice. | Correct for the clinic. **Opening hours are still placeholders: please give us the real hours.** | ☐ | ☐ | |
| J5 | Top of the left menu, **Working in**: switch to another branch. | Calendar, queue, inventory and billing now show that branch only. | ☐ | ☐ | |

---

## Overall feedback

| Question | Answer |
|---|---|
| Was anything hard to find? | |
| Were any words or buttons confusing? | |
| Is anything missing that the clinic does every day? | |
| Did anything feel slow? Which page? | |
| Ready to use with real clients? (Yes / Not yet: what's needed) | |

Signed (clinic): ____________________  Date: __________

---

## Notes for whoever runs the UAT

- **Reset the demo data** (wipes everything typed during the test):
  `php artisan migrate:fresh --seed`, then `php artisan view:cache`.
- **Still to confirm with the clinic:** opening hours, service prices, the exact address wording, and whether they
  want the **owner portal** (clients log in to see their pets' vaccines and invoices). It is switched off; set
  `OWNER_PORTAL_ENABLED=true` in `.env` to show it.
- **Before going live:** two-step login for admins is off for the demo (`REQUIRE_ADMIN_TWO_FACTOR=false`); turn it back on.
  Real SMS and email are not sent in the demo.
