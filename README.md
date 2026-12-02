# TutorSphere 2.0

Private tutoring, CBT and school administration in **raw PHP + SQLite/MySQL**. Mobile-first, no Composer, no npm, no build step, no external UI assets. Each customer can run their own private instance from a single folder.

## Quick start

```bash
cd TutorSphere
php -S localhost:8000 router.php
```

Open <http://localhost:8000>. On first request the app creates `storage/app.sqlite`, builds the schema and seeds demo data.

| Role | Email | Password |
|---|---|---|
| Super Admin | `admin@tutorsphere.local` | `admin123` |
| Staff / Tutor | `tutor@tutorsphere.local` | `tutor123` |
| Student | `student@tutorsphere.local` | `student123` |
| Parent | `parent@tutorsphere.local` | `parent123` |

Change or delete these accounts before going live.

## Requirements

- PHP 8.1+ with `pdo_sqlite`, `mbstring`, `fileinfo`, `curl`
- `zip` extension only for the GitHub updater
- `pdo_mysql` only if you migrate to MySQL
- Apache/Nginx, or PHP's built-in server with `router.php`

Apache protection files are included for `config/`, `db/`, `inc/`, `storage/` and `assets/uploads/`. With Nginx deny `/storage/`, `/config/`, `/db/` and `/inc/`.

## What is included

### Design
- Inline SVG icon set (no emoji, no icon font, no external requests)
- Responsive app shell, accessible focus states, skip link, reduced-motion support
- White-label branding: name, tagline, logo, favicon, contact, timezone, login message, portal welcome text, footer and three theme colours
- Print-first report sheets sized for A4 or Letter

### Roles and people
- Super Admin, Staff/Tutor with granular permissions, Student, Parent
- One parent linked to one or many students
- Staff assigned to subjects and students
- **AI bulk onboarding** — paste a CSV, Excel column dump, WhatsApp list or messy notes; Groq detects roles, fixes emails and links parents. A standard CSV parser is always available without AI.
- Generated temporary passwords with a downloadable credentials CSV
- Account suspension, password reset, profile/timezone editing, audit log

### CBT engine with four modes
| Mode | Behaviour |
|---|---|
| **Timed exam** | Formal assessment, countdown, limited attempts, released results |
| **Practice** | Optional timer, unlimited retries, instant per-question checking and feedback |
| **Mock test** | Exam simulation with results held until the window closes |
| **Take-home** | Open-window assignment without a running clock |

Per exam: opening/closing window, duration (0 = untimed), attempts (0 = unlimited), pass mark, negative marking, shuffle questions/options, instructions, result-release policy (`immediately`, `after close`, `score only`, `manual release`) and answer-review toggle.

**AI question setting**
- Generate questions from topic, level, difficulty, language, type mix, points and extra instructions
- Build a whole draft exam from one sentence (settings + questions)
- Repair messy CSV question data before import
- Standard CSV import also works alone; a template is downloadable
- All AI output is previewed before it is saved

### Scores and report sheets
- Combined CBT + weighted manual assessments
- CSV export, score override, per-subject remarks and AI-drafted overall remarks
- **Report Designer**: unlimited saved templates with layout, paper, orientation, accent, typography, visible columns, watermark, grading legend, notes, custom footer and print CSS
- AI design: describe a report in plain language and Groq maps it to the saved template configuration
- Preview, print or save as PDF; student and parent portals use the default template

### Payments — manual verification only
No Paystack, Stripe, Flutterwave or webhook is used.
1. Parent opens an invoice and clicks **Notify payment**.
2. They submit the amount, method, reference, note and optional proof (stored privately).
3. The claim appears in the staff **verification queue**.
4. Staff check their bank/mobile-money records, then **Verify & post payment** or reject with a reason.
5. Only a verified claim creates a payment and updates the invoice. Receipts are printable.

Methods and parent instructions are editable in Branding. Partial payments and balances are supported.

### Database, backup and updates
- **Download SQL dump** — full schema + data for the current instance, generated on demand
- **Create snapshot** — stores a timestamped SQL file under `storage/backups/` (retention configurable)
- **Raw SQLite download** when using SQLite
- **GitHub updater** — set `owner/repo`, branch and optional private-repo token, check the latest commit, then deploy. Only application code is copied. `config/`, `storage/`, uploads and the database are preserved, and a snapshot is created before every update.
- SQLite → MySQL migration with connection test, transaction copy and safe switch-back

