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
   D:\xampp\php\php.exe -S localhost:3000
   ```
4. Open http://localhost:3000 (use `localhost`, not `127.0.0.1`).

## Demo accounts (change them; the password is the username + `123`)

| Username | Role |
|---|---|
| admin / admin123 | Super Administrator |
| secretary / secretary123 | Barangay Secretary |
| captain / captain123 | Barangay Captain |
| enumerator / enumerator123 | Census Enumerator (Purok 1) |

Residents register on the sign-in page; the Secretary confirms them under People.

Photos are saved in `storage/photos/` (project root, outside the web root). Back that folder up with the SQL backup.

## Try the workflow
Secretary: Cycles > create > Open. Enumerator: fill a census form (Purok 1) > Submit. Secretary: Review > Verify. Captain: Cycles > Approve results after the Secretary closes the cycle.

## Rules worth knowing
- Duplicate check: similarity is `similar_text` % on "last, first birthdate". 90%+ warns, an exact match rejects (decided in `backend/index.php`, function `sim`).
- Reset the data: drop the `barangay_census` database in phpMyAdmin; it is rebuilt on the next request.
