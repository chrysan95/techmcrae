<p align="center"><img src="logo.svg" width="350" alt="Tech Mcrae Logo"></a></p>
<p align="center">Employee Information System (Sistem Informasi Kepegawaian) that took care of employees' attendance and leave requests</p>

## Overview

**Tech McRae** is a Laravel-based HR / employee information system with two workspaces:

| Workspace | Who | Entry route |
|---|---|---|
| **Admin Workspace** | Users with `role = admin` | `/dashboard` |
| **Employee Portal** | Any authenticated employee | `/portal` |

Unauthenticated users land on `/` (login overlay). After login, users are redirected by role: admins to `/dashboard`, employees to `/portal`.

Attendance is protected against cheating with **face verification**. A Python face service turns selfies into embeddings, and **PostgreSQL + pgvector** searches them. A head-turn liveness check and an office **GPS geofence** add further protection (see [Face-Verified Attendance](#face-verified-attendance)).

---

## Features

### Authentication
- Log in with **email** or **Employee ID** (`TMCXXXX`); the type is auto-detected with `FILTER_VALIDATE_EMAIL`. Login is case-insensitive.
- Session-based auth (`Auth::login`) with "remember me" support.
- The login form is a **CSS overlay** above the dashboard and fades out after a successful login (`login_success` flash + `@session` check).
- Role-based access through a custom `RoleMiddleware`, registered as the `role` alias in `bootstrap/app.php`.
- **CSRF protection on every POST route, with no exclusions.** Expired or stale tokens (HTTP 419) are handled gracefully in `bootstrap/app.php`:
  - AJAX requests get a JSON 419 response and the page reloads with a fresh token.
  - A stale `/logout` still logs the user out.
  - Any other form redirects back with a "session expired" message.

### Admin Workspace
| Module | Route | Controller | View |
|---|---|---|---|
| Dashboard | `GET /dashboard` | `AdminDashboardController@index` | `admin/dashboard.blade.php` |
| Leave Status | `GET /leave/status` | `LeaveStatusController@index` | `admin/leavestatus.blade.php` |
| Leave Requests | `GET /leave/requests` | `LeaveRequestController@index` | `admin/leavereq.blade.php` |
| Approve one | `POST /leave/requests/{id}/approve` | `LeaveRequestController@approve` | — |
| Reject one | `POST /leave/requests/{id}/reject` | `LeaveRequestController@reject` | — |
| Approve all pending | `POST /leave/requests/approve-all` | `LeaveRequestController@approveAllPending` | — |
| Employees | `GET /employees` | `EmployeeController@index` | `admin/employee.blade.php` |
| Attendance Records | `GET /attendance/records` | `AttendanceController@index` | `admin/attendance.blade.php` |
| Attendance selfie | `GET /attendance/selfie/{employee}/{date}/{in\|out}` | `AttendanceController@selfie` | — |

- **Dashboard**: a personalised welcome using the logged-in admin's name, plus:
  - stat cards for Employees, WFO, WFH, Absent and On Leave;
  - a yearly attendance line chart (this year vs last year) and an attendance donut chart;
  - a Today / Week / Month period toggle;
  - notifications.
- **Leave Requests**:
  - a three-layer modal system (detail → confirm → result) with AJAX approve/reject;
  - a leave consumption summary;
  - six colour-coded leave types: annual, sick, emergency, maternity, paternity and unpaid.

  Request IDs use the format `LR-YYYY-NNNN`. The approving admin's `employee_id` is stored as `admin_id`.
- **Leave Status**: a 28-day Gantt chart, team on-leave rate bars, a striped on-leave table and a "returning soon" section.
- **Attendance Records**:
  - a **Verification** column: `Face OK`, `Flagged` or `Not verified`. Hover over it for the face distance, the distance from the office and the flag reason;
  - a **Flagged** filter tab;
  - links that open the clock-in and clock-out selfies.

### Employee Portal
| Action | Route | Controller |
|---|---|---|
| Portal page | `GET /portal` | `EmpPortalController@index` |
| Liveness challenge | `GET /portal/face/challenge` | `EmpPortalController@faceChallenge` |
| Register face | `POST /portal/face/enroll` | `EmpPortalController@enrollFace` |
| Clock in | `POST /portal/clock-in` | `EmpPortalController@clockIn` |
| Clock out | `POST /portal/clock-out` | `EmpPortalController@clockOut` |
| Request leave | `POST /portal/leave-request` | `EmpPortalController@requestLeave` |
| Withdraw leave | `POST /portal/leave/{id}/withdraw` | `EmpPortalController@withdrawLeave` |

- **Clock-in/out state machine:** `ready_to_clock_in` → `clocked_in` → `day_complete` (or `leave_active`).
- **Face-verified clock in/out:**
  - On first use, the clock button opens **Register Your Face**.
  - After that, clock-in and clock-out open a camera window with a face guide, a countdown and a head-turn prompt.
  - The clock-in window also shows the employee's distance from the office.
- **Work location** selection (Office / Home). Office requires being inside the geofence.
- **Live indicators:** a live clock and a live worked-hours timer. The expected clock-out indicator shows ✕ until the expected time is reached, and stays ✕ if the employee clocked out early.
- **Leave request rules,** enforced on the server and mirrored in the browser:
  - **Quota:** requested days can't exceed the remaining quota for that leave type. The quota is calculated as `allocation_limit − (Approved + Pending days)` within the type's reset period (`Monthly` or `Yearly`). Pending requests reserve days, so requests can't be stacked past the limit.
  - **No overlap:** a new request can't overlap an existing **Pending** or **Approved** request.
  - **Eligibility:** Maternity is only offered to `F` employees and Paternity only to `M` employees.
  - **No double submits:** the checks run inside a DB transaction with a row lock, so two quick submissions can't both pass.
  - **Error feedback:** a violation keeps the form input and shows an inline message plus an error pop-up.
- **Request history** with withdraw for pending requests.
- **Standalone layout** (does not extend `layouts.app`).

---

## Face-Verified Attendance

### Why
A plain "Clock In" button is easy to cheat: a friend can clock in for you, or you can claim to be at the office while at home. Every clock-in and clock-out now has to pass these checks:

| Cheating method | Stopped by |
|---|---|
| A friend clocks in on your account (buddy punching) | Vector search: the closest registered face must be the account owner |
| Holding up a printed photo or a phone picture | Head-turn liveness check (a flat picture can't turn its head) |
| Replaying old photos or a recorded request | One-time challenge, valid for 90 s and usable once |
| Registering one face on two accounts | Duplicate-face check during registration |
| Clocking in as "Office" from home | GPS geofence around the office |
| Faking the clock-in time | The time is set by the server, not the browser |

### Architecture

```
Browser (portal.js)                Laravel (app)                         face (Python)          db (PostgreSQL + pgvector)
──────────────────                 ─────────────                         ─────────────          ──────────────────────────
GET  /portal/face/challenge  ───▶  random direction + nonce in session
capture front + turned photos
POST /portal/clock-in        ───▶  1. check nonce (single use)
     frames[], lat, lng            2. geofence (WFO)
                                   3. POST /analyze  (X-Service-Token) ─▶ YuNet: find face + landmarks
                                                                          SFace: 128-d embedding
                                                    ◀── faces, yaw, face_ratio, embedding
                                   4. liveness rules
                                   5. nearest-neighbour search ───────────────────────────────▶  embedding <=> query
                                                                                                  ORDER BY … LIMIT 5
                                                    ◀───────────────────────────────────────────  top matches
                                   6. top match == this employee?
                                   7. save attendance + audit columns ────────────────────────▶  attendances
◀── JSON { ok, modal } / { message }
```

### The face service (`face-service/`)
- A **FastAPI + OpenCV** container with two OpenCV Zoo models, downloaded at build time:
  - **YuNet** detects faces and 5 landmarks (eyes, nose tip, mouth corners).
  - **SFace** turns an aligned face into a **128-number embedding**, L2-normalised. Photos of the same person give vectors that point in nearly the same direction.
- `POST /analyze` takes 1–6 images and returns, for each one: `faces` (count), `yaw` (head turn), `face_ratio` (face width ÷ image width) and `embedding`.
- It **makes no decisions**. All rules live in `app/Services/FaceVerifier.php`.
- It is only reachable on the private `backend` network, and every request must carry the `FACE_SERVICE_TOKEN` header. The token lives only in `.env.docker` and is never sent to the browser.

### Liveness (head-turn challenge)
`yaw = (nose_x − midpoint_of_eyes_x) ÷ distance_between_eyes`

- The front photo(s) must be about 0 (`|yaw| ≤ FACE_FRONT_MAX_YAW`).
- The last photo must be turned in the **random** direction the server chose (`|yaw| ≥ FACE_TURN_MIN_YAW`).
- The front and turned photos must be the same person (cosine similarity ≥ `FACE_SAME_PERSON_MIN_SIM`).

A flat photo keeps the same nose-to-eyes ratio however it is tilted, so it can't pass.

### Vector search (pgvector)
Embeddings are stored in `face_embeddings.embedding VECTOR(128)` with an **HNSW** index using cosine distance:

```sql
CREATE INDEX idx_face_embeddings_hnsw ON face_embeddings USING hnsw (embedding vector_cosine_ops);

SELECT employee_id, embedding <=> CAST(? AS vector) AS distance
FROM face_embeddings
ORDER BY embedding <=> CAST(? AS vector)
LIMIT 5;
```

This is a **1:N identification**: the photo is compared with every employee, not just the account owner. The check passes only if the closest match is the logged-in employee and `distance ≤ FACE_MATCH_MAX_DISTANCE`. If the closest face belongs to someone else, the attempt is rejected and logged (`Face matched a different employee`).

### Flow
1. **Register (once):** 3 straight photos + 1 turned photo → liveness check → duplicate-face check against other employees → 3 embeddings saved.
2. **Clock in:** 1 straight + 1 turned photo + GPS → geofence (WFO) → liveness check → vector search → attendance saved with the face distance, matched ID, GPS position, distance from the office and selfie.
3. **Clock out:** same as clock-in. The location is recorded, but there is no geofence.
4. **Flagged** (saved, but highlighted for the admin): borderline face match, WFH with no location shared, or the geofence turned off.

### Settings (`.env.docker`)
| Variable | Default | Meaning |
|---|---|---|
| `FACE_SERVICE_URL` | `http://face:8000` | Face service address on the Docker network |
| `FACE_SERVICE_TOKEN` | — | Shared secret between Laravel and the face service |
| `FACE_MATCH_MAX_DISTANCE` | `0.60` | Max cosine distance to accept a match (lower = stricter) |
| `FACE_SAME_PERSON_MIN_SIM` | `0.30` | Min similarity between the front and turned photos |
| `FACE_FRONT_MAX_YAW` | `0.12` | How straight the front photo must be |
| `FACE_TURN_MIN_YAW` | `0.15` | How far the head must turn |
| `FACE_MIN_FACE_RATIO` | `0.12` | Minimum face size in the frame |
| `OFFICE_GEOFENCE_ENABLED` | `true` | Enforce the office radius for WFO |
| `OFFICE_LAT` / `OFFICE_LNG` | Jakarta | Office coordinates |
| `OFFICE_RADIUS_M` | `300` | Allowed distance from the office (metres) |
| `OFFICE_MAX_ACCURACY_M` | `200` | Reject GPS readings less accurate than this |

### Admin commands
```bash
# Remove a registered face so the employee can register again
docker compose --env-file .env.docker exec app php artisan face:reset TMC0001
```

### Limitations
- A pre-recorded video that turns both ways, or a fake-GPS app, can still get through. This is a school project, not a certified biometric system.
- The first registration trusts whoever is in front of the camera. If it goes wrong, an admin resets it with `face:reset`.
- The camera and GPS only work on **HTTPS or localhost**. Use the ngrok link for demos.

---

## Tech Stack

| Layer | Technology |
|---|---|
| Backend | PHP 8.3 (8.2+ supported), Laravel 12 (`bootstrap/app.php` `Application::configure()` style) |
| Database | **PostgreSQL 17 + pgvector** (Docker image `pgvector/pgvector:pg17`) for app data and face vectors |
| Face AI | Python 3.12, FastAPI, OpenCV (YuNet detector + SFace recognizer) |
| Web server | Apache 2.4 + `mod_php` (Docker image `php:8.3-apache`) |
| Containers | Docker, Docker Compose v2 |
| Monitoring | Prometheus + Grafana (`spatie/laravel-prometheus` metrics at `/prometheus`) |
| Templating | Blade |
| Styling | Custom CSS with CSS custom properties (no CSS framework) |
| Fonts / Icons | Google Fonts: **Alfa Slab One** (headings), **Poppins** (body); **Material Symbols Rounded** (icons) |
| Charts | **Chart.js** (jsDelivr CDN) |
| Client JS | Vanilla JavaScript (`fetch()`, `getUserMedia`, Geolocation API, `Intl.DateTimeFormat`, `setInterval`) |
| Timezone | `Asia/Jakarta` (WIB) |

---

## Data Visualization

All charts on the admin dashboard use **Chart.js**, loaded in `resources/views/layouts/app.blade.php`:

```html
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
```

### 1. Attendance Line Chart (`#attendanceLineChart`)
- Type: `line`, two datasets — **this year** vs **last year** monthly attendance percentage.
- Data built in `AdminDashboardController@index` as `$chartData` and passed to Blade.
- Injected into JavaScript with `@json($chartData['this_year'])` / `@json($chartData['last_year'])`.
- Summary stats under the chart: **Avg This Year**, **Peak Month**, **YoY Change**.

### 2. Attendance Donut Chart (`#attendancePieChart`)
- Type: `doughnut`, segments for WFO / WFH / Absent / On Leave.
- Center label shows the total and current period (`TOTAL · TODAY`, etc.).
- Legend rendered from server HTML (`pieData.html_legend`).

### 3. Leave Status Visuals (HTML/CSS, no chart library)
- **28-day Gantt chart** — leave ranges drawn as colored bars per employee, color mapped per leave type.
- **Team on-leave rate bars** — percentage bars per department.

### Layout note
Charts sit in CSS grid panels using `grid-template-columns: minmax(0, 1fr)` and fixed-height `.chart-wrapper` containers with `maintainAspectRatio: false`, preventing canvas overflow on resize.

---

## Real-Time Behavior

The app does not use WebSockets; "real-time" is achieved client-side with timers and AJAX.

### 1. Live Clock (Employee Portal) — `public/portal.js`
- Formats current time in `Asia/Jakarta` using `Intl.DateTimeFormat` (`formatToParts`), independent of the user's device timezone.
- Updates the big clock, header date, and clock-in modal every second:

```js
setInterval(() => { tickClock(); tickWorked(); }, 1000);
```

### 2. Live Worked-Hours Timer
- Server passes `check_in_epoch_ms` and `expected_epoch_ms` through `window.PORTAL`:

```blade
<script>window.PORTAL = @json($portal);</script>
```

- While `state === 'clocked_in'`, `tickWorked()` renders `Date.now() - checkInEpochMs` as `HH:MM:SS` and flips the expected-out icon (`close` → `check`) once the expected time is reached.
- A separate `setInterval(tickClockOutModal, 1000)` keeps the clock-out modal time current.

### 3. Dashboard Period Toggle (AJAX hot-swap)
- Clicking **Today / Week / Month** calls:

```js
fetch(`${window.location.pathname}?period=${period}`, {
  headers: { 'X-Requested-With': 'XMLHttpRequest' }
});
```

- `AdminDashboardController` detects `$request->ajax()` and returns JSON (`stats`, `pieData`).
- Stat cards update in place, and the donut chart is updated without re-rendering:

```js
const chart = Chart.getChart('attendancePieChart');
chart.data.datasets[0].data = data.pieData.values;
chart.update();
```

### 4. Leave Approve / Reject (AJAX)
- Confirm modal submits via `fetch()` with an `X-CSRF-TOKEN` header; the result modal is shown without a full page reload.

### 5. Face Camera (AJAX)
- `FaceCam` in `portal.js` starts the webcam when a camera modal opens and stops it when the modal closes.
- It takes the photos (JPEG via `<canvas>`) and posts them as `FormData` with `fetch()`. The success modal opens without a page reload; errors show inside the camera modal.

---

## Project Structure

```
tech-mcrae/
├── app/
│   ├── Http/
│   │   ├── Controllers/
│   │   │   ├── Controller.php
│   │   │   ├── AuthController.php
│   │   │   ├── AdminDashboardController.php
│   │   │   ├── AttendanceController.php
│   │   │   ├── EmployeeController.php
│   │   │   ├── EmpPortalController.php
│   │   │   ├── LeaveRequestController.php
│   │   │   └── LeaveStatusController.php
│   │   └── Middleware/
│   │       └── RoleMiddleware.php
│   ├── Models/
│   │   ├── Employee.php
│   │   ├── Attendance.php
│   │   ├── LeaveRequest.php
│   │   ├── LeaveType.php
│   │   └── LeaveBalance.php
│   ├── Providers/
│   │   └── PrometheusServiceProvider.php   # /prometheus gauges
│   └── Services/
│       ├── FaceVerifier.php     # liveness, pgvector search, geofence, enrollment
│       └── FaceCheckFailed.php  # user-safe error for failed checks
├── bootstrap/
│   └── app.php                  # middleware alias + 419 (CSRF) handler
├── config/
│   └── services.php             # face + office settings
├── docker/
│   ├── entrypoint.sh
│   ├── apache/000-default.conf
│   ├── php/php.ini
│   └── postgres/init/
│       ├── 01-techmcrae.sql     # schema (incl. pgvector) + seed data
│       └── 02-app-role.sh       # least-privilege DB role for Laravel
├── face-service/                # Python face embedding service
│   ├── app.py
│   ├── requirements.txt
│   └── Dockerfile
├── monitoring/
│   └── prometheus.yml
├── public/
│   ├── css/
│   │   ├── style.css
│   │   ├── style2.css
│   │   ├── style3.css
│   │   └── portal.css
│   ├── logo.svg
│   ├── script.js                # sidebar, dropdowns, table filters (admin layout)
│   └── portal.js                # live clock, timers, portal modals, face camera, leave validation
├── resources/views/
│   ├── layouts/app.blade.php
│   ├── auth/guest_entry.blade.php
│   ├── admin/
│   │   ├── dashboard.blade.php
│   │   ├── leavereq.blade.php
│   │   ├── leavestatus.blade.php
│   │   ├── employee.blade.php
│   │   └── attendance.blade.php
│   └── portal.blade.php
├── routes/
│   ├── web.php
│   └── console.php              # face:reset command
├── tests/Feature/               # PHPUnit feature tests (run by CI)
├── .github/workflows/ci.yml     # GitHub Actions: unit-tests + docker-e2e
├── Dockerfile
├── docker-compose.yml
├── docker-compose.monitoring.yml
├── .dockerignore
├── .env.docker.example
└── .env.db.example
```

---

## Database

PostgreSQL 17 with the `vector` extension. One database holds both the app data and the face vectors.

| Table | Purpose | Key columns |
|---|---|---|
| `employees` | Users (Authenticatable) | `employee_id` (`TMCXXXX`), `name`, `email`, `password` (bcrypt), `gender`, `role` (`admin` / `employee`), `department` |
| `attendances` | One row per clock-in / clock-out | PK (`employee_id`, `attendance_date`, `status`), `attendance_hour`, `type` (`WFO` / `WFH`), `status` (`Check In` / `Check Out`) |
| ↳ audit columns | Anti-cheat evidence | `face_distance`, `matched_employee_id`, `liveness_passed`, `latitude`, `longitude`, `location_accuracy_m`, `office_distance_m`, `selfie_path`, `flagged`, `flag_reason` |
| `face_embeddings` | Vector store | `employee_id`, `embedding VECTOR(128)` (HNSW, cosine) |
| `leave_types` | Leave type master | `leave_type_id`, `leave_name`, `allocation_limit`, `reset_frequency` (`Monthly` / `Yearly`) |
| `leave_requests` | Leave submissions | `id` (shown as `LR-YYYY-NNNN`), `employee_id`, `leave_type_id`, `leave_from`, `leave_to`, `leave_days`, `reason`, `status` (`Pending` / `Approved` / `Rejected`), `admin_id`, `requested_at`, `updated_at` |
| `employee_leave_balances` | Remaining quota per type | `employee_id`, `leave_type_id`, `remaining`, `updated_at` |

Notes:
- `updated_at` is kept current by the `set_updated_at()` trigger, which replaces MySQL's `ON UPDATE current_timestamp()`.
- Laravel connects as `techmcrae_app`, a role with only `SELECT/INSERT/UPDATE/DELETE`, created by `02-app-role.sh`. The `postgres` superuser owns the schema and the extension.
- Selfies are stored in `storage/app/private/attendance/<date>/` (the `app_storage` volume) and are only visible to admins.

`config/auth.php` must point the `users` provider to the `Employee` model:

```php
'providers' => [
    'users' => [
        'driver' => 'eloquent',
        'model'  => App\Models\Employee::class,
    ],
],
```

---

## Requirements

- Docker Desktop with Compose v2 (recommended), **or**:
- PHP **8.2+** with extensions: `pdo_pgsql`, `mbstring`, `openssl`, `tokenizer`, `xml`, `ctype`, `json`, `bcmath`, `fileinfo`
- Composer 2.x
- PostgreSQL 17 with the **pgvector** extension
- Python 3.12 (only if you run the face service outside Docker)
- Git

---

## Running with Docker

### What runs

| Service | Image | URL / Port | Purpose |
|---|---|---|---|
| `app` | built from `Dockerfile` (`techmcrae-app:1.1`) | http://localhost:8080 | Laravel on Apache + PHP 8.3 |
| `db` | `pgvector/pgvector:pg17` | internal only (`db:5432`) | PostgreSQL + vector store |
| `face` | built from `face-service/` (`techmcrae-face:1.0`) | internal only (`face:8000`) | Face detection + embeddings |
| `ngrok` | `ngrok/ngrok:latest` | http://localhost:4040 (inspector) | Public HTTPS tunnel. Only starts with `--profile tunnel` (see [Sharing the App with ngrok](#sharing-the-app-with-ngrok)) |

All services share a private `backend` network. Only the app (8080) and the ngrok inspector (4040) are published to the host. `app` starts only after `db` and `face` report healthy.

### Docker files

```
tech-mcrae/
├── Dockerfile                    # Multi-stage build: Composer stage → php:8.3-apache runtime (pdo_pgsql), HEALTHCHECK on /health
├── docker-compose.yml            # app + db + face + ngrok (optional), volumes, healthchecks
├── docker-compose.monitoring.yml # Prometheus + Grafana (optional)
├── .dockerignore                 # Keeps vendor/, .env, caches, logs, face-service out of the app image
├── .env.docker.example           # Template for app config, DB credentials, face/office settings and ngrok token
├── face-service/Dockerfile       # python:3.12-slim + OpenCV + YuNet/SFace models
└── docker/
    ├── entrypoint.sh             # Runs on every app container start (waits for PostgreSQL)
    ├── apache/000-default.conf   # Apache vhost: DocumentRoot = public/, AllowOverride All
    ├── php/php.ini               # PHP overrides (copied to conf.d/zz-app.ini)
    └── postgres/init/            # Auto-run on the first start of an empty pg_data volume
```

### Steps

**1. Install Docker Desktop** (Windows: enable the WSL 2 backend).

```bash
docker --version
docker compose version
```

**2. Clone the repository and create the env file**

```bash
gh repo clone chrysan95/techmcrae
cd techmcrae
cp .env.docker.example .env.docker
```

Edit `.env.docker` and set at least:
- `DB_PASSWORD` and `DB_ROOT_PASSWORD`
- `FACE_SERVICE_TOKEN`: any long random string, for example from `openssl rand -hex 24`
- `OFFICE_LAT`, `OFFICE_LNG`, `OFFICE_RADIUS_M`: your office or campus location

All configuration lives in this one file: Laravel settings, the database credentials PostgreSQL is created with, the face/office settings and the ngrok token.

**3. Database**

The schema and seed data are already in `docker/postgres/init/01-techmcrae.sql`. They are only imported the first time the `pg_data` volume is created. To re-import, run `docker compose --env-file .env.docker down -v` (this deletes all database data, registered faces included).

**4. Build and start**

```bash
docker compose --env-file .env.docker up -d --build
docker compose logs -f app      # wait for "Database is up."
```

The first build of `face` downloads OpenCV and the two face models, so it takes a few minutes.

Always pass `--env-file .env.docker`. Docker Compose fills in `${...}` values in `docker-compose.yml` (DB credentials, `FACE_SERVICE_TOKEN`, `NGROK_AUTHTOKEN`) from `.env` by default, not from `.env.docker`. Without the flag, PostgreSQL gets created with the wrong or blank values.

**5. Open the app**

| What | Where |
|---|---|
| App | http://localhost:8080 |

Always use the same host (`localhost:8080`, not `127.0.0.1:8080`). Cookies are per host, and switching hosts causes CSRF mismatches. `localhost` also counts as a secure origin, so the camera works there without HTTPS.

**6. Try face attendance**

1. Log in as an employee (for example `TMC0001` / `password`).
2. Click the clock button. The first time, it opens **Register Your Face**. Allow camera access, look straight, then turn your head when asked.
3. Click the clock button again. It now opens **Clock In**. Choose Office or Home, then **Verify & Clock In**.
4. Log in as the admin (`TMC0099`) and open **Attendance Records** to see the Verification column, the Flagged tab and the selfies.

---

## Monitoring (Prometheus + Grafana)

```bash
docker compose --env-file .env.docker -f docker-compose.yml -f docker-compose.monitoring.yml up -d
```

| What | Where |
|---|---|
| Raw metrics | http://localhost:8080/prometheus |
| Prometheus | http://localhost:9090 (scrapes `app:80/prometheus` every 15 s) |
| Grafana | http://localhost:3000 (add data source `http://prometheus:9090`) |

Gauges exported by `PrometheusServiceProvider`:
- `app_employees_total`
- `app_admins_total`
- `app_pending_leave_requests`
- `app_employees_on_leave_today`
- `app_checked_in_today_wfo`
- `app_checked_in_today_wfh`
- `app_flagged_attendances_today`
- `app_registered_faces`

---

## Sharing the App with ngrok

[ngrok](https://ngrok.com) gives your local container a public HTTPS URL, so lecturers, friends or testers can open the app from anywhere without deploying it. The tunnel runs as the optional `ngrok` service in `docker-compose.yml`.

ngrok is also what makes **face attendance work on other devices**. Browsers only allow the camera and GPS on **HTTPS** pages (or `localhost`). Opening the app at `http://<your-LAN-IP>:8080` from a phone will show "Camera unavailable"; the ngrok `https://` link works.

### How it works

```
Visitor's browser ──HTTPS──▶ ngrok cloud ──tunnel──▶ techmcrae-ngrok container ──HTTP──▶ app:80
```

ngrok handles HTTPS and forwards plain HTTP to the `app` container over the internal `backend` network. It sends the original scheme and host in the `X-Forwarded-*` headers.

### Steps

**1. Get an authtoken**

Sign up at https://ngrok.com (free), then copy your token from https://dashboard.ngrok.com/get-started/your-authtoken. Put it in `.env.docker`:

```
NGROK_AUTHTOKEN=your_token_here
```

**2. Start the stack with the tunnel profile**

```bash
docker compose --env-file .env.docker --profile tunnel up -d --build
```

`--profile tunnel` turns on the `ngrok` service. ngrok waits until `app` reports healthy.

**3. Get the public URL**

Open the ngrok inspector at http://localhost:4040. It shows the URL and every request that goes through the tunnel. Or run:

```bash
curl -s http://localhost:4040/api/tunnels
```

The URL looks like `https://something-random.ngrok-free.dev`. Share that link.

**4. Stop sharing**

```bash
docker compose --env-file .env.docker stop ngrok
```

The app keeps running locally; only the public URL goes offline.

### Code change required for ngrok: trusted proxies

`bootstrap/app.php` trusts proxy headers:

```php
->withMiddleware(function (Middleware $middleware): void {
    $middleware->trustProxies(at: '*');
    // ...
})
```

**Why:** the request reaches Laravel as plain HTTP from the ngrok container. Without this line, Laravel ignores `X-Forwarded-Proto: https` and builds every `asset()`, `url()` and form `action` as `http://...`. The browser loads the page over HTTPS, so it blocks those links as mixed content: CSS and JS don't load and forms don't submit. With the proxy trusted, Laravel builds `https://<ngrok-host>/...` links.

`at: '*'` trusts any proxy. That's fine here because only ngrok sits in front of the app. On a real server, restrict it to your load balancer's IP.

### Notes and limitations (free plan)

- **The URL changes every time the ngrok container restarts.** To keep one fixed address, claim the free static domain in the ngrok dashboard (**Domains**) and set this in `.env.docker`:
  ```
  NGROK_COMMAND=http app:80 --url=your-name.ngrok-free.dev
  ```
- **Visitors see an ngrok warning page** on their first visit and must click **Visit Site**. The portal's own `fetch()` calls send `ngrok-skip-browser-warning`, so the warning page doesn't interrupt clock-in requests.
- **Geofence during demos:** WFO clock-in checks the visitor's real GPS against `OFFICE_LAT` / `OFFICE_LNG`. Set these to the place where you demo, demo with **Work From Home**, or set `OFFICE_GEOFENCE_ENABLED=false`. Records clocked in while the geofence is off are marked "Geofence disabled".
- **Your machine must stay on**, with Docker running, while others use the link.
- **Anyone with the link can reach the login page.** Share it only with people you trust, and stop the tunnel when you're done. All seeded accounts use the default password `password` (see [Known Limitations](#known-limitations)), so change them first.
- Leave `APP_URL` as `http://localhost:8080`. Laravel builds links from the incoming request's host, so you don't need to change it for each new tunnel URL.

### Without Docker (XAMPP / `php artisan serve`)

Install ngrok from https://ngrok.com/download, then:

```bash
ngrok config add-authtoken <your_token>
ngrok http 80      # Apache/XAMPP serving the app
ngrok http 8000    # or: php artisan serve
```

The `trustProxies` change above is needed here too. The face service must also be running and reachable at `FACE_SERVICE_URL`.

---

## Automated Testing (GitHub Actions)

Every push to `main` and every pull request runs the workflow in `.github/workflows/ci.yml`. Results show up in the repository's **Actions** tab and as a ✔ / ✘ next to each commit and PR.

### What the workflow does

The workflow has two jobs. `docker-e2e` only runs if `unit-tests` passes.

**1. `unit-tests`: PHPUnit feature tests against a real PostgreSQL + pgvector**

- Starts a `pgvector/pgvector:pg17` service container, installs PHP 8.3 (`pdo_pgsql`) and Composer dependencies.
- Imports every `.sql` file in `docker/postgres/init/`, the same schema Docker uses, so tests run on the real seeded data.
- Runs `php artisan test` and uploads the results as the `phpunit-report` artifact (`junit.xml`).

| Test file | What it checks |
|---|---|
| `tests/Feature/AuthTest.php` | Passwords are stored hashed; login with Employee ID or email; admins go to `/dashboard`; wrong or empty credentials are rejected |
| `tests/Feature/AccessIsolationTest.php` | An employee can't withdraw or see another employee's leave; employees get 403 on admin pages; guests are redirected to login |
| `tests/Feature/LeaveValidationTest.php` | End date before start date, unknown leave type, and maternity leave for male employees are rejected; a valid request is created |
| `tests/Feature/HealthTest.php` | `/health` returns `{"status":"ok","db":"up"}` |

Tests use `DatabaseTransactions`, so every row a test creates is rolled back afterwards.

**2. `docker-e2e`: the full Docker stack, end to end**

Builds the images and starts `app` + `db` + `face` with `docker compose up --wait`, then checks:

| Step | Passes when |
|---|---|
| Health check | `GET http://localhost:8080/health` succeeds |
| Passwords hashed by init SQL | No row in `employees` has a non-bcrypt password |
| pgvector and face service | The `vector` extension is installed and `face:8000/health` answers |
| Persistence | A row inserted before `docker compose down` / `up` is still there afterwards (the `pg_data` volume works) |
| Fault injection and recovery | With `db` stopped, `/health` returns **503**; after `db` restarts, `/health` recovers within 60 s |

Container logs are uploaded as the `compose-logs` artifact, even when a step fails.

### Viewing results

1. Open the repository on GitHub and go to **Actions → CI**.
2. Click a run to see each job and step. A failing step's log is expanded automatically.
3. Download `phpunit-report` or `compose-logs` from the **Artifacts** section at the bottom of the run page.

You can also run the workflow by hand from the Actions tab if you add `workflow_dispatch:` under `on:` in `ci.yml`.

### Running the tests locally

`phpunit.xml` defaults to an in-memory SQLite database, which doesn't have this project's tables, because the schema comes from the SQL file, not from migrations. Run the tests against a throwaway PostgreSQL container instead (PowerShell):

```powershell
# 1. Start a disposable PostgreSQL + pgvector with the schema imported (port 5433 so it doesn't clash)
docker run -d --rm --name techmcrae-test `
  -e POSTGRES_DB=techmcrae -e POSTGRES_USER=postgres -e POSTGRES_PASSWORD=root `
  -e APP_DB_USER=techmcrae_app -e APP_DB_PASSWORD=password `
  -p 5433:5432 -v "${PWD}/docker/postgres/init:/docker-entrypoint-initdb.d:ro" pgvector/pgvector:pg17

# 2. Wait ~10 seconds for the import, then run the tests
$env:DB_CONNECTION="pgsql"; $env:DB_HOST="127.0.0.1"; $env:DB_PORT="5433"
$env:DB_DATABASE="techmcrae"; $env:DB_USERNAME="postgres"; $env:DB_PASSWORD="root"
php artisan test

# 3. Remove the container (--rm deletes it on stop)
docker stop techmcrae-test
```

Don't point the tests at your real database. Transactions are rolled back, but the tests expect the seeded accounts with the default password.

### Adding a test

Create a class in `tests/Feature/` that extends `Tests\TestCase` and uses `DatabaseTransactions`, then push. CI picks it up automatically. Seeded accounts such as `TMC0001` (employee) and `TMC0099` (admin), both with the password `password`, are available in every test. To test face flows without the Python service, fake it with `Http::fake()`.

---

## Default Login

Log in with either the **email** or **Employee ID** of a seeded record:

| Role | Login | Password | Redirects to |
|---|---|---|---|
| Admin | `TMC0099` / `alfred@techmcrae.com` | `password` | `/dashboard` |
| Employee | `TMC0001` / employee email | `password` | `/portal` |

---

## Troubleshooting

| Problem | Fix |
|---|---|
| Charts not rendering | Browser needs internet access for the Chart.js CDN; check console for `Chart is not defined`. |
| Wrong clock / hours | Confirm `Asia/Jakarta` in `config/app.php`; portal JS formats in WIB regardless of device time. |
| CSS not loading | Confirm files are in `public/css/`; run `php artisan optimize:clear`. |
| `SQLSTATE[08006]` / connection refused | PostgreSQL not running or wrong `DB_HOST` / `DB_PORT` (`5432`). |
| `could not find driver` | PHP is missing `pdo_pgsql`. Rebuild the image with `--build`. |
| `relation "face_embeddings" does not exist` | The `pg_data` volume was created before the new schema existed. Run `down -v`, then `up` again. |
| `app` never starts / waits forever | `face` isn't healthy: `docker compose logs face`. The first build needs internet to download the models. |
| "Camera unavailable" / "The camera needs HTTPS" | Open the app at `http://localhost:8080` or through the ngrok `https://` link, not a LAN IP. |
| "Face verification is unavailable right now" | `face` container down, or `FACE_SERVICE_TOKEN` differs between `app` and `face`. Start with `--env-file .env.docker`. |
| "We couldn't recognise your face" | Better lighting, face inside the oval. If it keeps happening, raise `FACE_MATCH_MAX_DISTANCE` slightly (e.g. `0.65`). |
| "Liveness check failed" | Turn your head further in the arrow's direction, or lower `FACE_TURN_MIN_YAW` (e.g. `0.12`). |
| "You are … m from the office" | Wrong `OFFICE_LAT` / `OFFICE_LNG`, or demo with Work From Home. |
| Need to re-register a face | `docker compose --env-file .env.docker exec app php artisan face:reset TMC0001` |
| 403 on admin pages | Logged-in user's `role` is not `admin`. |
| ngrok container exits / `ERR_NGROK_4018` | `NGROK_AUTHTOKEN` missing or invalid. Start with `--env-file .env.docker` so the token is passed through. |
| Unstyled page or forms not submitting through ngrok | Mixed content: make sure `trustProxies(at: '*')` is in `bootstrap/app.php` and rebuild with `--build`. |
| CI `unit-tests` fails with `no such table` locally | You're on the default SQLite config. Set the `DB_*` env vars as in [Running the tests locally](#running-the-tests-locally). |
| ngrok URL stopped working | The free URL changes when the container restarts. Check http://localhost:4040 for the new one. |

---

## Known Limitations

- **Default seeded password**: every account in the seed data uses the password `password`. Change these before exposing the app to anyone you don't trust (including over ngrok).
- **Face verification is not certified biometrics**: a pre-recorded head-turn video or a fake-GPS app can still beat it, and the first face registration trusts whoever is in front of the camera.
- **No server-side pagination**: tables use `->get()` and filter client-side; large datasets will slow down. This was done only for testing because we only had a small dummy dataset.
- **Chart.js loaded unpinned from CDN** (`layouts/app.blade.php`): pin a version (e.g. `chart.js@4.4.1`) for reproducible builds; requires internet access in the browser.
- **No WebSockets**: real-time updates are client-side timers/AJAX, not pushed from the server.

### Resolved
- **Attendance cheating**: clock-in/out now requires face verification with liveness and a geofence (see [Face-Verified Attendance](#face-verified-attendance)).

---

## Stylesheets

| File | Loaded by | Covers |
|---|---|---|
| `bootstrap.min.css` | `layouts/app.blade.php` (line 9) | Bootstrap 5.3.8 base utilities and pagination styling |
| `style2.css` | `layouts/app.blade.php` (line 10) | Main content layout, admin dashboard, stat cards, dashboard grid, Chart.js overflow fixes, notifications panel, responsive breakpoints |
| `style.css` | `layouts/app.blade.php` (line 11) | Global reset, Poppins font, sidebar, sidebar nav and dropdown menus |
| `style3.css` | `layouts/app.blade.php` (line 12) | Login overlay, generic records pages (Employee, Attendance, Leave Requests), data tables, pills/badges (incl. verification pills and selfie links), empty states, leave summary panel, leave request modals (detail → confirm → result), Leave Status page (Gantt, on-leave bars, returning soon) |
| `portal.css` | `portal.blade.php` (line 9) | Employee portal only, including the face camera / enrollment modals: standalone, does not use the shared layout or any of the files above |

**Load order (admin pages):** `bootstrap.min.css` → `style2.css` → `style.css` → `style3.css` → `@yield('styles')`.
Later files override earlier ones, so page-specific rules belong in `style3.css` or a new file pushed via `@section('styles')`, without editing shared rules.

**Fonts:** Alfa Slab One (headings), Poppins (body), and Material Symbols Rounded (icons) load from Google Fonts in `layouts/app.blade.php` (lines 13–14). The portal loads its own copies plus the local `Redotic.ttf`.

---

## Use of AI

AI was used to help with the writing of this README and with the face verification / pgvector feature.