# MedEx Olongapo

Online pharmacy locator, medicine ordering and delivery platform for Olongapo City, with separate
dashboards for customers, pharmacies, riders, Admin, and four internal departments (Customer Service,
Delivery Management, Coupons, Inventory).

**Backend: PHP 8.1+ (object-oriented, Composer PSR-4) · Database: MySQL / MariaDB · Frontend: React + Vite (PWA)**

The React app only displays screens and calls the PHP API (`/api/...`). All business rules, security
checks and database work run in PHP (`backend/`). See [docs/TECH_STACK.md](docs/TECH_STACK.md).

---

## Quick start (Windows + XAMPP)

### 1. Install the tools

| Tool | Version | Why |
|---|---|---|
| **XAMPP** | 8.2 or newer (includes **PHP 8.2+**, MySQL/MariaDB, phpMyAdmin) | Runs the PHP API and the database |
| **Node.js** | 20.19+ (22 LTS recommended) | Only to run/build the React screens |
| **Git** | Any | Get the project |
| Composer | Optional | `composer dump-autoload` (the API also works without it) |

Check PHP: `C:\xampp\php\php.exe -v` must show **8.1 or newer**. Tip: add `C:\xampp\php` to your Windows
PATH so you can type `php`.

### 2. Get the project

```powershell
git clone https://github.com/blockc-project/MedEx-Olongapo.git medex
cd medex
npm install
```

### 3. Start MySQL and create the database

Open the **XAMPP Control Panel** and start **MySQL** (and **Apache** if you use phpMyAdmin).
Import these files **in this order** (phpMyAdmin → Import, or the command line):

| # | File | What it does |
|---|---|---|
| 1 | `database/medex_mysql_schema.sql` | Creates `medex_olongapo`: 35 tables, views, keys |
| 2 | `database/medex_sample_data.sql` | Demo accounts and data (password `MedExDemo!2026`) |
| 3 | `database/medex_php_backend.sql` | PHP backend tables (sessions, rate limits, payments…) — optional, the API creates them itself |
| 4 | `database/medex_reports_window_functions.sql` | Report views using window functions + tuning indexes |
| 5 | `database/medex_security_roles.sql` | Database roles and least-privilege users (run as root) |

Command line (PowerShell, from the project folder):

```powershell
cmd /c "C:\xampp\mysql\bin\mysql.exe -u root < database\medex_mysql_schema.sql"
cmd /c "C:\xampp\mysql\bin\mysql.exe -u root medex_olongapo < database\medex_sample_data.sql"
cmd /c "C:\xampp\mysql\bin\mysql.exe -u root medex_olongapo < database\medex_reports_window_functions.sql"
cmd /c "C:\xampp\mysql\bin\mysql.exe -u root < database\medex_security_roles.sql"
```

### 4. Create your settings file

```powershell
Copy-Item .env.example .env
```

The defaults match XAMPP (user `root`, empty password).

### 5. Run it (two terminals)

```powershell
# Terminal 1 — PHP API on http://localhost:8000
C:\xampp\php\php.exe -S localhost:8000 -t backend/public backend/public/router.php
#   (or, if php is on your PATH:  npm run dev:api)

# Terminal 2 — React screens on http://localhost:3000 (calls the PHP API automatically)
npm run dev
```

Open **http://localhost:3000**. Check the API directly at http://localhost:8000/api/health
(`"databaseConnected": true` means MySQL is working).

### 6. Log in

Demo logins are in **[ACCOUNTS.md](ACCOUNTS.md)** (password `MedExDemo!2026`). Admin (`admin@medex.ph`)
uses `ADMIN_INITIAL_PASSWORD` from `.env` (default `MedExAdmin!2026`).

### Run everything from one PHP server (like production)

```powershell
npm run build                     # creates dist/ (the built React app)
C:\xampp\php\php.exe -S localhost:8000 -t backend/public backend/public/router.php
```

Open http://localhost:8000 — PHP serves both the API and the website.

---

## How the PHP backend is organized (OOP)

```
uploads/                    Uploaded files (private, outside the web folder; not in Git)
backend/
├── public/index.php        Front controller: every request enters here
├── routes.php              All 77 API routes → Controller::method
├── bootstrap.php           Composer PSR-4 autoload (MedEx\ → src/) + .env loading
├── src/
│   ├── Core/               App (request pipeline), Container (dependency injection),
│   │                       Database (PDO, prepared statements, transactions), Config, Env, SchemaManager
│   ├── Http/               Request, Response, Router
│   ├── Middleware/         Middleware interface, SecurityHeaders, FieldRules
│   ├── Auth/               AuthUser, Authenticator, TokenService, PasswordHasher, RateLimiter, Rbac
│   ├── Controllers/        One controller per feature (extends the abstract Controller)
│   ├── Services/           OrderPlacementService, PayMongoService, InventoryLedger, Notifier,
│   │                       RealtimeBus, UploadService, AuditLog, ReportEscalationService
│   ├── Rules/              MedexRules, WorkflowRules (state machines), CouponRules, InputRules, ValidationResult
│   ├── Exceptions/         HttpException and subclasses (turned into JSON errors)
│   └── Support/Val.php     Safe conversion of request input
├── bin/                    CLI: routes.php (list routes), escalate-reports.php (cron job)
├── tests/run.php           Unit tests (no database needed)
```

