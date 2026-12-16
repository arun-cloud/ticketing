# Running the ticketing system locally

This repo has three parts:

| Folder | What it is | Source code? |
|---|---|---|
| `Backend/` | Laravel 12 API (tickets, auth, registration, chatbot, licensing) | Yes |
| `Frontend/` | Admin Panel (React, Vite) | **No, only the compiled `dist/` build** |
| `Student Portal/` | Student Portal (React, Vite) | **No, only the compiled `dist/` build** |

Because only the builds were delivered, the two web apps can be served but not
changed or rebuilt. Their API address is baked in at build time as
`http://127.0.0.1:8000` (used when the page is opened on `localhost`), so the
backend must run on port 8000.

## Requirements

- **PHP 8.4+** with the `sqlite3`/`pdo_sqlite`, `mbstring`, `xml`, `curl`, `zip`, `gd` extensions.
  `composer.json` says `^8.2`, but `composer.lock` pins Symfony 8 packages that need PHP >= 8.4.1,
  so `composer install` fails on PHP 8.2/8.3.
- Composer 2
- Node.js 18+ (only to serve the two built apps; no `npm install` needed)

## 1. Backend (terminal 1)

```bash
cd Backend
composer install
cp .env.example .env          # Windows: copy .env.example .env
php artisan key:generate
```

Edit `Backend/.env` and set at least:

```ini
APP_ENV=local
DB_CONNECTION=sqlite
# CORS: the backend only answers browsers from these origins
CHATBOT_ALLOWED_ORIGINS=http://localhost:5173,http://127.0.0.1:5173
# Store attachments on local disk instead of S3
ATTACHMENTS_DISK=public
LICENSE_ENFORCE=false
```

Create the database, seed it, and add two local logins:

```bash
touch database/database.sqlite        # Windows: type nul > database\database.sqlite
php artisan migrate --seed
php artisan rbac:sync-permissions --force
php artisan db:seed --class=LocalDemoUsersSeeder
php artisan storage:link
php artisan serve --host=127.0.0.1 --port=8000
```

`LocalDemoUsersSeeder` creates (local only, refuses to run in production):

- `admin@example.com` / `password` (admin)
- `student@example.com` / `password` (student)

Check: <http://127.0.0.1:8000/api/health> returns `{"status":"ok"}`.

## 2. Admin Panel + Student Portal (terminal 2)

```bash
node local-dev/serve.mjs
```

- Student Portal: <http://localhost:5173/>
- Admin Panel: <http://localhost:5173/admin/login>

Open them on `localhost` (not `127.0.0.1` or a LAN IP) so the origin matches
`CHATBOT_ALLOWED_ORIGINS`. The server also proxies `/api`, `/storage` and
`/sanctum` to the backend, for when the apps are opened from another host.

Why a custom server: the Admin Panel was built with base path `/dist/` and
routes under `/admin/...` (and `/en/admin/...`, `/ar/admin/...`), while the
Student Portal was built for `/`. `serve.mjs` reproduces that single-domain
layout, which is also how a production web server (nginx/Apache) needs to be
set up:

- `/dist/*` -> files in `Frontend/dist/`
- `/admin/*`, `/{locale}/admin/*` -> `Frontend/dist/index.html`
- `/api/*` -> Laravel (`Backend/public/index.php`)
- everything else -> `Student Portal/dist/` with fallback to its `index.html`

## Known blocker: "System unavailable" after login

Both compiled apps contain a vendor license check. After login they call
`GET /api/system/status`, and unless the response contains a license token
signed by the vendor's private key and bound to the current domain, they show
**"System unavailable. Please contact the system administrator."**

The backend deliberately skips the license on `localhost` when
`APP_ENV=local` (see `LicenseService::enforced()`), but the compiled frontends
do not have that exception, so even a local run is locked. It can only be
unlocked with a vendor-issued key:

```bash
php artisan license:install "<key from vendor>"
php artisan license:status
```

Ask the vendor for (1) a license key that covers `localhost` and your
production domain, and (2) the frontend source code for both apps.
