# Zimamoto

AI-assisted university study and examination platform. Upload or paste lecture notes, generate study notes and practice examinations, review and publish them, then sit timed examinations that are graded on the server and analysed on your dashboard.

- **Frontend:** React 18 + TypeScript + Vite + React Router, custom CSS design system (light/dark), `lucide-react` icons. No UI framework.
- **Backend:** plain PHP 8 + SQLite or MySQL/MariaDB (PDO), REST API under `/api`, no framework or Composer dependencies.
- **AI:** Google Gemini, called from the PHP server only. The API key never reaches the browser.

## Features

| Area | What it does |
| --- | --- |
| Accounts, profile, sessions | Sign-up, sign-in, profile edit, password change; bearer tokens hashed in the database |
| Subjects | Create, edit, archive, restore and delete subjects |
| Documents | Paste text or upload TXT/MD/CSV/JSON/HTML/DOCX/text PDF; extracted on the server, files stored outside the web root |
| Study notes | Gemini (`POST /api/ai/study-notes`) writes summaries, key terms, revision highlights and examples from your documents |
| Examinations | Gemini (`POST /api/ai/exams`) writes questions with strict server validation and one retry; an empty manual draft can also be created |
| Draft review | Edit, add, delete, regenerate one question, regenerate all, publish and unpublish |
| Timed exam workspace | Autosave, timer, flagging, refresh recovery, expiry auto-submit and duplicate-submit protection; server time is authoritative |
| Grading | Server-side: exact match for MCQ/true-false; keyword rules for short answers, with optional Gemini-assisted marking for AI-generated short answers. If AI marking fails, it falls back to rules and says so in the result |
| Results and dashboard | Per-question review, scores and analytics calculated from stored attempts on the server |

All user data is stored in the database on the server (SQLite by default, or MySQL/MariaDB), scoped to the signed-in account. There is no offline mode.

## Project structure

```
.
├── index.html, vite.config.ts, tsconfig.json, package.json
├── .env.example              # copy to server/.env
├── docs/screenshots/         # screenshots from the running app
├── src/                      # React frontend
│   ├── pages/                # Login, Register, Dashboard, Subjects, SubjectDetail, UploadNotes, Notes,
│   │                         # GenerateExam, Exams, ExamDraft, TakeExam, Results, Profile, NotFound
│   ├── components/           # UI primitives, layout, status badges, route guard
│   ├── contexts/             # Auth, theme, toasts
│   ├── lib/                  # httpApi (API client), format, errors, useAsync
│   ├── types/                # shared API types
│   └── index.css             # design system
├── server/
│   ├── public/               # front controller (index.php) and .htaccess
│   ├── src/                  # Http, Controllers, Services, repositories, schema.sql, schema.mysql.sql, routes.php
│   ├── tests/                # run.php integration suite + mock_gemini.php
│   ├── config.php, README.md
│   └── data/                 # runtime SQLite DB, uploads, logs (gitignored)
└── tools/php/php             # static PHP 8.5 binary for the cloud workspace only (gitignored, not in downloads)
```

## Requirements

- Node.js 18+ and npm
- PHP 8.1+ with `curl`, `mbstring`, `fileinfo`, `zip` (for `.docx`), `openssl`, and `pdo_sqlite` (default database) or `pdo_mysql` (MySQL/MariaDB)
- Write access to `server/data/` (created automatically)

On Debian/Ubuntu: `sudo apt install php-cli php-sqlite3 php-curl php-mbstring php-xml php-zip`.
On Windows: install PHP 8.1+ (from php.net or XAMPP), enable `pdo_sqlite` (or `pdo_mysql` for MySQL), `curl`, `mbstring`, `fileinfo`, `zip` and `openssl` in `php.ini`, and add the PHP folder to PATH so `php` works in the terminal. XAMPP's PHP already includes `pdo_mysql`.
The cloud workspace has a static Linux x86-64 PHP 8.5 binary at `tools/php/php`; use it in place of `php` there. It is not part of the download package.

## Setup and run

```bash
npm install
cp .env.example server/.env      # Windows PowerShell: Copy-Item .env.example server\.env
# then edit server/.env (at minimum GEMINI_API_KEY for real AI)
```

