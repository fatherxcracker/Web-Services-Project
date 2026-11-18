# CineCritique QA Plan (Build 3)

**Course:** 420-511-VA Web Services · **Team:** James Luciano, Deven · **Date:** November 12, 2026
**Build under test:** Build 3 release candidate, tagged `build-3` (QA session November 19, QA report November 27)

## 1. Purpose and scope

This plan describes how we test the CineCritique API before the Build 3 QA session. It covers:

- **Regression:** everything that worked in Builds 1 and 2 must still work
- **Security:** login, tokens, roles and ownership (401, 403, 429)
- **Data exchange:** JSON, XML and YAML, content negotiation, structured errors
- **Integrity:** duplicates, transactions and rollback, checked in the database as well as in the HTTP response
- **Composition:** the `/v1/movies/{id}/details` endpoint with TMDB working and failing
- **Pages and consumers:** the `public/` pages, the `client/` dashboard and `bin/consumer.php`

Out of scope: load and performance testing, browser compatibility beyond current Chrome and Firefox.

## 2. Test environment

| Item | Value |
|---|---|
| Server | WAMPoon on Windows: PHP 8.x, MariaDB |
| API | `composer start` → http://localhost:8080 |
| Client dashboard | `composer client` → http://localhost:5500 |
| Database | `cinecritique`, rebuilt before every full run (below) |
| TMDB | real API with our key; a fake TMDB server for failure tests (labelled as a test double) |
| Tools | Postman + Newman, `bin/consumer.php`, phpMyAdmin, browser DevTools |

**Reset before every full run:** in phpMyAdmin import `Database/schema.sql`, then `Database/seed.sql`.

**Test accounts** (synthetic data only, passwords in the README):

| Account | Role | Used to test |
|---|---|---|
| `rita@example.com` | user, level 3 (curator) | movie create/edit, owner actions |
| `pat@example.com` | user, level 1 | a normal user, cross-user denial |
| `sam@example.com` | user, level 2 | a second normal user |
| `admin@example.com` | admin | admin-only actions (delete movie, delete any review) |

## 3. Approach

| Type | How | Who |
|---|---|---|
| Automated API tests | Postman collection `docs/CineCritique.postman_collection.json`, run with `newman run` | Deven |
| Automated consumer test | `php bin/consumer.php` (exit code 0 = pass) | James |
| Manual API tests | Postman, one request at a time, for cases that need setup (TMDB down, database stopped) | both |
| Database checks | phpMyAdmin queries before and after a write, to prove what changed and what did not | Deven |
| Log checks | search `logs/app.log` by request ID; search for secrets that must never appear | James |
| UI checks | the main workflows in the browser | Deven |

A test **passes** only when the status code, the response body **and** (for writes) the database rows all match the expected result.

## 4. Test cases

**Type:** A = automated (Newman or consumer), M = manual.

### 4.1 Regression (Builds 1 and 2)

| ID | Test | Expected | Type |
|---|---|---|---|
| REG-01 | `GET /v1/movies/1` | 200, Star Wars | A |
| REG-02 | `GET /v1/movies/9999` | 404, standard error shape | A |
| REG-03 | `GET /v1/movies` on seed data | 200, `totalItems` 11 | A |
| REG-04 | `GET /v1/movies` on an empty database (`empty_fixture.sql`) | 200, `data: []`, `totalItems` 0 | A |
| REG-05 | Filters, sort and pagination (`genre`, `type`, `q`, years, `sort`, `page`, `limit`) | correct rows, unique tie-breaker, links keep the query | A |
| REG-06 | Invalid list parameters (`type=cartoon`, `sort=director`, `yearFrom` after `yearTo`) | 422 listing every bad field | A |
| REG-07 | Huge page number (`page=1e30`) | 200 with an empty page, never 500 | A |
| REG-08 | Full Build 2 Postman collection | all assertions pass | A |

### 4.2 Authentication and authorization

