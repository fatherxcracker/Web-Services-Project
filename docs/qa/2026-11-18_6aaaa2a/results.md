# QA results

| | |
|---|---|
| **Commit tested** | `6aaaa2ad71662b6450c0053146a3103e07f16944` (Merge pull request #107 from fatherxcracker/qa-evidence) on branch `qa-run-evidence` |
| **Date** | 2026-11-18 |
| **Tester** | Deven Shah-Phan |
| **Data** | fresh seed before every suite (`php bin/db-reset.php`) |
| **Environment** | see [environment.txt](environment.txt) |
| **Tree** | clean |

**56 passed, 0 failed, 0 not run** (of 56 test IDs in docs/QA_PLAN.md)

## Suites

| Suite | Result | Time | Last line of its output | Evidence |
|---|---|---|---|---|
| Baseline: seed data, Build 1 GETs | **PASS** | 0.5 s | 10 passed, 0 failed | [qa_baseline.txt](qa_baseline.txt) |
| PHP consumer (sections 1-8) | **PASS** | 2.5 s | 131 passed, 0 failed | [consumer.txt](consumer.txt) |
| SQL row checks (after consumer, after contract) | **PASS** | 0.1 s | 14 passed, 0 failed | [sql_row_checks.txt](sql_row_checks.txt) |
| Newman: Build 1 GETs only | **PASS** | 0.3 s | 3 requests, 7 assertions, 0 failed | [newman_build1.txt](newman_build1.txt), [newman_build1_report.json](newman_build1_report.json) |
| Newman: whole collection | **PASS** | 3.3 s | 101 requests, 176 assertions, 0 failed | [newman.txt](newman.txt), [newman_report.json](newman_report.json) |
| Contract check (OpenAPI) | **PASS** | 2.1 s | 50 responses match the contract, 0 do not | [contract_check.txt](contract_check.txt) |
| Format matrix (JSON / XML / YAML) | **PASS** | 5.3 s | Wrote /Users/devenshah-phan/Web-Service-Proj/Web-Services-Project/docs/qa/2026-11-18_6aaaa2a/format_matrix/for | [format_matrix.txt](format_matrix.txt), [format_matrix/format_matrix.md](format_matrix/format_matrix.md) |
| Composite check (fake TMDB) | **PASS** | 4.7 s | always returned, TMDB problems reported in tmdb.reason, never longer than about 3 seconds. | [composite_check.txt](composite_check.txt) |
| Rollback check (forced failures) | **PASS** | 1.8 s | 42 passed, 0 failed | [rollback_check.txt](rollback_check.txt), [rollback_check.md](rollback_check.md) |
| Concurrency check (parallel requests) | **PASS** | 4.6 s | 61 passed, 0 failed | [concurrency_check.txt](concurrency_check.txt) |
| Edge checks (empty database, database down) | **PASS** | 0.4 s | 12 passed, 0 failed | [edge_checks.txt](edge_checks.txt) |
| Migration check (002 and 003 twice) | **PASS** | 0.2 s | 21 passed, 0 failed | [migration_check.txt](migration_check.txt) |
| Browser workflow (pages + dashboard) | **PASS** | 5.8 s | 31 passed, 0 failed | [pages_workflow.txt](pages_workflow.txt), [screenshots/](screenshots/) |
| Safe-logging check (logs/app.log) | **PASS** | 0.1 s | RESULT: clean, nothing sensitive found | [log_check.txt](log_check.txt) |

## Every test of the QA plan

| ID | Test | Verified by | Result | Date | Tester | Defect | Note |
|---|---|---|---|---|---|---|---|
| REG-01 | `GET /v1/movies/1` | baseline, newman_b1 | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| REG-02 | `GET /v1/movies/9999` | baseline, newman_b1 | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| REG-03 | `GET /v1/movies` on seed data | baseline, newman_b1 | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| REG-04 | `GET /v1/movies` on an empty database (`empty_fixture.sql`) | edge | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| REG-05 | Filters, sort and pagination (`genre`, `type`, `q`, years, `sort`, `page`, `limit`) | newman, consumer | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| REG-06 | Invalid list parameters (`type=cartoon`, `sort=director`, `yearFrom` after `yearTo`) | consumer, newman | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| REG-07 | Huge page number (`page=1e30`) | consumer | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| REG-08 | Full Build 2 Postman collection | newman | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| SEC-01 | Register a new account | contract, sql | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| SEC-02 | Register with an existing email or username | consumer, newman | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| SEC-03 | Login with correct email and password | consumer, sql | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| SEC-04 | Login with a wrong password, and with an unknown email | baseline, contract | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| SEC-05 | 6 failed logins within 15 minutes | consumer, newman | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| SEC-06 | `GET /v1/auth/me` with and without a token | consumer, newman | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| SEC-07 | Protected route with no token, then with a fake or expired token | consumer, newman | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| SEC-08 | `POST /v1/movies` as a level-1 user | consumer, newman | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| SEC-09 | `POST /v1/movies` as the curator | consumer | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| SEC-10 | `DELETE /v1/movies/{id}` as the curator, then as admin | consumer | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| SEC-11 | Edit or delete another user's review | consumer, newman | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| SEC-12 | Admin deletes any review | consumer, newman | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| SEC-13 | Read or change another user's watchlist | consumer, newman | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| SEC-14 | `userId` sent in a review body | consumer, newman | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| SEC-15 | Logout, then reuse the same token | consumer, newman | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| SEC-16 | Public GETs (movies, details, reviews) without a token | consumer, newman | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| REP-01 | `Accept: application/json`, `application/xml`, `application/yaml` on a movie and on the... | matrix, consumer | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| REP-02 | Errors (404, 422) in each format | matrix | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| REP-03 | q-values (`application/json;q=0.5, application/xml`) | matrix | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| REP-04 | Unsupported `Accept` (`text/csv`) | matrix, consumer | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| REP-05 | POST with an XML body; POST with an unsupported `Content-Type` | matrix, consumer | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| REP-06 | Broken JSON or XML body | matrix, consumer | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| REP-07 | Every response checked against `docs/openapi.yaml` | contract, matrix | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| REP-08 | Database stopped, then any request | edge | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| INT-01 | Second review of the same movie by the same user | consumer, concurrency | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| INT-02 | Add a movie already on the watchlist | consumer, concurrency | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| INT-03 | Two identical requests at the same moment (two terminals) | concurrency | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| INT-04 | Delete a movie that has reviews and watchlist entries | rollback | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| INT-05 | Force a failure halfway through a movie delete (temporary database trigger) | rollback | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| INT-06 | Rejected writes (400, 401, 403, 404, 409, 415, 422) | rollback | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| INT-07 | Migrations 002 and 003 run twice on an existing database | migration | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| INT-08 | TMDB importer: database failure in the middle of a page; TMDB failing on page 2; broken... | rollback | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| COM-01 | `GET /v1/movies/1/details` with TMDB working | consumer, newman, composite | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| COM-02 | Unknown movie | newman | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| COM-03 | TMDB slow (fake server, over 3 s) | composite | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| COM-04 | TMDB returns malformed JSON (fake server) | composite | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| COM-05 | TMDB returns 429 (fake server) | composite | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| COM-06 | No API key / wrong key | composite | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| LOG-01 | Any request | consumer, logcheck | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| LOG-02 | After a full test run, `php tests/log_check.php`: searches `logs/app.log` for `Bearer`,... | logcheck | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| LOG-03 | Log in, log in with a wrong password, get a 401, a 403 and a 429 | logcheck | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| LOG-04 | Broken JSON, an unknown route, a bad sort | logcheck | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| UI-01 | Guest browses movies and opens a movie page | manual (+ pages) | **PASS** | 2026-11-17 | Deven |  | guest sees list and movie page; no review form |
| UI-02 | Log in, write a review, add to watchlist, change status, log out | manual (+ pages) | **PASS** | 2026-11-17 | Deven |  | review saved; watchlist and status changed; logged out (UI-02.png / 02.2 / 02.3) |
| UI-03 | Logged in as Sam in the `client/` dashboard, press Edit and Delete on Pat's review | manual (+ pages) | **PASS** | 2026-11-17 | Deven |  | Sam got 403 FORBIDDEN on Pat's review; review unchanged (UI-03.png / 03.1) |
| UI-04 | Curator adds and edits a movie in the `client/` dashboard (port 5500) | manual (+ newman) | **PASS** | 2026-11-17 | Deven |  | add and edit worked; OPTIONS preflight returned 204 (UI-04.png) |
| UI-05 | `php bin/consumer.php` (section 8: log in, review, watchlist, composite, log out, then ... | consumer | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
| UI-06 | `python tests/pages_workflow.py`: web pages and dashboard in a browser | pages | **PASS** | 2026-11-18 | Deven Shah-Phan |  |  |
