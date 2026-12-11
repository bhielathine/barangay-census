# Barangay Census System

A web app that replaces paper census forms and scattered spreadsheets in the barangays of Dasmariñas City, Cavite 4114. Each household and resident gets one secure, centralized record. Field staff collect the data, the Secretary verifies it, and the Captain approves the results.

Built with PHP and MySQL on the backend and plain HTML, CSS and JavaScript on the frontend. There is no framework and no Composer.

---

## 1. Introduction

### What it is for

- Collect census data in the field on a phone or tablet.
- Keep one record per household and per resident, with duplicate warnings.
- Make records official only after the Secretary verifies them.
- Give residents a login to view their household and send update requests.
- Produce population reports and keep a history of who created, edited and deleted records.
- Protect personal data under the Data Privacy Act of 2012 (RA 10173).

### Who uses it

| Role | Where they work | What they do |
|---|---|---|
| Super Administrator | Desktop | Creates barangays and staff accounts, reads the audit log, restores deleted records, downloads backups. |
| Barangay Secretary | Desktop, long daily sessions | Runs census cycles, verifies forms, manages records, handles resident requests and the recycle bin. |
| Barangay Captain | Desktop | Reads reports and records, approves the results of a closed cycle. |
| Census Enumerator | Phone or tablet in the field | Fills in census forms for households. |
| Resident | Phone, occasional use | Views their own household, sends update requests, changes their password. |

### Core rules

1. A barangay's data never appears to another barangay. This is enforced on the server, not just in the screens.
2. Nothing is lost silently: deletes go to a recycle bin, and every change is tied to a person and role.
3. Records become official only after the Secretary verifies them.
4. Each person sees only what their role needs.

---

## 2. Features

### Census workflow

- **Census cycles** per barangay with four statuses: Draft, Open, Closed, Approved. Only one cycle per barangay can be Open at a time.
- **Enumerator form** for household name, block, lot, street name, purok and any number of members. The draft saves automatically on the server.
- **Address rules:** block, lot and purok must be numbers only. City, province and ZIP are fixed (Dasmariñas City, Cavite 4114) and never typed. The barangay is the enumerator's own barangay.
- **PWD checkbox** on each member.
- **Optional photo** per member, taken with the device camera inside the form, after a privacy notice.
- **Duplicate check:** a warning at 90% similarity or more, and rejection of the form on an exact match. A name search with limited fields lets enumerators check whether a resident already exists.
- **Verification:** the Secretary verifies or returns each submitted form, with a reason when returning. A returned form goes back to the enumerator for correction.
- **Approval:** the Captain approves the results of a closed cycle.

### Resident accounts

- Verifying a form creates one login per resident automatically.
- **User ID:** `year-enumeratorUserId-userId`, for example `2026-4-67`.
- **First password:** the resident's last name. At first sign-in the resident must choose a new password (8 or more characters) and confirm their birthdate.
- The Secretary sees each Login ID under Records and can reset a forgotten password, which sets it back to the last name.

### Records and search

- Free-text search across name, household name, block, lot, street name and contact number.
- The Secretary and Captain see full results. Enumerators see limited fields. Residents and the Super Administrator have no search.
- The Secretary can edit a household's address and a resident's details and delete either to the recycle bin.
- Records belonging to a Closed or Approved cycle cannot be deleted.

### Recycle bin and recovery

- Households, residents and dropped enumerators go to the recycle bin and can be restored.
- A deleted resident or a dropped enumerator loses access at once. A resident also loses access when their household is deleted. Restoring brings access back.
- "Delete permanently" hides the item from the Secretary. The Super Administrator can still restore it for 30 days, after which residents are removed for good. Staff accounts are never removed, so history keeps its authors.

### Security and accountability

- Passwords are hashed.
- 30-minute session timeout.
- Account lock for 15 minutes after 5 failed sign-ins.
- The user is checked against the database on every request, so a dropped or deleted user loses access immediately.
- Changes are recorded as created, updated or deleted by whom and when, and a system audit log is visible to the Super Administrator only. Residents' own password changes and sign-ins are not logged.
- Database backup download for the Super Administrator.

---

## 3. Modules by role

