# Zimamoto backend (plain PHP 8 + SQLite or MySQL)

No framework. A small REST API under `server/src`, with a single front controller at
`server/public/index.php`.

## Requirements

- PHP 8.1+ with `curl`, `mbstring`, `fileinfo`, `zip`, `openssl`, and `pdo_sqlite` (default) or `pdo_mysql` (MySQL/MariaDB)
- Write access to `server/data/` (created automatically)

## Start the API

```bash
cp .env.example server/.env      # then edit values
php -S 127.0.0.1:8000 -t server/public server/public/index.php
```

The SQLite database (`server/data/zimamoto.sqlite`) and schema are created on the first request. With `DB_DRIVER=mysql`, the MySQL database (default name `zimamoto`) and its tables are also created on the first request; the MySQL schema is in `src/schema.mysql.sql`.

On Apache/XAMPP, point a virtual host document root to `server/public`. The included
`.htaccess` sends all requests to `index.php`.

## Configuration (`server/.env`)

| Variable | Meaning |
| --- | --- |
| `DB_DRIVER` | `sqlite` (default) or `mysql` |
| `DB_PATH` | SQLite file path (when `DB_DRIVER=sqlite`) |
| `DB_HOST` | MySQL host (default `127.0.0.1`) |
| `DB_PORT` | MySQL port (default `3306`) |
| `DB_NAME` | MySQL database name (default `zimamoto`, created if missing) |
| `DB_USER` | MySQL user (default `root`) |
| `DB_PASSWORD` | MySQL password (default empty, as in XAMPP) |
| `STORAGE_PATH` | Folder for uploaded documents (outside the public web root) |
| `GEMINI_API_KEY` | Google Gemini API key. Server-side only. Empty = AI endpoints return 503 `GEMINI_NOT_CONFIGURED` |
| `GEMINI_MODEL` | Gemini model name, default `gemini-3.5-flash-lite` |
| `GEMINI_BASE_URL` | Gemini API base URL (can point to a compatible mock for testing) |
| `ALLOWED_ORIGINS` | Comma-separated browser origins, or `*` for local development |
| `TOKEN_TTL_DAYS` | Sign-in token lifetime in days |
| `RATE_LIMIT_LOGIN` | Login attempts per IP per 15 minutes (default `10`) |
| `RATE_LIMIT_REGISTER` | Registrations per IP per hour (default `5`) |
| `RATE_LIMIT_AI` | AI generation calls per user per hour (default `20`) |

## API overview

All success responses use `{ "data": ... }` (lists add `meta`). Errors use
`{ "message": "...", "errors": { field: [..] }?, "code": "..."? }` with proper HTTP status codes.
Authentication uses `Authorization: Bearer <token>` (opaque random token, stored hashed).

| Area | Endpoints |
| --- | --- |
| Auth | `POST /api/auth/register`, `POST /api/auth/login`, `POST /api/auth/logout`, `GET /api/auth/me` |
| Profile | `PUT /api/profile`, `POST /api/profile/password` |
| Subjects | `GET/POST /api/subjects`, `GET/PUT/DELETE /api/subjects/{id}`, `POST /api/subjects/{id}/archive`, `POST /api/subjects/{id}/restore` |
| Documents | `GET/POST /api/documents` (multipart `file` or JSON `title` + `content`), `GET/DELETE /api/documents/{id}` |
| AI | `GET /api/ai/status`, `POST /api/ai/exams`, `POST /api/ai/study-notes`, `GET /api/study-notes`, `DELETE /api/study-notes/{id}` |
| Exams | `GET/POST /api/exams`, `GET/PUT/DELETE /api/exams/{id}`, `DELETE /api/exams/{id}/force`, `POST /api/exams/{id}/publish`, `POST /api/exams/{id}/unpublish`, `POST /api/exams/{id}/questions`, `PUT/DELETE /api/exams/{id}/questions/{qid}`, `POST /api/exams/{id}/questions/{qid}/regenerate`, `POST /api/exams/{id}/regenerate`, `GET /api/exams/{id}/attempts` |
| Attempts | `POST /api/exams/{id}/attempts`, `GET /api/attempts/{id}`, `PUT /api/attempts/{id}/answers/{qid}`, `POST /api/attempts/{id}/submit`, `GET /api/attempts/{id}/result` |
| Dashboard | `GET /api/dashboard` |

## Answer key and grading

- Questions are stored without answers. Correct answers, model answers, marking guides and
  explanations are written by `AnswerKeyService` (Gemini, from the study material) **after the
  student submits**, then stored with the attempt.
- If the answer key cannot be generated, submit fails with `GEMINI_ANSWER_KEY_FAILED` (or the
  Gemini error code) and the attempt stays in progress so the student can retry.
- Multiple choice and true/false: deterministic comparison with the generated correct answer.
- Short answer: AI marking with the generated model answer and marking guide when
  `grading_mode = ai`. If AI marking fails, the server falls back to rule-based keyword marking
  against the generated model answer and records that in `gradingNote`. The frontend never
  computes official results.

## Rate limiting

Fixed-window counters are kept in the `rate_limits` table of the active database (no extra service needed).
When a limit is exceeded the API returns `429` with code `RATE_LIMITED`, a clear message and a
`Retry-After` header in seconds.

| Bucket | Key | Default limit | Applies to |
| --- | --- | --- | --- |
| `login` | client IP | 10 per 15 min | `POST /api/auth/login` |
| `register` | client IP | 5 per hour | `POST /api/auth/register` |
| `ai` | signed-in user | 20 per hour | AI exam/notes generation and question/exam regeneration |

## Tests

```bash
php server/tests/run.php
# same suite against MySQL/MariaDB:
TEST_DB_DRIVER=mysql TEST_DB_HOST=127.0.0.1 TEST_DB_PORT=3306 TEST_DB_USER=root TEST_DB_PASSWORD= php server/tests/run.php
```

The test script uses a temporary SQLite database (or a temporary MySQL database when
`TEST_DB_DRIVER=mysql`) and a local mock Gemini server, so it does not need real credentials or
network access. It runs 24 tests, including rate-limit checks against a second API instance with
low limits (`RATE_LIMIT_*`).
