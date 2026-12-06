# MedEx end-to-end scenario test

Runs 85 real-world scenarios (normal use + misuse) against a **separate test database**,
so your demo data in `medex_olongapo` is never changed.

1. Start MySQL in XAMPP.
2. Build the test database (Git Bash):
   ```bash
   bash tests/e2e/reset-test-db.sh
   ```
3. Start the PHP API on port 3001 pointed at the test database (Git Bash, from the project folder):
   ```bash
   MYSQL_DATABASE=medex_olongapo_test ADMIN_INITIAL_PASSWORD='AdminTest!2026' php -S localhost:3001 -t backend/public backend/public/router.php
   ```
   (XAMPP's PHP is at `/c/xampp/php/php.exe` if `php` is not on your PATH.)
4. In another terminal:
   ```bash
   node tests/e2e/medex-scenarios.mjs tests/e2e/last-results.json
   ```
   Each line prints PASS/FAIL.

**Before every run, repeat steps 2 and 3** (rebuild the test database, then stop and restart the
test server). The test changes data, and the admin password from `ADMIN_INITIAL_PASSWORD` and the
24-hour ticket auto-escalation are applied on the first API calls after the database is rebuilt.