### Super Administrator
1. **Barangay Management:** add barangays.
2. **Staff Account Management:** create Secretary, Captain and Enumerator accounts, move a staff member to another barangay, delete a user.
3. **Audit Logs:** who did what and when.
4. **Deleted Records:** restore households, residents and staff.
5. **Database Backup:** download the database as an SQL file.

### Barangay Secretary
1. **Overview and Reports:** household and resident counts, by sex, age group and purok.
2. **Records:** search, edit, delete, see Login IDs and PWD tags, reset a resident's password.
3. **Census Form Review:** verify or return submitted forms.
4. **Census Cycles:** create, open and close cycles.
5. **People:** enumerator KPI (recorded households and verified records) and the Drop enumerator button.
6. **Update Requests:** approve or reject residents' requests.
7. **Recycle Bin:** restore or delete permanently.

### Barangay Captain
1. **Overview and Reports**
2. **Records** (read-only)
3. **Census Cycles:** approve the results of a closed cycle.

### Census Enumerator
1. **Census Forms:** start, fill, autosave, submit and correct returned forms.
2. **Photo Capture:** optional member photo.
3. **Duplicate Check:** warnings in the form and a limited-field name search.

### Resident
1. **Home:** blank for now ("To be expanded in future versions").
2. **Requests:** send and track update requests (birth, death, transfer, change of details).
3. **My Household:** household name, address and members. A resident sees only their own photo.
4. **My Account:** opened from the name in the header, for changing the password.

---

## 4. Limitations

**Product scope**
- English only.
- No offline mode. Enumerators need an internet connection while filling in forms.
- No face recognition, ID scanning, certificates or clearance workflows, and no automatic merging of duplicates.
- Works only for Dasmariñas City. The city, province and ZIP values are fixed in the code.
- No resident self-registration. Accounts come only from verified census forms.
- Approving a resident's update request does not change any record. The Secretary edits the record by hand.
- The Secretary cannot add a household directly. Records enter the system through the census form.
- A person who is already in the records cannot be listed again in a later cycle: an exact name and birthdate match is rejected. A new cycle is for new residents.
- The Captain's access is read-only apart from approving cycles. This was assumed, not confirmed.

**Rules that were simplified**
- Duplicate similarity is a simple text comparison of "last name, first name, birthdate". The original specification did not define it.
- "Verified records cannot be deleted" is not enforced literally, because every census record becomes verified. Only records of Closed or Approved cycles are protected from deletion.
- Block, lot and purok accept digits only, so addresses such as "Lot 12-A" are rejected.
- The 30-day removal of permanently deleted residents runs only when someone opens the Recycle Bin or the Deleted Records page.

**Technical limits**
- **Local use only as shipped.** The frontend calls `http://localhost:5000` and the backend accepts requests only from `http://localhost:3000`. Opening the app from a phone or another computer needs code changes (see the next section).
- **Camera on phones needs HTTPS.** It works on `localhost` on the same computer. Phones in the field need the app served over HTTPS.
- The PHP built-in server is for development, not for running a real barangay installation.
- The database login is `root` with no password, written in `backend/db.php`.
- Demo accounts use passwords that are their usernames plus `123`. Change them before real use.
- Search shows at most 100 households, and the audit log shows the latest 200 rows. There is no paging.
- The backup is built in memory and does not include photos. Copy `storage/photos` as well.
- Staff passwords cannot be changed or reset in the app. Create a new account if one is forgotten.
- The seal file is only 120 x 118 px, so it must not be enlarged.
- Time zone is fixed to Asia/Manila.
- Only one automated test exists (`backend/tests/access.php`).

---

## 5. Setup guide

### What you need

- **XAMPP for Windows** (provides PHP 7.4 or newer and MySQL). Default install folder: `C:\xampp`.
- A modern browser (Chrome, Edge or Firefox).
- The project folder `barangay-census`, unzipped.

### Folder layout

```
barangay-census/
├── backend/
│   ├── index.php            the API (all server code)
│   ├── db.php               database connection, first-run setup, demo accounts
│   ├── database/schema.sql  database tables
│   └── tests/access.php     access test
├── frontend/
│   ├── index.html
│   ├── app.js               all screens and server calls
│   ├── style.css
│   └── assets/              put Dasma_City_Logo.png here
└── storage/photos/          created automatically when the first photo is saved
```