**Request flow:** `public/index.php` → `App` → `SecurityHeaders` → `FieldRules` → `Router` → `XController::action()`
→ `Rules` / `Services` → `Database` (PDO) → JSON `Response`.

**Where each module lives:**

| Module | Controllers / services |
|---|---|
| 1 User (+ Order, Payment, Emergency, Locator, Feedback) | `AuthController`, `ProfileController`, `OrderController` + `OrderPlacementService`, `PaymentController` + `PayMongoService`, `AlertController`, `EmergencyController`, `ReviewController`, `StateController` |
| 2 Store | `StoreController`, `ProductController` |
| 3 Return and Refund | `ReturnController`, `WorkflowRules::canTransitionReturnRefundStatus` |
| 4 Inventory Management | `ProductController`, `InventoryLedger`, `StateController` (oversight data) |
| 5 Rider | `RiderController` |
| 6 Delivery | `DeliveryController`, `DeliveryManagementController` |
| 7 Coupons Handler | `CouponController`, `CouponRules` |
| 8 Customer Service | `ReportController`, `ReportEscalationService`, `ReturnController::csResolve`, `NotificationController` |
| 9 Admin | `AdminController`, `Rbac`, `AuditLog` |

**OOP principles used:** encapsulation (private state, e.g. `Database` hides PDO), inheritance (all controllers
extend `Controller`; exceptions extend `HttpException`), interfaces/polymorphism (`Middleware`), dependency
injection (`Container`), and patterns: Front Controller, Router, Middleware pipeline, Service layer,
Value Objects (`AuthUser`, `ValidationResult`), State machine (`WorkflowRules`).

---

## Deploy to Sevalla

1. Push the repository to GitHub.
2. In Sevalla, create a **Database** (MySQL) and import the SQL files from step 3 (in order).
3. Create an **Application** from the repository. Build type: **Dockerfile** (the `Dockerfile` in the root builds the
   React app, then runs PHP 8.3 + Apache).
4. Add **Environment variables**: `MYSQL_HOST`, `MYSQL_PORT`, `MYSQL_USER`, `MYSQL_PASSWORD`, `MYSQL_DATABASE`
   (from the Sevalla database's internal connection), `SESSION_SECRET` (long random text), `APP_ENV=production`,
   `APP_URL=https://<your-app>.sevalla.app`, and optionally `PAYMONGO_SECRET_KEY`, `PAYMONGO_WEBHOOK_SECRET`.
5. Add a **persistent disk** to the application (for uploaded prescriptions and photos) and set
   `UPLOADS_DIR` to its mount path. Without it, uploads are lost on every redeploy.
6. Deploy, then open `https://<your-app>.sevalla.app/api/health` and confirm `"databaseConnected": true`.
7. Optional cron (Sevalla Cron Job / any scheduler): `php backend/bin/escalate-reports.php` every 15 minutes.
   (The API also runs this automatically while people use the app.)

---

## Automated tests

```powershell
php backend/tests/run.php                   # PHP backend rules (npm run test:api)
npm test                                    # frontend rules
npx tsc --noEmit                            # type check
```

The end-to-end scenario test (85 scenarios over HTTP, on a separate test database) is described in
[tests/e2e/README.md](tests/e2e/README.md).

## Database backups

`database/backup.sh` (Git Bash / Linux) or `database/backup.bat` (Windows) create a dated `mysqldump`
in `database/backups/` and keep 14 days. Sevalla also takes automatic daily database backups.

---

## Troubleshooting

| Problem | Fix |
|---|---|
| `/api/health` shows `"databaseConnected": false` | MySQL isn't running or `.env` is wrong. Start MySQL in XAMPP and check `MYSQL_PASSWORD`. `/api/auth/bootstrap-status` shows the reason (`auth_failed`, `unknown_database`, …). |
| **`Access denied for user 'root'`** | Your MySQL root has a password. Put it in `MYSQL_PASSWORD` in `.env`. |
| **`Unknown database 'medex_olongapo'`** | Import `medex_mysql_schema.sql` first. |
| PHP error about `readonly` or `never` | Your PHP is older than 8.1. Update XAMPP (8.2+). |
| `'php' is not recognized` | Use the full path `C:\xampp\php\php.exe`, or add `C:\xampp\php` to PATH. |
| Port 8000 or 3000 already in use | Close the other terminal running it, or pick another port (`-S localhost:8001` and set `PHP_API_URL=http://localhost:8001` before `npm run dev`). |
| Demo accounts say "Invalid email or password" | You imported an older `medex_sample_data.sql`. Drop the database and import both files again. |
| Can't log in as Admin | Check `ADMIN_INITIAL_PASSWORD` in `.env` (applied while the admin has no password), or use the Admin Password Setup button. |
| Customer sign-up says only Gmail is allowed | That's a rule: customers, pharmacies and riders use `@gmail.com`; staff use `@demo.medex.ph`. |

## Notes

- Payments run in **GCash sandbox (test) mode** until a PayMongo key is set; no real money moves.
- Live updates: the browser checks `/api/realtime/poll` every 4 seconds.
- The demo Gmail addresses are made up and exist only in your database.
