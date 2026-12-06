# Technology Stack

| Layer | Choice |
|---|---|
| Server-side language | PHP 8.1+ using the OOP paradigm: classes, namespaces (`MedEx\...`), interfaces (`Middleware`), abstract classes (`Controller`), Composer PSR-4 autoloading |
| Database | MySQL 8 / MariaDB (XAMPP locally; Sevalla managed MySQL in production), accessed with PDO prepared statements and transactions |
| Frontend | React 19 + Vite (installable PWA), Tailwind CSS. The browser only shows screens and calls the PHP REST API (`/api/...`) |
| Authentication | Passwords hashed with `password_hash()` and checked with `password_verify()`; only the hash is stored in `users.password_hash`. Sign-in returns a signed session token (HMAC-SHA256 with `SESSION_SECRET`, 24-hour expiry) recorded in `user_sessions`, so logout and suspensions revoke it. Role-based access control (RBAC) with per-user grant/revoke overrides |
| File storage | Uploaded prescriptions, return photos, store/rider documents and product photos are saved outside the public web folder (`uploads/` in the project, or a Sevalla persistent disk via `UPLOADS_DIR`). Private files are only served to the owner, the pharmacy involved, or Admin |
| Payments | GCash via PayMongo Checkout (webhook with signature verification); sandbox mode for demos. COD needs no gateway |
| Maps | Leaflet + OpenStreetMap data (Esri World Street Map tiles) |
| Notifications | In-system notifications (PHP + MySQL `notifications` table); live screen updates by polling `/api/realtime/poll` every 4 seconds |
| Deployment | Sevalla application hosting from GitHub (Dockerfile: PHP 8.3 + Apache), automatic SSL (HTTPS), Sevalla managed MySQL. Development in VS Code with XAMPP |

## Integrations

- **Hosting & database:** Sevalla (application hosting, managed MySQL, persistent disk for uploads)
- **Payments:** PayMongo (GCash). COD needs no gateway.
- **Maps:** Leaflet + OpenStreetMap (Esri tiles)
- **Notifications:** Built-in (PHP + MySQL), no third-party service

## Security and Privacy

- Passwords hashed with PHP `password_hash()` (bcrypt), never stored in plain text.
- HTTPS in production through Sevalla's automatic SSL.
- Database credentials, `SESSION_SECRET` and PayMongo keys are kept in environment variables, never in the code.
- Every query uses PDO prepared statements (protection against SQL injection).
- Role checks on every endpoint (RBAC); internal staff accounts can only be created by the Global Admin.
- Sign-in tokens are revoked on logout, suspension, rejection, role change and permission change.
- Login and admin-setup attempts are rate-limited (HTTP 429).
- Private files (prescriptions, IDs, permits) are stored outside the web folder and checked per request.
- Uploads are limited by type and size; SVG and unsafe links (`javascript:`, `http:`, `../`) are rejected.
- Idempotency keys on alerts, orders, payments, reports and returns prevent duplicates on retries.
- Transactions with row locks (`SELECT ... FOR UPDATE`) keep stock, coupons and delivery PINs consistent (ACID).
- Least-privilege database roles (`database/medex_security_roles.sql`) and nightly backups (`database/backup.sh`); Sevalla also keeps daily database backups.
- Follows the Philippine Data Privacy Act (public reviews hide personal details; PII filter on feedback text).

## Technical Limitations and Constraints

- Disasters degrade connectivity.
- Track only during active deliveries and active alerts.
- A browser app reads GPS only while the page is open, so live rider tracking needs the delivery screen to stay on.
- Uploaded files must be stored on a persistent disk (Sevalla) so they survive redeploys.
- Live updates use polling (every 4 seconds), so changes can take a few seconds to appear.
- Sevalla bills by usage; the database and application size must be chosen to fit the project budget.