### Steps

**1. Start MySQL.** Open the XAMPP Control Panel and click **Start** next to MySQL. The database `barangay_census` is created and filled with demo data automatically on the first request, so you do not import anything.

**2. Clone Repository.** From VS Code, open Source Control and clone this repository, create new folder and name it "barangay-census".

```
https://github.com/bhielathine/barangay-census.git
```

**3. Start the backend (Terminal 1).** Open a terminal (in VS Code: View > Terminal, or `Ctrl + `` `), then click the drop down next to **+** and select Command Prompt then run these:

```
cd backend
C:\xampp\php\php.exe -S localhost:5000
```

Leave it running. It should print `PHP Development Server (http://localhost:5000) started`.

**4. Start the frontend (Terminal 2).** Click the **+** icon for a second Command Prompt, then:

```
cd frontend
C:\xampp\php\php.exe -S localhost:3000
```

Leave it running. It should print `PHP Development Server (http://localhost:3000) started`.

**5. Open the app.** Go to `http://localhost:3000`. Use `localhost`, not `127.0.0.1`, or the sign-in cookie will not be shared.

**6. Check the backend (optional).** `http://localhost:5000/barangays` should show `[{"id":1,"name":"Demo Barangay"}]`.

### Demo accounts

The password is the username followed by `123`.

| Username | Password | Role |
|---|---|---|
| admin | admin123 | Super Administrator |
| secretary | secretary123 | Barangay Secretary |
| captain | captain123 | Barangay Captain |
| enumerator | enumerator123 | Census Enumerator |

The demo data has one barangay, "Demo Barangay". Create real barangays and staff accounts as the Super Administrator, then stop using the demo accounts.

### Try the whole workflow

1. **Secretary:** Cycles > create a cycle > **Open cycle**.
2. **Enumerator:** Census forms > **New census form** > fill in the household and members > **Submit for verification**.
3. **Secretary:** Review > **Verify**. Records > note each resident's **Login ID**.
4. **Resident:** sign in with the Login ID and the last name as the password, set a new password and confirm the birthdate.
5. **Secretary:** Cycles > **Close cycle**. **Captain:** Cycles > **Approve results**.

### Backup and restore

- **Backup:** sign in as the Super Administrator > Backup > **Download backup**. Also copy the `storage/photos` folder.
- **Restore:** import the downloaded `.sql` file in phpMyAdmin (`http://localhost/phpmyadmin`). Copy the photos folder back.

### Reset everything

In phpMyAdmin, drop the `barangay_census` database and reload the app. It is rebuilt with the demo data. Do this once when upgrading from an earlier build, because the tables changed.

### Run the access test (optional)

With the backend running and the demo database in place:

```
C:\xampp\php\php.exe backend\tests\access.php
```

Every line should start with `PASS`.

### Troubleshooting

| Problem | Likely cause and fix |
|---|---|
| `The system cannot find the path specified` after `cd backend` | You are in the wrong folder. Use the full path, for example `cd C:\path\to\barangay-census\backend`. |
| `The system cannot find the path specified` on `php.exe` | XAMPP is installed somewhere else. Find `php.exe` and use its path. |
| `Not Found` when opening `http://localhost:3000` | The server was started in a folder without `index.html`, or an old server is still using the port. Close old terminals and start again from `frontend`. |
| "Cannot reach the backend on port 5000" | The backend terminal is not running, or MySQL is not started. |
| "Cannot reach MySQL" | Start MySQL in the XAMPP Control Panel. |
| "Wrong user ID or password" for the demo accounts | The database was created some other way. Drop `barangay_census` and reload. |
| "Account locked for 15 minutes" | Five wrong sign-ins. Wait 15 minutes. |
| "Your access has been turned off" | The person was dropped or deleted. The Secretary restores them from the Recycle Bin. |
| Photos do not appear | The `storage` folder at the project root must be writable. Retake the photo after fixing it. |

### Using it beyond one computer

This takes code changes. Serve both parts over HTTPS on a proper web server (Apache with PHP is the usual choice with XAMPP). Change `API` at the top of `frontend/app.js` to the backend address, change the allowed origin near the top of `backend/index.php` to the frontend address, move the database login out of `db.php`, change all demo passwords, and make regular backups.