### AI configuration — Groq (free tier)

Groq provides a free API tier that is used for question setting, messy CSV repair, onboarding cleanup, report design and remark drafting.

**Get a free key**
1. Open <https://console.groq.com> and create an account with Google, GitHub or email. The free tier does not require a credit card.
2. Open <https://console.groq.com/keys>, click **Create API Key**, name it `TutorSphere`, and copy the key. It starts with `gsk_` and is shown only once.
3. In TutorSphere go to **Branding & AI → AI assistant — Groq**.
4. Enter:
   - **Groq API key:** the `gsk_...` key
   - **API base URL:** `https://api.groq.com/openai/v1`
   - **Model ID:** `llama-3.3-70b-versatile`, or any current model ID from <https://console.groq.com/docs/models>
   - **Temperature:** `0.4`
5. Click **Save settings**, then **Test Groq connection**.

Free keys are rate-limited. Use a separate key for each customer instance, never share or publish it, and remove it from the server if the instance changes hands. All AI calls are server-side; the key is never exposed to the browser.

AI is optional. If Groq is unavailable, CSV onboarding, standard question import, manual remarks, report design, payments, backups and updates still work.

### Security
- `password_hash` / `password_verify`
- CSRF tokens on every POST (form field or `X-CSRF-Token` header)
- Role and permission checks on every endpoint
- Private payment proofs served through an authenticated route
- Session cookie `HttpOnly`, `SameSite=Lax`; use HTTPS in production
- Audit trail for logins, payments, score edits, imports, AI actions, backups and updates

## File map

```
index.php          front controller + routing
router.php         safe router for `php -S`
auth.php           login / logout
dashboard.php      role-aware dashboards
admin.php          branding, AI settings, users, bulk import, subjects, audit
exams.php          exam builder, modes, AI generation, CSV import
cbt.php            exam runner, practice checking, grading, release
scores.php         score sheets, remarks, override, report sheets
reports.php        report template designer + AI design
payments.php       invoices, verification queue, receipts
portal.php         student/parent exams, report, fees, payment claims
migrate.php        backups, snapshots, GitHub updates, MySQL migration
profile.php        profile + password
config/            bootstrap + local DB config
db/                PDO adapter + schema/migrations/seeds
inc/app.php        helpers, RBAC, layout, grading
inc/icons.php      inline SVG icon set
inc/ai.php         Groq client, prompts, JSON repair, CSV normalisation
inc/report.php     report configuration + renderer
inc/backup.php     SQL dumps + GitHub updater
assets/            CSS, JS, logos
storage/           SQLite, backups, private proofs (web-blocked)
```

## MySQL migration

1. Create an empty MySQL database.
2. Open **Database & Updates**.
3. Enter host, port, database, user and password.
4. **Test connection**, then **Migrate data & switch**.

The current SQLite file is copied to `storage/app.sqlite.bak`, a SQL snapshot is created, all tables and rows are copied inside a transaction, and `config/db.local.php` switches the active driver. **Switch back to SQLite** is available on the same page; neither database is deleted.

## Backups and restore

- Click **Download SQL dump** for a fresh `.sql` file.
- Click **Create snapshot** to keep a copy on the server.
- Restore with any standard client, e.g. `sqlite3 storage/app.sqlite < backup.sql` or `mysql dbname < backup.sql`.
- The updater always creates a pre-update snapshot.

## Per-customer deployment

1. Copy the folder (or deploy from your Git repository).
2. Point the web root at it; start once to create the database.
3. Change the admin password and delete demo users (Admin → Users).
4. Set branding, timezone, active term and payment instructions.
5. Add the customer's own free Groq API key if they want AI features.
6. Set the GitHub `owner/repo` on **Database & Updates** to enable one-click updates for that instance.
7. Serve over HTTPS, disable `display_errors` in production, and back up regularly; SQLite needs only `storage/app.sqlite`.

## Developer notes

- Schema migrations are automatic. When adding tables/columns, increment `SCHEMA_VERSION` in `db/schema.php` so existing instances upgrade on the next request.
- Keep all SQL ANSI-compatible and dates as `YYYY-MM-DD` / `YYYY-MM-DD HH:MM:SS`.
- AI prompts and validation live in `inc/ai.php`; never trust model output — it is normalised and previewed.
- The app has no runtime package manager. Keep it that way.