| ID | Test | Expected | Type |
|---|---|---|---|
| SEC-01 | Register a new account | 201; password stored only as a bcrypt hash | A |
| SEC-02 | Register with an existing email or username | 409 | A |
| SEC-03 | Login with correct email and password | 200 with a token; only its SHA-256 hash in `api_tokens` | A |
| SEC-04 | Login with a wrong password, and with an unknown email | 401, same message for both | A |
| SEC-05 | 6 failed logins within 15 minutes | 429 with `Retry-After` | A |
| SEC-06 | `GET /v1/auth/me` with and without a token | 200 / 401 | A |
| SEC-07 | Protected route with no token, then with a fake or expired token | 401 with `WWW-Authenticate: Bearer` | A |
| SEC-08 | `POST /v1/movies` as a level-1 user | 403 | A |
| SEC-09 | `POST /v1/movies` as the curator | 201 | A |
| SEC-10 | `DELETE /v1/movies/{id}` as the curator, then as admin | 403 / 204 | A |
| SEC-11 | Edit or delete another user's review | 403; the review is unchanged in the database | A |
| SEC-12 | Admin deletes any review | 204 | A |
| SEC-13 | Read or change another user's watchlist | 403 | A |
| SEC-14 | `userId` sent in a review body | ignored; the owner is the logged-in user | A |
| SEC-15 | Logout, then reuse the same token | 204, then 401 | A |
| SEC-16 | Public GETs (movies, details, reviews) without a token | still 200 | A |

### 4.3 Data exchange (representations and errors)

| ID | Test | Expected | Type |
|---|---|---|---|
| REP-01 | `Accept: application/json`, `application/xml`, `application/yaml` on a movie and on the list | same data in all three formats, correct `Content-Type` | A |
| REP-02 | Errors (404, 422) in each format | standard error shape in that format | A |
| REP-03 | q-values (`application/json;q=0.5, application/xml`) | XML | A |
| REP-04 | Unsupported `Accept` (`text/csv`) | 406 | A |
| REP-05 | POST with an XML body; POST with an unsupported `Content-Type` | 201 for XML (if implemented) / 415 | A |
| REP-06 | Broken JSON or XML body | 400 | A |
| REP-07 | Every response checked against `docs/openapi.yaml` | status codes and schemas match; `FORMATS.md` lists only what works | A |
| REP-08 | Database stopped, then any request | 500 with no SQL, paths or stack trace in the body | A |

### 4.4 Integrity and recovery

| ID | Test | Expected | Type |
|---|---|---|---|
| INT-01 | Second review of the same movie by the same user | 409, one row in the database | A |
| INT-02 | Add a movie already on the watchlist | 409 | A |
| INT-03 | Two identical requests at the same moment (two terminals) | one 201, one 409, exactly one row | A |
| INT-04 | Delete a movie that has reviews and watchlist entries | 204; all three tables cleaned up; repeating the DELETE gives 404 | A (`php tests/rollback_check.php`) |
| INT-05 | Force a failure halfway through a movie delete (temporary database trigger) | 500 with no database text; reviews, watchlist rows and the movie still there; every table identical | A (`php tests/rollback_check.php`) |
| INT-06 | Rejected writes (400, 401, 403, 404, 409, 415, 422) | row counts and a fingerprint of every row identical before and after | A (`php tests/rollback_check.php`) |
| INT-07 | Migrations 002 and 003 run twice on an existing database | no errors, no data lost | A |
| INT-08 | TMDB importer: database failure in the middle of a page; TMDB failing on page 2; broken TMDB data; running it again | failed page leaves nothing (inserts and updates undone); earlier pages kept; no duplicates on retry | A (`php tests/rollback_check.php`, fake TMDB) |

### 4.5 Composition (TMDB)

| ID | Test | Expected | Type |
|---|---|---|---|
| COM-01 | `GET /v1/movies/1/details` with TMDB working | 200; `movie`, `reviews`, `tmdb.status: ok`, `links` | A |
| COM-02 | Unknown movie | 404, TMDB never called | A |
| COM-03 | TMDB slow (fake server, over 3 s) | 200 within about 3 s, `tmdb.reason: timeout` | A |
| COM-04 | TMDB returns malformed JSON (fake server) | 200, `tmdb.reason: bad_response` | A |
| COM-05 | TMDB returns 429 (fake server) | 200, `tmdb.reason: rate_limited` | A |
| COM-06 | No API key / wrong key | 200, `not_configured` / `unauthorized` | A |