### Use MySQL/MariaDB (optional, for example XAMPP)

SQLite is the default and needs no setup. To use MySQL/MariaDB instead:

1. Start MySQL in the XAMPP Control Panel (or start your own MySQL server).
2. In `server/.env`, set the database lines:

   ```ini
   DB_DRIVER=mysql
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_NAME=zimamoto
   DB_USER=root
   DB_PASSWORD=
   ```

   The default XAMPP MySQL user is `root` with an empty password. Set `DB_PASSWORD` if your MySQL user has a password.
3. Check that PHP can use MySQL: `php -m` must list `pdo_mysql`. XAMPP's PHP has it. For other PHP builds, enable `extension=pdo_mysql` in `php.ini` (remove the `;` at the start of that line) and restart the API.
4. Start the API (below). On the first request the server creates the database `zimamoto` if it does not exist, creates its tables, and then works as usual. Refresh phpMyAdmin to see the new database and tables.
5. Register your account again. The MySQL database starts empty; it does not contain the SQLite sample data.

The MySQL database stores the same data as the SQLite file. Uploaded files stay in `server/data/uploads` (`STORAGE_PATH`).

Terminal 1 — API (port 8000):

```bash
php -S 127.0.0.1:8000 -t server/public server/public/index.php
# or: tools/php/php -S 127.0.0.1:8000 -t server/public server/public/index.php
# or: npm run server
```

Terminal 2 — frontend dev server (port 3000, proxies `/api` to `http://127.0.0.1:8000`):

```bash
npm run dev
```

