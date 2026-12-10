# Barangay Census System (Dasmariñas City)

PHP + MySQL backend (API), plain HTML/CSS/JS frontend. No framework, no Composer.

```
backend/    index.php (API), db.php, database/schema.sql   -> http://localhost:5000
frontend/   index.html, app.js, style.css, assets/          -> http://localhost:3000
```

## Setup

0. Open the XAMPP Control Panel and **Start MySQL**. The database `barangay_census` is created and seeded automatically on the first request.
1. Put the seal at `frontend/assets/Dasma_City_Logo.png`.
2. Terminal 1 (cmd), backend API:
   ```
   cd backend
   C:\xampp\php\php.exe -S localhost:5000
   ```
3. Terminal 2 (cmd), frontend:
   ```
   cd frontend
   C:\xampp\php\php.exe -S localhost:3000
   ```
4. Open http://localhost:3000 (use `localhost`, not `127.0.0.1`).

## Demo accounts (change them; the password is the username + `123`)

| Username | Role |
|---|---|
| admin / admin123 | Super Administrator |
| secretary / secretary123 | Barangay Secretary |
| captain / captain123 | Barangay Captain |
| enumerator / enumerator123 | Census Enumerator (any purok in the barangay) |

## Resident accounts
Verifying a census form creates one login per resident. The user ID is `year-enumeratorUserId-userId` (for example `2026-4-67`) and the first password is the resident's last name. The Secretary finds each ID under Records (Login ID column) and hands it over. At first sign-in the resident must set a new password and confirm their birthdate. A forgotten password is reset from Records (Reset password), which puts it back to the last name.

**Upgrading from the earlier build:** the tables changed. Drop the `barangay_census` database in phpMyAdmin once; it is rebuilt on the next request. (Only demo data is lost.)

Recycle bin: deleting or dropping someone switches their login off at once. Restore brings it back. "Delete permanently" hides the item from the Secretary; the Super Administrator can restore it under Deleted records for 30 days, after which residents are removed for good. Staff accounts are never removed, so history keeps its authors.

Photos are saved in `storage/photos/` (project root, outside the web root). Back that folder up with the SQL backup.

## Try the workflow
Secretary: Cycles > create > Open. Enumerator: fill a census form > Submit (block, lot and purok are numbers only). Secretary: Review > Verify. Captain: Cycles > Approve results after the Secretary closes the cycle.

## Rules worth knowing
- Duplicate check: similarity is `similar_text` % on "last, first birthdate". 90%+ warns, an exact match rejects (decided in `backend/index.php`, function `sim`).
- Access test: `C:\xampp\php\php.exe backend\tests\access.php` (backend running, demo database).
- Reset the data: drop the `barangay_census` database in phpMyAdmin; it is rebuilt on the next request.
