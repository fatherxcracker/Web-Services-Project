# CineCritique

## 1. Project Title & Description

**CineCritique** is a movie and series review platform inspired by services such as IMDb. It is a REST API (PHP 8, Slim 4, MariaDB) with two web clients. Visitors can browse, filter and sort movies and series and read reviews. Registered users can log in, write one rated review per title (1 to 10), edit or delete their own reviews, and keep a personal watchlist (planned, watching, watched).

Users have a level from 1 to 3. Level 3 users are **curators**, who can add and edit movies. **Admins** can also delete movies and any review. Levels and the admin role are set in the database. Movie pages add live data from [TMDB](https://www.themoviedb.org/) (poster, cast, rating), and still work when TMDB is down. The API answers in JSON, XML or YAML.

## 2. Team Members

| Team Member | Role & Responsibilities |
|---|---|
| James Luciano | Backend Developer — Develops the PHP API, implements business logic, and handles server-side functionality. |
| Deven Shah-Phan | Database & Frontend Developer — Designs and manages the MariaDB database, develops the user interface, and integrates the frontend with the API. |

## 3. Tech Stack

- **PHP** — Backend programming language
- **MariaDB** — Relational database management system
- **REST API** — Communication between clients and the web service
- **JSON, XML, YAML** — Response formats (chosen with the `Accept` header); request bodies in JSON or XML
- **HTML5** — Web page structure
- **CSS3** — Styling and layout
- **JavaScript** — Client-side functionality and API integration
- **Slim 4 + Composer** — PHP micro-framework (routing, PSR-7) and dependency manager
- **Bootstrap 5** — Basic page styling (CDN)
- **PHP built-in server / Apache (WAMPoon)** — Web server
- **Git** — Version control
- **GitHub** — Source code hosting and collaboration
- **OpenAPI** — API specification and documentation
- **TMDB API** — External movie data (posters, cast, ratings)
- **Postman / Newman, Python (openapi-core, Playwright)** — API, contract and browser tests

## 4. API Documentation

The API is documented using the [OpenAPI Specification](https://swagger.io/specification/).

The complete API specification can be found here:

[OpenAPI Documentation](docs/openapi.yaml)

The OpenAPI file (version `1.3.0-build3`, 25 routes under `/v1`) describes the available endpoints, request parameters, request and response formats, and HTTP status codes. The other documents in `docs/` are listed under [Project Structure](#project-structure).

## Project Structure

```
.
├── bin/
│   ├── consumer.php         # PHP client that tests the API over HTTP
│   ├── db-reset.php         # rebuild the database: schema.sql + seed.sql (deletes data)
│   ├── tmdb-import.php      # import popular titles from TMDB
│   ├── tmdb-check.php       # look up one title on TMDB
│   ├── qa-run.php           # runs every automated QA suite and saves the evidence
│   ├── deploy-check.php     # production settings check and smoke tests
│   ├── sql.php              # read-only SQL (SELECT only) for showing rows in the demo
│   └── demo-env.sh          # short curl helpers for the demo
├── Database/
│   ├── config.example.php   # every private setting; copy to config.local.php (git-ignored)
│   ├── config.local.php     # your settings (you create it; never committed)
│   ├── db.php               # PDO connection (db_connect)
│   ├── schema.sql           # tables, keys, relationships
│   ├── seed.sql             # seed data (real movies, sample reviews)
│   ├── migrations/          # incremental SQL changes that keep your data (002 = Build 1 -> 2, 003 = Build 2 -> 3)
│   └── empty_fixture.sql    # empty test database for the empty-list check
├── docs/
│   ├── openapi.yaml         # API specification
│   ├── FORMATS.md           # JSON/XML/YAML content negotiation
│   ├── SECURITY_PLAN.md     # roles, ownership, public/private routes, login (Build 3)
│   ├── DEMO_SCRIPT.md       # the Build 3 demonstration, step by step
│   ├── DEPLOYMENT.md        # production checklist and Apache steps
│   ├── QA_PLAN.md           # Build 3 test plan
│   ├── TRANSACTIONS.md      # what runs in a transaction and what is safe to retry
│   ├── SECURITY_TESTS.md    # how to run the access-table security tests
│   ├── CONSUMER_WORKFLOWS.md # how the clients handle each status code
│   ├── PEER_TESTING.md      # guide for the peer QA testers
│   ├── qa/                  # manual test sheet; each QA run saves its evidence here
│   ├── CineCritique.postman_collection.json       # Postman/Newman tests
│   ├── CineCritique.demo.postman_collection.json  # the demo, request by request
│   ├── CineCritique.qa.postman_collection.json    # QA plan checks, labelled by test ID
│   ├── evidence/            # saved test results
│   ├── BUILD1_HANDOFF.md    # Build 1 checks
│   ├── BUILD2_HANDOFF.md    # Build 2 requirement -> evidence, what moves to Build 3
│   └── BUILD3_HANDOFF.md    # Build 3 release: requirement -> evidence, limitations, the build-3 tag
├── public/                  # web root
│   ├── index.php            # Slim entry point + routes
│   ├── .htaccess            # Apache routing to index.php
│   ├── movies.html          # movie list page
│   ├── movie.html           # single movie page
│   ├── login.html           # log in
│   ├── watchlist.html       # your watchlist
│   └── assets/              # app.js, app.css
├── src/
│   ├── Controllers/         # movies, movie details, reviews, watchlist, auth
│   ├── Auth/                # requireUser / requireCurator / requireOwner (401/403)
│   ├── Repositories/        # SQL for each table
│   ├── External/            # TMDB client and importer
│   ├── Middleware/          # request ID, logging, CORS, auth, content negotiation
│   ├── Errors/              # ApiException + global error handler
│   ├── Http/                # Accept parsing, XML/YAML encoders, XML decoder (input)
│   └── Logging/             # logs/app.log writer
├── client/                  # separate JS client (other origin, uses CORS)
│   ├── index.html           # dashboard: movies (James), reviews (Deven)
│   ├── js/api.js            # fetch wrapper, error display, request log
│   ├── js/movies.js         # movies list, form, delete
│   ├── js/reviews.js        # reviews list, form, delete
│   └── css/style.css
├── tests/
│   ├── contract_check.py    # checks real responses against docs/openapi.yaml
│   ├── format_matrix.py     # every route in JSON, XML and YAML, success and error, against openapi.yaml
│   ├── composite_check.php  # composite endpoint vs a fake TMDB: success, timeout, broken data, 429...
│   ├── log_check.php        # safe logging: no tokens, passwords or keys in logs/app.log
│   ├── concurrency_check.php # identical requests at the same moment: one 201, the rest 409, one row
│   ├── rollback_check.php   # forced failures (movie DELETE, TMDB importer): nothing half-changed, row counts before/after
│   ├── pages_workflow.py    # a browser (Playwright) drives the web pages and the dashboard: allowed and denied workflow
│   ├── requirements-browser.txt # Python packages for pages_workflow.py
│   ├── requirements.txt     # Python packages for the contract check and the format matrix
│   ├── qa_baseline.php, edge_checks.php, migration_check.php, sql_checks.php # single QA checks (see "QA run")
│   └── fake-tmdb/router.php # TEST DOUBLE: fake TMDB server with fixture data
├── logs/                    # app.log (created automatically, not committed)
├── .htaccess                # for hosts that cannot point the DocumentRoot at public/
├── composer.json            # dependencies + scripts: start, client, reset-db
├── composer.lock            # exact package versions
└── README.md
```

## Getting Started

### Prerequisites

| Tool | Needed for | Minimum | Tested with |
|---|---|---|---|
| PHP with `pdo_mysql` (and `curl`, `dom`) | the API | 8.1 | 8.3.6 |
| Composer | installing Slim | 2.x | 2.8.12 |
| MariaDB (WAMPoon includes it) | the database | 10.5 | 10.11.14 |
| Git | cloning | any | |
| Node.js + Newman (`npm install -g newman`) | the Postman tests | Node 18 | Node 22.23, Newman 6.2.3 |
| Python + `pip install -r tests/requirements.txt` | the contract check and the format matrix | 3.10 | 3.12, openapi-core 0.23.1 |

PHP dependencies are pinned in `composer.lock`, so `composer install` installs exactly the versions we used.

### Install from a fresh clone

These steps take an empty machine (with the tools above) to passing tests. Windows commands are shown;
on macOS/Linux use `cp` instead of `copy`.

1. **Clone the release.**
   ```bat
   git clone https://github.com/fatherxcracker/Web-Services-Project.git
   cd Web-Services-Project
   git checkout build-3
   ```
2. **Install the PHP packages.**
   ```bat
   composer install
   ```
3. **Create your private config.** Every setting is explained in the file. The defaults match WAMPoon
   (user `root`, no password). For the composite check, set `TMDB_API_KEY` to your key, or to any text.
   ```bat
   copy Database\config.example.php Database\config.local.php
   ```
4. **Create the database and load the demo data.** Start MariaDB in WAMPoon, then:
   ```bat
   php bin/db-reset.php
   ```
   Expected: `done: 11 titles, 4 users, 14 reviews, 4 watchlist items`. This runs `Database/schema.sql`
   and then `Database/seed.sql` (same as importing both in phpMyAdmin). It deletes any existing data.
5. **(Optional) Import real titles from TMDB** (needs a real `TMDB_API_KEY`):
   ```bat
   php bin/tmdb-import.php
   php bin/tmdb-import.php --refresh
   ```
6. **Run the API.** Keep this terminal open:
   ```bat
   composer start
   ```
   Open http://localhost:8080/movies.html. The demo accounts are listed under
   [Demo accounts](#demo-accounts-build-3).
7. **Run the tests** in a second terminal. Reset the data first, because the tests add and delete rows
   and the login rate limit remembers failed logins:
   ```bat
   php bin/db-reset.php
   php bin/consumer.php
   newman run docs/CineCritique.postman_collection.json
   python tests/contract_check.py
   python tests/format_matrix.py
   php tests/composite_check.php
   php tests/log_check.php
   ```
   Expected:

   | Command | Last line |
   |---|---|
   | `php bin/consumer.php` | `131 passed, 0 failed` |
   | `newman run ...` | 101 requests, 176 assertions, 0 failed |
   | `python tests/contract_check.py` | `50 responses match the contract, 0 do not` |
   | `python tests/format_matrix.py` | `85 of 85 checks pass, 0 do not` |
   | `php tests/composite_check.php` | `11 of 11 scenarios behaved as expected ...` |
   | `php tests/log_check.php` | `RESULT: clean, nothing sensitive found` |
   | `php tests/concurrency_check.php` | `61 passed, 0 failed` (needs the parallel server below) |
   | `php tests/rollback_check.php` | `42 passed, 0 failed` |
   | `python tests/pages_workflow.py` | `31 passed, 0 failed` (needs `composer client` running and a one-time browser setup, see the section below) |

   **Concurrency check.** `composer start` handles one request at a time, so two identical requests can never
   overlap. To test the real race (both pass the "already exists?" check and only the database's UNIQUE key
   stops the second one), start the API with parallel workers instead and run the check:
   ```
   PHP_CLI_SERVER_WORKERS=8 php -S localhost:8080 -t public      (macOS / Linux; on Windows use WAMPoon's Apache)
   php tests/concurrency_check.php
   ```
   It sends 20 identical requests at once, 10 rounds, to register, review and add-to-watchlist: exactly one 201,
   the rest 409, no 500, one row in the database.

   **Rollback check.** `php tests/rollback_check.php` (with `composer start` running) forces failures with temporary
   database triggers and proves that nothing is left half-changed: a movie DELETE that fails on its last step gives a
   500 and keeps the movie, its reviews and its watchlist entries; rejected writes change no row; the TMDB importer
   (against the fake TMDB) undoes a page that fails and can be run again safely. It adds and removes its own test rows and
   writes the row counts to `docs/evidence/rollback_check.md`. What is safe to retry: [docs/TRANSACTIONS.md](docs/TRANSACTIONS.md).

   Run `php bin/db-reset.php` again before running the suites a second time (the contract check registers
   `contract_user` and blocks `sam` for the rate-limit test). The format matrix writes its results to
   `docs/evidence/format_matrix.md` and `docs/evidence/format_matrix_responses.jsonl`; what it checks is in
   [docs/FORMATS.md](docs/FORMATS.md). Security tests: [docs/SECURITY_TESTS.md](docs/SECURITY_TESTS.md).

**If something goes wrong**

| Symptom | Fix |
|---|---|
| Every request returns 500, and the terminal says `config.local.php is missing` | step 3 |
| 500 and `logs/app.log` says `Connection refused` or `Unknown database` | start MariaDB, then step 4 |
| `db-reset.php`: `Access denied` | `DB_USER` / `DB_PASS` in `config.local.php` |
| `Class "Slim\Factory\AppFactory" not found` | step 2 |
| The contract check says `409` for register, or Postman gets `429` | `php bin/db-reset.php` |
| `composite_check.php` says `TMDB_API_KEY is not set` | put any text in `TMDB_API_KEY` |

### Endpoints

| Endpoint | Status |
|---|---|
| `GET /v1/movies`, `GET /v1/movies/{id}` | Build 1 |
| `GET /v1/movies/{id}/details` | Build 2: movie + latest reviews + live TMDB data |
| `POST`/`PUT`/`DELETE /v1/movies` | Build 2; Build 3: curators add and edit, admins delete |
| Reviews and watchlists (also `/v1/me/watchlist`) | Build 2; Build 3: owner checks |
| `POST /v1/auth/register`, `login`, `logout`, `GET /v1/auth/me` | Build 3 |
| JSON, XML and YAML responses; JSON and XML request bodies | Build 2 (JSON/XML), Build 3 (YAML out, XML in) |

The full list is in [docs/openapi.yaml](docs/openapi.yaml). Build 1 checks and the relational model are in [docs/BUILD1_HANDOFF.md](docs/BUILD1_HANDOFF.md), Build 2 in [docs/BUILD2_HANDOFF.md](docs/BUILD2_HANDOFF.md), and the Build 3 release in [docs/BUILD3_HANDOFF.md](docs/BUILD3_HANDOFF.md). Roles, ownership and the access table are in [docs/SECURITY_PLAN.md](docs/SECURITY_PLAN.md).

### Database: migration and reseed

Every build changed the database:

| Build | What changed | Migration |
|---|---|---|
| Build 2 | New column `watchlist_items.status` (`planned`, `watching` or `watched`; default `planned`); TMDB ids (`movies.tmdb_id`) for seed titles 1 to 11 | `002_build2.sql` |
| Build 3 | `users.role` (`user` or `admin`); unique `users.email` and `users.username`; one review per user per movie (`UNIQUE(user_id, movie_id)`); rating `CHECK` from 1 to 10; `reviews.created_at`; new tables `api_tokens` and `login_attempts`; real password hashes for the demo users and an `admin` account | `003_build3.sql` |

`Database/schema.sql` and `Database/seed.sql` always describe the newest version (Build 3).

**Option A: migrate and keep your data.** In phpMyAdmin, select the `cinecritique` database, click **Import** and choose the migration files, oldest first: only `003_build3.sql` if you have a Build 2 database, or `002_build2.sql` and then `003_build3.sql` if you still have a Build 1 database. Every step checks first and skips what already exists, so a migration is safe to run more than once. One thing to know: migration 003 keeps only the oldest review when a user wrote the same movie more than once, because the new `UNIQUE` key does not allow duplicates. Only the old `placeholder` passwords are replaced, so a password you changed is never overwritten.

**Option B: reseed from scratch** (this deletes all data): `php bin/db-reset.php` (or `composer reset-db`). Without the command line: in phpMyAdmin, **Import** `Database/schema.sql` and after it `Database/seed.sql`, in that order. Afterwards reload the real titles with `php bin/tmdb-import.php` and `php bin/tmdb-import.php --refresh`.

Check: `GET /v1/users/1/watchlist` returns items with a `status`, and `GET /v1/movies/1/details` shows TMDB data once a `TMDB_API_KEY` is set. For Build 3, `SELECT user_id, username, role FROM users;` shows the four accounts below, and inserting a second review for the same user and movie fails with a duplicate-key error.

#### Demo accounts (Build 3)

For local testing and the demo only. These are the passwords behind the hashes in `seed.sql` and migration 003; never use them anywhere real. Login is by **email** and password.

| Username | Email | Password | Role | Level |
|---|---|---|---|---|
| `reelrita` | `rita@example.com` | `rita-demo-2026` | user (curator, level 3) | 3 |
| `popcornpat` | `pat@example.com` | `pat-demo-2026` | user | 1 |
| `cinesam` | `sam@example.com` | `sam-demo-2026` | user | 2 |
| `admin` | `admin@example.com` | `admin-demo-2026` | admin | 3 |

**Logging in (Build 3).** Send the email and password, then use the token on later requests:

```bash
curl -X POST http://localhost:8080/v1/auth/login -H "Content-Type: application/json" \
     -d '{"email":"rita@example.com","password":"rita-demo-2026"}'
# -> {"token":"<64 hex characters>","tokenType":"Bearer","expiresAt":"...","user":{...}}

curl http://localhost:8080/v1/auth/me -H "Authorization: Bearer <token>"
curl -X POST http://localhost:8080/v1/auth/logout -H "Authorization: Bearer <token>"   # 204
```

| Endpoint | Success | Errors |
|---|---|---|
| `POST /v1/auth/register` `{"username","email","password"}` | 201, the new user (role `user`, level 1) | 422 invalid fields, 409 email or username taken |
| `POST /v1/auth/login` `{"email","password"}` | 200, a token valid for 24 hours (`TOKEN_LIFETIME_HOURS` in `config.local.php`) | 401 "Invalid email or password" (same message for both cases); 429 with `Retry-After` after 5 failures for one email (or 20 from one IP) within 15 minutes |
| `POST /v1/auth/logout` | 204, the token stops working | 401 missing, invalid or expired token |
| `GET /v1/auth/me` | 200, the logged-in user | 401 |

Only the SHA-256 hash of each token is stored (`api_tokens`), and passwords only as `password_hash()` values. In Postman, put the token under **Authorization → Bearer Token**.

**Who can do what.** Reading movies, details and reviews needs no login. Everything else does (full table in [docs/SECURITY_PLAN.md](docs/SECURITY_PLAN.md) section 3):

| Action | Allowed for | Otherwise |
|---|---|---|
| Add or edit a movie | curators (level 3, e.g. rita) and admins | 401 not logged in, 403 not allowed |
| Delete a movie | admins | 401 / 403 |
| Write a review | any logged-in user; the author is always the logged-in user (`userId` in the body is ignored) | 401 |
| Edit a review / delete a review | its author / its author or an admin | 401 / 403 |
| Use a watchlist | its owner (an admin may read any watchlist). `/v1/me/watchlist...` works like `/v1/users/{yourId}/watchlist...` | 401 / 403 |

The Postman collection logs in by itself (collection pre-request script), and `bin/consumer.php` logs in as rita and admin.

## Logs

Every request writes one line to `logs/app.log` (the folder is created automatically and is not committed):

```
2026-10-30T15:18:36-04:00 INFO [1417927473efa27a] GET /v1/movies/1 200 1.2ms
2026-10-30T15:18:36-04:00 WARNING [dcda4aa084cc63f9] GET /v1/movies/9999 404 1.2ms
```

Every response has an `X-Request-Id` header, and error bodies include the same `requestId`. Search the log for that ID to find the request and, for a 500, the full error and stack trace.

Logins and refused requests get their own `AUTH` line, with the user id only:

```
INFO    [e0401872d7fa3d42] AUTH login ok user=2
INFO    [54349c6e47ef3dcb] AUTH login failed user=3
WARNING [79de3a78cc3aa114] AUTH 403 user=2 POST /v1/movies
WARNING [b0c6a3b750582f5d] AUTH 401 (no token) POST /v1/movies
WARNING [3e6f803c78d3c3ad] AUTH 429 (no token) POST /v1/auth/login
```

**Never logged:** tokens, the `Authorization` header, passwords, emails of failed logins, the TMDB key. `src/Logging/Logger.php` also hides anything that looks like one (`[token hidden]`, `[secret hidden]`, `[key hidden]`) before writing, and stack traces never include function arguments.

### Safe-logging check

`tests/log_check.php` searches the log for `Bearer`, `password`, `api_key`, any 64-character token, the demo passwords and the real TMDB key, and checks that error responses never show PHP errors or stack traces. With `composer start` running:

```bat
php tests/log_check.php --clear
php bin/consumer.php
newman run docs/CineCritique.postman_collection.json
python tests/contract_check.py
php tests/log_check.php --save
```

It should end with `RESULT: clean, nothing sensitive found`. `--save` keeps the result in `docs/evidence/log_check.txt`.

## TMDB (external movie data)

`src/External/TmdbClient.php` fetches posters, cast and extra details from [TMDB](https://www.themoviedb.org/).

1. Get a free API key: sign up at themoviedb.org, then **Settings > API**.
2. Put it in `Database/config.local.php` (never committed):
   ```php
   define('TMDB_API_KEY', 'your-key-here');
   ```
3. Make sure the seed movies have their `tmdb_id`: run migration 002 or reseed (see [Database: migration and reseed](#database-migration-and-reseed)).
4. Check one title from the terminal:
   ```bat
   php bin/tmdb-check.php 11
   php bin/tmdb-check.php 1396 series
   ```

### Importing movies from TMDB

`bin/tmdb-import.php` copies popular titles from TMDB into the `movies` table, so the app has a few hundred real movies and series instead of 11:

```bat
php bin/tmdb-import.php                    :: 5 pages of popular movies + 5 of popular series (about 200 titles)
php bin/tmdb-import.php --pages=10         :: 10 pages of each (about 400); maximum 25
php bin/tmdb-import.php --type=movie       :: movies only (or --type=series)
php bin/tmdb-import.php --list=top_rated   :: top rated instead of popular
php bin/tmdb-import.php --refresh          :: fill in runtimes and posters for titles that already have a tmdb_id
```

- Safe to run again: titles are matched on `tmdb_id` **and** type (TMDB numbers movies and series separately), so nothing is duplicated.
- Titles you already have are never overwritten; only empty fields (poster, synopsis, genre, year, runtime) are filled in.
- TMDB's popular lists don't include runtimes, so run `--refresh` after an import: it fetches each title's details (one request per title, about a minute for 200 titles). Series get their typical episode length.
- Each page is saved in one transaction. If TMDB fails partway, the pages already saved are kept and the command says where it stopped.
- Re-importing `Database/seed.sql` deletes imported titles. Run the import again afterwards.

### Movie details (composite endpoint)

`GET /v1/movies/{id}/details` returns everything the movie page needs in one response:

```json
{
  "movie":   { "id": 1, "title": "Star Wars", "...": "same as GET /v1/movies/1" },
  "reviews": { "totalItems": 2, "latest": [ { "id": 2, "rating": 8, "body": "..." } ] },
  "tmdb":    { "status": "ok", "data": { "voteAverage": 8.2, "cast": [ ... ], "posterUrl": "...", "tmdbUrl": "..." } },
  "links":   { "self": "/v1/movies/1/details", "movie": "/v1/movies/1", "reviews": "/v1/movies/1/reviews" }
}
```

- Our own data always comes back. If TMDB can't be used, the response is still **200** and only the `tmdb` part changes, e.g. `{"status":"unavailable","reason":"timeout"}`.
- An unknown movie id is **404**, and TMDB is not called.
- `latest` holds the 3 newest reviews; the full list is paginated at `/v1/movies/{id}/reviews`.
- `movie.html` uses this endpoint, so it shows the poster, cast, TMDB rating and latest reviews.

**Failure policy.** The client never crashes a request. It waits at most 3 seconds, does not retry or follow redirects, ignores responses over 1 MB, only sends a validated numeric `tmdb_id`, and keeps only bounded, type-checked fields (at most 5 cast members, 10 genres, 1000-character overview). When TMDB can't be used it returns `{"status":"unavailable","reason":"..."}` with one of: `not_configured`, `no_tmdb_id`, `invalid_input`, `timeout`, `unreachable`, `unauthorized`, `not_found`, `rate_limited`, `upstream_error`, `bad_response`. Each call is logged with the request ID; the API key is never logged.

**HTTPS certificates.** The client uses the `composer/ca-bundle` package to find a certificate list, so TMDB works even when `php.ini` has a missing or wrong `curl.cainfo` (common on WAMPoon). Certificates are still checked. It is installed by `composer install`.

If `logs/app.log` still shows `unreachable` with `SSL certificate problem` or `error adding trust anchors`, run `composer install` and restart the terminal. As a last resort, set `curl.cainfo` and `openssl.cafile` in the `php.ini` that `php --ini` shows to the full path of a `cacert.pem` from https://curl.se/docs/caextract.html.

This product uses the TMDB API but is not endorsed or certified by TMDB.

## Client dashboard (`client/`) and CORS

`client/` is a separate HTML/JavaScript app that uses the API from **another origin**, like any outside website would. Because of that, the browser only lets it in because the API sends CORS headers (`src/Middleware/CorsMiddleware.php`).

Run the API and the client in two terminals:

```bat
composer start     :: API    -> http://localhost:8080
composer client    :: client -> http://localhost:5500
```

Then open http://localhost:5500.

| Part | Movies section (James) |
|---|---|
| (a) List | `GET /v1/movies` with title, type and genre filters, sort and order, 10 per page, and **Previous/Next** buttons that follow the API's `links` (so filters stay applied) |
| (b) Form | **Add** (`POST`) or **Edit** (`PUT`) a movie. The browser checks the same limits as the API first, and nothing is sent if a field is wrong. Tick **"Skip browser checks"** to send bad data anyway: the API's **422** `details` are then shown on each field and in a red box with the request ID. |
| (c) Delete | A **Delete** button on every row (click twice: Delete, then Confirm?) sends `DELETE /v1/movies/{id}` and shows the 204 |

| Part | Reviews section (Deven) |
|---|---|
| (a) List | Pick a movie, then `GET /v1/movies/{id}/reviews` with **min rating** and **user ID** filters, 5 per page, and **Previous/Next** buttons (this endpoint returns page numbers, not links) |
| (b) Form | **Add** (`POST /v1/movies/{id}/reviews`) or **Edit** (`PUT /v1/reviews/{id}`; the author can't be changed). The browser checks user, rating 1 to 10 and text first; **"Skip browser checks"** sends bad data so the API's **422** field errors appear |
| (c) Delete | A **Delete** button on every review (Delete, then Confirm?) sends `DELETE /v1/reviews/{id}` and shows the 204 |

The **Request log** at the bottom lists every call with its status and `X-Request-Id`.

**CORS rules** (only for `/v1/...`):
- Allowed origins: `http://localhost:5500` and `http://127.0.0.1:5500`. To change them, add `define('CORS_ALLOWED_ORIGINS', 'http://localhost:5500,http://my-site.test');` to `Database/config.local.php`. Other origins are never allowed, and `*` is not used.
- **Preflight** (`OPTIONS` with `Origin` and `Access-Control-Request-Method`) is answered with **204** and `Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS`, `Access-Control-Allow-Headers: Accept, Content-Type, X-Request-Id, Authorization` and `Access-Control-Max-Age: 600`. A preflight from another origin gets **403**.
- Every answer to an allowed origin, including errors, has `Access-Control-Allow-Origin: <that origin>`, `Access-Control-Expose-Headers: Location, X-Request-Id` (so the client can read them) and `Vary: Origin`.
- Requests without an `Origin` header (the pages in `public/`, curl, `bin/consumer.php`) are unchanged.

**Check that CORS blocks other origins:** run `php -S localhost:5501 -t client` and open http://localhost:5501. The list shows *"Could not reach the API… is this page's origin allowed by CORS?"*, and the browser console (F12) shows the CORS error.

## PHP consumer

`bin/consumer.php` is a separate PHP program that uses the API over HTTP, the same way any outside client would. It doesn't touch the database or our classes. It runs through the main features and checks every answer:

1. **List:** sorted by rating, 3 per page, follows `links.next`, filter `type=series`
2. **Details:** the composite endpoint, with our data, reviews and TMDB (or the reason TMDB was unavailable)
3. **CRUD:** creates a test movie, reads it, updates it, deletes it and checks it's gone, so nothing is left behind
4. **Errors:** 404, 422 with field details, 400 for broken JSON, 406, and the `requestId` matching `X-Request-Id`
5. **XML and YAML:** the same movie in XML and in YAML has the same data as in JSON, and errors come back in YAML too
6. **XML input:** creates a movie with an XML body and checks it was saved exactly like JSON (title `1984` stays text); broken XML and XXE give 400, a YAML body gives 415
7. **Security:** guest, bad token, wrong role, other people's reviews and watchlists, admin, duplicate register (409), the login limit (429) and a token after logout
8. **Workflow:** pat logs in, reviews, adds to the watchlist, reads the composite and logs out; then sam tries pat's review and gets 403. The run ends by checking that it met and handled 401, 403, 409, 429 and a TMDB answer (ok or unavailable)

With `composer start` running, open a second terminal in the project folder:

```bat
php bin/consumer.php
php bin/consumer.php --base=http://localhost:8081   :: another server, e.g. the empty test database
```

It prints `[PASS]` or `[FAIL]` for each check and ends with `131 passed, 0 failed`. Exit code 0 means everything passed, 1 means a check failed, and 2 means the API isn't running or can't reach MariaDB (it then stops straight away and names the request ID to look up in `logs/app.log`).

### Web pages and dashboard workflow (browser)

`tests/pages_workflow.py` does the same allowed-then-denied story in a real browser (Chromium, driven by Playwright): the web pages on port 8080 (log in, review, watchlist, 409, a dead token, 429, TMDB unavailable) and the dashboard on port 5500 (401 as a guest, 403 on another user's review, 409). One-time setup inside the `.venv`:

```
pip install -r tests/requirements-browser.txt
playwright install chromium
```

Then, with `composer start` and `composer client` running and fresh data (`php bin/db-reset.php`): `python tests/pages_workflow.py` ends with `31 passed, 0 failed`. Add `--headed` to watch it, or `--screenshots docs/evidence/pages_workflow` to save a PNG per step. How each status is handled and a 5-minute hands-on version: [docs/CONSUMER_WORKFLOWS.md](docs/CONSUMER_WORKFLOWS.md).

## Contract check (OpenAPI)

`tests/contract_check.py` sends about 50 real requests (successes and every kind of error: 400, 401, 403, 404, 409, 415, 422, 429) and checks each response's status code, headers and body against `docs/openapi.yaml`. Reseed first, then with `composer start` running:

```bat
pip install -r tests/requirements.txt
python tests/contract_check.py
```

It ends with `50 responses match the contract, 0 do not` (exit code 0). It leaves `sam@example.com` blocked for 15 minutes because it tests the login rate limit; run `DELETE FROM login_attempts;` to unblock him.

## Composite check (fake TMDB)

`tests/composite_check.php` shows how `GET /v1/movies/{id}/details` handles TMDB succeeding, being slow, sending broken data or refusing. It runs the API against **`tests/fake-tmdb/router.php`, a test double**: a small fake TMDB server with fixture data (nothing comes from the real TMDB), whose behaviour is picked by the URL (`ok`, `slow`, `malformed`, `wrongshape`, `oversized`, `quota`, `unauthorized`, `notfound`, `servererror`, `redirect`; `tests/rollback_check.php` also uses `import`, `importpage2fail` and `importbroken` for the importer's list pages).

With MariaDB running and the database seeded (it starts its own servers on ports 8765 and 8091, so `composer start` can stay running):

```bat
php tests/composite_check.php
```

| Scenario | The fake TMDB does | Expected `tmdb` in the response |
|---|---|---|
| ok | normal answer | `status: ok` with cast and rating |
| malformed / wrongshape / oversized | broken JSON / JSON with no title / 1.2 MB body | `unavailable`, `bad_response` |
| quota | 429 | `unavailable`, `rate_limited` |
| unauthorized / notfound | 401 / 404 | `unavailable`, `unauthorized` / `not_found` |
| servererror / redirect | 500 / 302 to another host (never followed) | `unavailable`, `upstream_error` |
| down | nothing listening | `unavailable`, `unreachable` |
| slow | waits 6 s | `unavailable`, `timeout` after about 3 s |

Every scenario must return **200 with our own movie and reviews**. Only the `tmdb` part changes, and no request waits longer than about 3 seconds. The script prints a table plus the matching `logs/app.log` line for each one, and ends with `11 of 11 scenarios behaved as expected` (exit code 0). It needs a `TMDB_API_KEY` in `config.local.php`; any value works, because the fake ignores it.

## Demo script (Build 3)

[docs/DEMO_SCRIPT.md](docs/DEMO_SCRIPT.md) is the 15-minute demonstration, step by step, with the commands to type, the real answers to expect and a fallback for each part. It starts from a fresh clone of the `build-3` tag. Helpers: `source bin/demo-env.sh` (short `tok`, `pp`, `rid` commands for curl) and `php bin/sql.php "SELECT ..."` (read-only SQL, for showing database rows on any machine).

To do the demo in Postman instead of curl, import `docs/CineCritique.demo.postman_collection.json` (the requests in demo order). `docs/CineCritique.qa.postman_collection.json` has the Postman checks of `docs/QA_PLAN.md`, named by test ID.

## Deployment readiness

The API is not published on a public host for Build 3; what makes a deployment safe is written and checked instead: [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md) has the production checklist (`display_errors`, CORS origins, HTTPS, database password, token expiry, Apache routing) and the step-by-step. `public/.htaccess` routes Apache to `public/index.php` and passes the `Authorization` header on; `.htaccess` in the project root is for hosts that cannot change the DocumentRoot.

```bat
php bin/deploy-check.php --local                          :: your settings (drop --local to see what a real site needs)
php bin/deploy-check.php --url=https://HOST --login=EMAIL:PASSWORD    :: smoke tests against a running site
```

Every line is PASS, WARN or FAIL; exit code 1 if anything failed.

## QA run (evidence for the QA report)

One command runs every automated test of `docs/QA_PLAN.md` on a fresh seed and saves the evidence for the exact commit you are on. Stop `composer start` and `composer client` first: the script starts its own servers (ports 8080 and 5500).

```bat
git status                  :: must be clean: evidence belongs to a commit
php bin/qa-run.php
php bin/qa-run.php --only consumer,newman   :: just some suites
```

It resets the database before each suite and writes `docs/qa/<date>_<commit>/`: every suite's output, the Newman reports, SQL row checks, browser screenshots, `results.md` (every test ID: pass / fail / not run) and `bugs.md` (an issue draft for each failure). Exit code 0 = no suite failed, 1 = a failure, 2 = it could not start. A suite whose tool is missing (Newman, Playwright, git history for the migration check) is listed as NOT RUN with the reason, never as passed. The four manual tests are in [docs/qa/MANUAL_TESTS.md](docs/qa/MANUAL_TESTS.md).

Single checks you can also run alone: `php tests/qa_baseline.php`, `php tests/edge_checks.php`, `php tests/migration_check.php`, `php tests/sql_checks.php --snapshot FILE` / `--compare FILE` / `--credentials`.

## Testing

With `composer start` running, open each URL. To see the status code, press **F12**, open the **Network** tab and refresh.

| Check | URL | Expected | Status |
|---|---|---|---|
| Existing movie | http://localhost:8080/v1/movies/1 | Star Wars | 200 |
| Missing movie | http://localhost:8080/v1/movies/9999 | `"Movie with id 9999 not found"` | 404 |
| Movie list | http://localhost:8080/v1/movies | first 5 movies, `"totalItems":11`, `"totalPages":3` | 200 |
| Filtered page | http://localhost:8080/v1/movies?genre=Crime&limit=2&page=2 | 2 crime titles, `links` keep `genre=Crime` | 200 |
| Past the last page | http://localhost:8080/v1/movies?page=99 | empty `data`, `"totalItems":11` | 200 |
| Invalid filter | http://localhost:8080/v1/movies?type=cartoon | `VALIDATION_FAILED` with field details | 422 |
| Sorted | http://localhost:8080/v1/movies?sort=rating&order=desc | Breaking Bad (10) first, unrated titles last | 200 |
| Invalid sort | http://localhost:8080/v1/movies?sort=director | `sort must be one of: id, title, year, rating` | 422 |
| Movie details | http://localhost:8080/v1/movies/1/details | `movie`, 2 `latest` reviews, `"tmdb":{"status":"ok",...}` with cast | 200 |
| Details, no TMDB key | same URL with `TMDB_API_KEY` removed | same movie and reviews, `"tmdb":{"status":"unavailable","reason":"not_configured"}` | 200 |
| Details, missing movie | http://localhost:8080/v1/movies/9999/details | `"Movie with id 9999 not found"` | 404 |

Create, update and delete need Postman (Body: raw, JSON) and a login: first `POST /v1/auth/login` as rita
(`{"email":"rita@example.com","password":"rita-demo-2026"}`), then put the token under **Authorization → Bearer Token**.
Deleting needs the admin account (`admin@example.com` / `admin-demo-2026`). Without a token you get **401**, with pat's **403**.

| Check | Request | Body | Expected |
|---|---|---|---|
| Create movie | `POST /v1/movies` | `{"title":"Heat","type":"movie","releaseYear":1995}` | **201**, `Location: /v1/movies/12` |
| Invalid movie | `POST /v1/movies` | `{"title":"","type":"film"}` | **422**, both fields listed |
| Update movie | `PUT /v1/movies/12` | `{"title":"Heat","type":"movie","releaseYear":1995,"runtimeMinutes":170}` | **200**, updated movie |
| Update unknown | `PUT /v1/movies/9999` | `{"title":"X","type":"movie"}` | **404** |
| Delete movie (admin) | `DELETE /v1/movies/1` | none | **204**, its reviews and watchlist entries are gone too |
| Delete unknown | `DELETE /v1/movies/9999` | none | **404** |

Run `php bin/db-reset.php` afterwards to reset the data.

### Empty list

This checks that the list returns **200** with an empty list (not a 404) when there are no movies. It uses a separate, empty database, so the real movies are not touched.

1. **Create the empty database.** In phpMyAdmin, stay on the server home page (no database selected), click **Import**, choose `Database/empty_fixture.sql` and click **Import**. A database called `cinecritique_test` appears.
2. **Start a second server that uses it.** Keep `composer start` running and open a second terminal in the project folder:

   PowerShell:
   ```powershell
   $env:DB_NAME="cinecritique_test"; php -S localhost:8081 -t public
   ```

   Command Prompt:
   ```bat
   set DB_NAME=cinecritique_test
   php -S localhost:8081 -t public
   ```

3. **Check it.** Open http://localhost:8081/v1/movies. Expected: status **200** with `"data":[]` and `"totalItems":0` in `metadata`.
4. **Clean up.**
   - Press **Ctrl+C** in the second terminal.
   - In phpMyAdmin, click `cinecritique_test`, go to **Operations** and click **Drop the database**.
   - Open http://localhost:8080/v1/movies. It should still show `"totalItems":11`, which shows the real database was not changed.

## License

This project was created for educational purposes (course 420-511-VA, Web Services).

Third-party packages installed by Composer keep their own licences: Slim, slim/psr7, composer/ca-bundle and the PSR packages are MIT; nikic/fast-route is BSD-3-Clause (see `composer.lock`). Bootstrap 5 (CDN) is MIT.

This product uses the TMDB API but is not endorsed or certified by TMDB. Movie data and images from TMDB belong to their owners.