Open `http://localhost:3000`. The database and schema are created on the first API request.
The download package includes the sample database (see [Sample data](#sample-data)). Delete `server/data/zimamoto.sqlite` before the first start if you want an empty database.

### Production build

```bash
npm run build          # typecheck + build to dist/
npm run preview        # serve dist/ on port 3000
```

Serve `dist/` with any static host and rewrite unknown paths to `index.html` (SPA routing), with `/api` proxied to the PHP API. On Apache/XAMPP, point a virtual host document root at `server/public`; the included `.htaccess` sends all requests to `index.php`. Set `VITE_API_PROXY_TARGET` if the API runs on another host/port during `npm run dev`.

## Environment variables (`server/.env`)

Real environment variables override values in `server/.env`.

| Variable | Default | Meaning |
| --- | --- | --- |
| `DB_DRIVER` | `sqlite` | Database type: `sqlite` (one file) or `mysql` (MySQL/MariaDB) |
| `DB_PATH` | `server/data/zimamoto.sqlite` | SQLite database file (used when `DB_DRIVER=sqlite`) |
| `DB_HOST` | `127.0.0.1` | MySQL server host |
| `DB_PORT` | `3306` | MySQL server port |
| `DB_NAME` | `zimamoto` | MySQL database name (created on first start if missing) |
| `DB_USER` | `root` | MySQL user name |
| `DB_PASSWORD` | empty | MySQL user password (empty for the default XAMPP user) |
| `STORAGE_PATH` | `server/data/uploads` | Uploaded files (outside the web root) |
| `GEMINI_API_KEY` | empty | Google Gemini key. Empty = AI endpoints return `503 GEMINI_NOT_CONFIGURED`; the UI explains how to enable it, and manual drafting still works |
| `GEMINI_MODEL` | `gemini-3.5-flash-lite` | Gemini model name. Older models such as `gemini-2.5-flash` are no longer open to new API keys |
| `GEMINI_BASE_URL` | Google endpoint | Override for a compatible mock/proxy (used by the test suite) |
| `ALLOWED_ORIGINS` | `*` | Comma-separated allowed browser origins for CORS |
| `TOKEN_TTL_DAYS` | `30` | Sign-in token lifetime |
| `RATE_LIMIT_LOGIN` | `10` | Failed or successful logins allowed per IP per 15 minutes |
| `RATE_LIMIT_REGISTER` | `5` | Registrations allowed per IP per hour |
| `RATE_LIMIT_AI` | `20` | AI generation calls allowed per signed-in user per hour |

### Get and connect a Gemini API key

1. Open <https://aistudio.google.com/apikey> and sign in with a Google account.
2. Accept the terms if asked. A new account gets a default Google Cloud project and a key. To make another key, click **Create API key** and choose a project.
3. Copy the key and keep it private. Do not put it in chat, code, screenshots or Git.
4. On your computer, copy `.env.example` to `server/.env` and set `GEMINI_API_KEY=your_key_here`.
5. Restart the API server. Sign in and open **Generate exam**. If the key works, the page shows `Gemini (gemini-3.5-flash-lite)` and no warning banner.

Common errors: `503 GEMINI_NOT_CONFIGURED` means the key is empty or the API was not restarted. `502 GEMINI_MODEL_NOT_FOUND` means your key cannot use the model in `GEMINI_MODEL`; set it to `gemini-3.5-flash-lite` in `server/.env` and restart the API. `502 GEMINI_REQUEST_REJECTED` means Google rejected the key. If you already have an old `server/.env` with `GEMINI_MODEL=gemini-2.5-flash`, change that line too.

In the cloud workspace, you can instead save `GEMINI_API_KEY` in Freebuff project secrets (Settings → Project settings → Secrets), then restart the API process. The key is read on the server only. Never use a `VITE_*` variable for it, and never commit `server/.env`.

## Sample data

The database in this workspace (`server/data/zimamoto.sqlite`, ignored by Git) has one sample student account, used for the screenshots below:

| Field | Value |
| --- | --- |
| Email | `amina.juma@udsm.ac.tz` |
| Password | `Zimamoto2026!` |

The account has one subject (Human Physiology, HPL 101), one set of pasted notes, one published manual examination (5 questions, 7 marks, 30 minutes) and two submitted attempts (57.1% and 71.4%). The results screenshot shows the 71.4% attempt. The download package includes this database.

If your copy has no database, the API creates an empty one on the first request. Register a new account to start.

## Move the database to another computer

All app data (accounts, subjects, documents, examinations, attempts) is in one SQLite file. Uploaded original files are in a separate folder; their paths are stored relative to that folder.

1. Stop the API server (Ctrl+C in its terminal). This makes sure the database file is complete.
2. Copy the whole `server/data` folder to the new computer, or copy `server/data/zimamoto.sqlite` and `server/data/uploads/`. If `zimamoto.sqlite-wal` or `zimamoto.sqlite-shm` files exist next to the database, copy them too.
3. Put the copied files in the new computer's `server/data` folder.
4. Start the API server. The existing accounts and data work immediately.

- Do not copy the database while the API is running and writing, or the copy can be incomplete.
- Note text and text extracted from uploaded files are stored inside the database. The `uploads` folder keeps the original files; copy it to keep the full set.
- To use another location, set `DB_PATH` (database file) and `STORAGE_PATH` (uploads folder) in `server/.env`. Absolute paths work on Linux, macOS and Windows (`C:/zimamoto/data/...`).
- To make a backup, stop the API and copy the same files.
- If you use MySQL (`DB_DRIVER=mysql`), move or back up the `zimamoto` database with phpMyAdmin (Export / Import) or `mysqldump` instead of copying the SQLite file. The `server/data/uploads` folder still holds uploaded files.

## Testing

```bash
npm run typecheck      # TypeScript, no emit
npm test               # Vitest: HTTP client error mapping and formatting
php server/tests/run.php   # backend integration suite (starts API + mock Gemini on temporary ports/DB)
# same suite against MySQL/MariaDB:
TEST_DB_DRIVER=mysql TEST_DB_HOST=127.0.0.1 TEST_DB_USER=root TEST_DB_PASSWORD= php server/tests/run.php
```

- Backend suite: 24 tests (run on SQLite, and on MySQL/MariaDB when `TEST_DB_DRIVER=mysql` is set) covering auth, profile, subjects, uploads (TXT, text PDF, scanned PDF marked unreadable, invalid files), cross-user isolation, AI exam/notes generation, AI error surfacing (quota, invalid JSON), rate limiting (429 with `Retry-After` on registration, login and AI endpoints), draft edit/regenerate/publish lock, attempt start/resume/autosave/submit, answer-key generation after submit (and retry when it fails), grading including AI-marking fallback, expiry auto-submit, dashboard, deletion protections, CORS and error hygiene.
- Frontend suite: 11 tests covering the HTTP client (envelope unwrapping, query strings, field errors, AI error codes, network failures, multipart uploads) and formatting helpers.
- Both suites use mocks for Gemini. **The real Gemini API was not called during verification** (no key was available). The sample examination in the workspace database was created manually, so the screenshots do not depend on Gemini.

## How AI generation and grading work

1. The server selects text from the chosen readable documents owned by the signed-in user.
2. `GeminiService` calls `generateContent` with a strict JSON response schema and a 90-second timeout.
3. `StudyNoteGenerator` / `ExaminationGenerator` validate the JSON (types, counts, options, marks ranges). One retry is attempted; if validation still fails the API returns `502 GEMINI_INVALID_JSON` and nothing is saved. Quota/rate errors return `429 GEMINI_RATE_LIMITED`.
4. Generated examinations are saved as **drafts**. `ExaminationGenerator` writes only questions, options, marks and source. It does **not** write correct answers, model answers, marking guides or explanations. The API never sends answers to the client before submit. Publishing requires at least one question with valid options.
5. **After the student submits**, `AnswerKeyService` asks Gemini for the official answer key (correct answer, model answer and explanation for every question) from the study material. The key is validated, used to mark the attempt, and stored with the attempt so the result page can show corrections. If the key cannot be generated, submit returns `502 GEMINI_ANSWER_KEY_FAILED` (or the Gemini error code) and the attempt stays open so the student can retry; no marks are written until the key exists.
6. Marking happens only on the server. MCQ and true/false are exact-match against the generated key. Short answers use AI marking with the generated model answer and marking guide; if that call fails, rule-based keyword marking against the generated model answer is used and `gradingNote` states it.
7. Official results, once stored, do not change. Submitting again returns the stored result.

## Security and data protection notes

- Passwords are stored with `password_hash` (bcrypt); bearer tokens are random 32-byte values stored only as SHA-256 hashes with an expiry.
- Every query scopes rows by `user_id`; other users' resources return 404.
- Uploads are allow-listed by extension, size-limited to 10 MB, stored outside `server/public` with random names and never served as static files.
- CORS uses `ALLOWED_ORIGINS`; errors return JSON without stack traces; logs go to `server/data/logs/app.log`.
- Fixed-window rate limits are stored in the database (`rate_limits` table): login and registration per IP address, AI generation per signed-in user. Exceeding a limit returns `429 RATE_LIMITED` with a `Retry-After` header.
- Published examinations lock their questions; deletion is blocked when results exist (subjects) or attempts exist (exams, unless explicitly forced from the API).
- The Gemini key is read only from server environment configuration.

## Known limitations

- **No real Gemini call was tested here** (only the local mock). Generation quality and latency with a real key are unverified.
- PDF extraction reads text-based PDFs only; scanned/image PDFs need OCR, which is not supported — they are saved as `failed` with a clear message. `.doc` (legacy Word) is not supported; use `.docx` or paste text.
- No email verification, password reset by email, or CAPTCHA. Basic fixed-window limits cover login, registration and AI generation; add a reverse proxy or CAPTCHA before exposing the API to hostile traffic.
- SQLite is suitable for a small single-server deployment; set `DB_DRIVER=mysql` to use MySQL/MariaDB instead. There is no background job queue, so AI requests run inside the HTTP request (up to ~90 s per call).
- Regenerating with a real key creates a fresh set of questions; there is no question bank or export (PDF/print) feature.
- Retaking a published examination creates a new attempt; each attempt keeps its own result. There is no separate "reset all progress" control.

## Screenshots

Taken from the running app with the plain PHP API and the sample account above:

![Dashboard after registering](docs/screenshots/dashboard-empty.png)
![Results page after submitting an examination](docs/screenshots/results.png)

## More documentation

- Backend details, API endpoint table and grading rules: [`server/README.md`](server/README.md)