### 4.6 Logging

| ID | Test | Expected | Type |
|---|---|---|---|
| LOG-01 | Any request | one log line with the request ID; same ID in the `X-Request-Id` header | A |
| LOG-02 | After a full test run, `php tests/log_check.php`: searches `logs/app.log` for `Bearer`, `password`, `api_key`, tokens, demo passwords and the TMDB key | `RESULT: clean`; saved in `docs/evidence/log_check.txt` | A |
| LOG-03 | Log in, log in with a wrong password, get a 401, a 403 and a 429 | one `AUTH ...` line each, with the user id only | A |
| LOG-04 | Broken JSON, an unknown route, a bad sort | standard error body; no stack trace, file name or PHP warning | A |

### 4.7 Pages and consumers

| ID | Test | Expected | Type |
|---|---|---|---|
| UI-01 | Guest browses movies and opens a movie page | works; review form and "Add to watchlist" hidden | M |
| UI-02 | Log in, write a review, add to watchlist, change status, log out | works end to end | M |
| UI-03 | Logged in as Sam in the `client/` dashboard, press Edit and Delete on Pat's review | clear `403 FORBIDDEN` message; the review is unchanged (the web pages hide those buttons) | M |
| UI-04 | Curator adds and edits a movie in the `client/` dashboard (port 5500) | works; CORS preflight 204 in DevTools | M |
| UI-05 | `php bin/consumer.php` (section 8: log in, review, watchlist, composite, log out, then sam tries pat's review) | all checks pass, exit code 0; 401, 403, 409, 429 and a TMDB answer all met and handled | A |
| UI-06 | `python tests/pages_workflow.py`: web pages and dashboard in a browser | allowed workflow works; 401, 403, 409, 429 and "TMDB details unavailable" shown as designed; no JavaScript errors | A |

## 5. Entry and exit criteria

**Start testing when:** the feature's GitHub issue is closed, the code is merged into `main`, and the database has been reseeded.

**Build 3 is ready when:**
- every automated test passes on a fresh seed at the `build-3` commit
- every manual test has been run and its result recorded
- no open defect of severity High
- any test not run, or any requirement not met, is listed honestly in the Build 3 handoff

## 6. Defects

- Each failed test becomes a GitHub issue with the `bug` label.
- The title starts with the test ID, e.g. `SEC-11: deleting another user's review returns 204`.
- The body has: steps, expected result, actual result, request ID, and the commit tested.
- Severity: **High** (security hole, data loss, 500), **Medium** (wrong status or data), **Low** (message or UI).
- Fixed defects are retested and the result goes in the November 27 QA report.

## 7. Evidence

One command, `php bin/qa-run.php`, runs every automated test on a fresh seed and saves the evidence in `docs/qa/<date>_<commit>/` for the exact commit tested:
- the Newman reports (Build 1 GETs alone, then the whole collection) and the `consumer.php` output
- the contract, format matrix, composite, rollback, concurrency, edge, migration and browser outputs, with browser screenshots
- SQL row checks (`sql_row_checks.txt`) and the log search results (`log_check.txt`, LOG-02)
- `results.md`: every test ID with pass / fail / not run, date, tester, defect link; `bugs.md`: an issue draft for each failure
- screenshots of the four manual tests (UI-01 to UI-04), described in [qa/MANUAL_TESTS.md](qa/MANUAL_TESTS.md)

## 8. Peer testing (November 19)

Peers get a one-page guide with setup steps, the demo accounts and what to try. They report findings as GitHub issues (same format as section 6) against the submitted `build-3` snapshot. We triage them after the session and include them in the QA report.

## 9. Schedule

| Date | Activity |
|---|---|
| Nov 12 | QA plan submitted |
| Nov 12–18 | Features finished; tests written alongside each issue |
| Nov 18 | Full run on a fresh seed; evidence saved; `build-3` tagged |
| Nov 19 | QA session and peer testing |
| Nov 20–26 | Fixes and retests |
| Nov 27 | QA report submitted |
