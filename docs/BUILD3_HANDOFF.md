# CineCritique: Build 3 handoff

| | |
|---|---|
| **Release** | the commit tagged **`build-3`**: `git checkout build-3`, and `git rev-parse build-3` prints its SHA (also given in the LEA submission and the GitHub release) |
| **Repository** | https://github.com/fatherxcracker/Web-Services-Project |
| **Stack** | PHP 8.1+ (tested on 8.3), Slim 4, MariaDB 10.5+ / MySQL 8 (InnoDB), Bootstrap 5 (CDN), plain JavaScript, TMDB API |
| **Owners** | James Luciano (`fatherxcracker`) · Deven Shah-Phan (`Superdev514`) |
| **OpenAPI** | [openapi.yaml](openapi.yaml), version `1.3.0-build3` |

Build 3 turns the Build 2 service into a secured release candidate: accounts and bearer-token login, an access
rule on every route, JSON/XML/YAML responses with JSON and XML request bodies checked against OpenAPI,
409 instead of 500 for duplicates, proven rollback, a composite tested against a labelled fake TMDB, safe logs,
and a release anyone can rebuild from a fresh clone with every test passing.

---

## 1. Reproduce the release

The full steps, with the expected result of each, are in the README,
[Install from a fresh clone](../README.md#install-from-a-fresh-clone). In short:

```bat
git clone https://github.com/fatherxcracker/Web-Services-Project.git
cd Web-Services-Project
git checkout build-3
composer install
copy Database\config.example.php Database\config.local.php
php bin/db-reset.php
composer start
```

`php bin/db-reset.php` builds the database from `Database/schema.sql` and `Database/seed.sql` (synthetic data only:
11 titles, 4 demo accounts, 14 reviews). A Build 2 database can be upgraded without losing data with
`Database/migrations/003_build3.sql` instead (README, "Database: migration and reseed").

Every automated test, on a fresh seed, with its evidence saved:

```bat
php bin/qa-run.php
```

Demo accounts (synthetic, never for a real site):

| Email | Password | Role |
|---|---|---|
| `rita@example.com` | `rita-demo-2026` | curator (level 3): adds and edits movies |
| `pat@example.com` | `pat-demo-2026` | user |
| `sam@example.com` | `sam-demo-2026` | user |
| `admin@example.com` | `admin-demo-2026` | admin: deletes movies and any review |

## 2. Requirement → what we built → how to check it

| Requirement | What we built | How to check |
|---|---|---|
| **Keep earlier flows working** | Build 1 item and list GETs, Build 2 writes, list controls, composite and pages unchanged for guests | QA `REG-01`–`REG-08`; `newman run` (Build 1 folder); `tests/qa_baseline.php` |
| **Authentication** | `POST /v1/auth/register`, `login`, `logout`, `GET /v1/auth/me`. Bcrypt passwords; random 64-hex bearer tokens stored only as SHA-256, 24 h expiry (`TOKEN_LIFETIME_HOURS`), revoked on logout | QA `SEC-01`–`SEC-06`, `SEC-15`; consumer sections 3 and 7 |
| **Authorization on every route** | `AuthMiddleware` + `src/Auth/Auth.php` (`requireUser`, `requireCurator`, `requireAdmin`, `requireOwner`). Owner always comes from the token (`userId` in a body is ignored); `/v1/me/watchlist`. Access table in [SECURITY_PLAN.md](SECURITY_PLAN.md) §3, commented on each route in `public/index.php` | [SECURITY_TESTS.md](SECURITY_TESTS.md): every protected route as guest (401), bad token (401), wrong role or other user (403), owner/admin (2xx), and rows unchanged after each denial |
| **Abuse limits** | 5 failed logins per email or 20 per IP in 15 min → 429 + `Retry-After`; same timing for unknown and known emails | QA `SEC-05`; consumer; Postman Security folder |
| **Representations verified against OpenAPI** | JSON, XML and YAML output for every route and every error (`Accept` with q-values, 406, `Vary: Accept`); JSON and XML request bodies (safe parser: no DOCTYPE/entities, 64 KB cap); YAML input refused with 415 | [FORMATS.md](FORMATS.md); `tests/format_matrix.py` → [evidence/format_matrix.md](evidence/format_matrix.md) (every route × format × success/error, schema-checked); `tests/contract_check.py` (50/50) |
| **Integrity: duplicates and concurrency** | Unique keys from migration 003; duplicate key → 409 in register, reviews and watchlist (and a safety net in `ErrorHandler`), never 500 | `tests/concurrency_check.php`: 20 identical requests at once, 10 rounds → one 201, the rest 409, one row (61/61) |
| **Transactions, rollback, retries** | Movie DELETE and each TMDB import page run in one transaction | [TRANSACTIONS.md](TRANSACTIONS.md); `tests/rollback_check.php` forces failures mid-transaction and compares row counts (42/42) → [evidence/rollback_check.md](evidence/rollback_check.md); which calls are safe to retry |
| **Composite with failure handling and test doubles** | `GET /v1/movies/{id}/details`: our movie + reviews + live TMDB. 3 s timeout, no redirects, 1 MB cap, shape check; failures reported as `tmdb.status/reason` with 200 | `tests/composite_check.php` against **`tests/fake-tmdb/router.php` (labelled TEST DOUBLE, header `X-Test-Double: fake-tmdb`)**: success, timeout, malformed, wrong shape, oversized, 429 quota, 401, 404, 500, redirect, down (11/11) |
| **Consumers: allowed and denied workflow** | PHP consumer (`bin/consumer.php`, 131 checks); web pages with login (`login.html`, token in `sessionStorage`, "Acting as" removed); `client/` dashboard with login | [CONSUMER_WORKFLOWS.md](CONSUMER_WORKFLOWS.md); `tests/pages_workflow.py` drives a real browser (31/31) with screenshots |
| **Safe logging** | `AUTH` lines with user ids only; `Logger` hides tokens, passwords and keys; no function arguments in stack traces; `display_errors` off | `tests/log_check.php` → [evidence/log_check.txt](evidence/log_check.txt) |
| **QA plan and executed evidence** | [QA_PLAN.md](QA_PLAN.md) (56 test IDs); `bin/qa-run.php` runs every suite on a fresh seed and writes the results | [qa/2026-11-18_6aaaa2a/results.md](qa/2026-11-18_6aaaa2a/results.md): **56 of 56 pass**, manual UI tests with screenshots |
| **Reproducible release** | README install from a fresh clone, `bin/db-reset.php`, every private setting in `config.example.php`, pinned `composer.lock` and `tests/requirements.txt` | [evidence/fresh_install.txt](evidence/fresh_install.txt) |
| **Deployment readiness** | Apache routing (`public/.htaccess`, root `.htaccess`), production checklist, `bin/deploy-check.php` (settings + smoke tests) | [DEPLOYMENT.md](DEPLOYMENT.md) §6: tested on Apache 2.4 |
| **Peer testing and demonstration** | One-page tester guide, GitHub issue template for findings, timed demo script | [PEER_TESTING.md](PEER_TESTING.md), `.github/ISSUE_TEMPLATE/peer-finding.md`, [DEMO_SCRIPT.md](DEMO_SCRIPT.md) |

## 3. Test results at this release

| Suite | Command | Result |
|---|---|---|
| Baseline (seed, Build 1 GETs) | `php tests/qa_baseline.php` | 10 passed |
| PHP consumer | `php bin/consumer.php` | 131 passed |
| SQL row checks (database rows before and after) | run by `php bin/qa-run.php` around the consumer and the contract check | 14 passed |
| Postman / Newman | `newman run docs/CineCritique.postman_collection.json` | 101 requests, 176 assertions, 0 failed |
| Contract (OpenAPI) | `python tests/contract_check.py` | 50 of 50 match |
| Format matrix | `python tests/format_matrix.py` | 85 of 85 checks pass |
| Composite (fake TMDB) | `php tests/composite_check.php` | 11 of 11 scenarios |
| Rollback | `php tests/rollback_check.php` | 42 passed |
| Concurrency | `php tests/concurrency_check.php` | 61 passed |
| Edge (empty DB, DB down) | `php tests/edge_checks.php` | 12 passed |
| Migrations 002 + 003, twice | `php tests/migration_check.php` | 21 passed |
| Browser workflow | `python tests/pages_workflow.py` | 31 passed |
| Safe logging | `php tests/log_check.php` | clean |

**Two independent runs:**

- **Deven, Nov 18, commit `6aaaa2a`** (macOS, PHP 8.3, MySQL 8): every suite plus the manual UI tests, 56 of 56 test IDs pass: [qa/2026-11-18_6aaaa2a/](qa/2026-11-18_6aaaa2a/).
- **James, Nov 18, after the last feature merge**: a fresh copy with a new `vendor/`, a new config and an empty database (Linux, PHP 8.3, MariaDB 10.11), `php bin/qa-run.php`. All 51 automated test IDs pass. The migration check was skipped there, because that copy had no git history.

The commits after `6aaaa2a` add only docs, helper scripts (`deploy-check.php`, `sql.php`, `demo-env.sh`) and
Apache `.htaccess` files; no code under `src/` or `public/index.php` changed.

## 4. Endpoint status

| Method | Route | Status | Access |
|---|---|---|---|
| GET | `/v1/movies`, `/v1/movies/{id}`, `/v1/movies/{id}/details` | Done | public |
| POST / PUT | `/v1/movies`, `/v1/movies/{id}` | Done | curator or admin |
| DELETE | `/v1/movies/{id}` | Done (transaction) | admin |
| GET | `/v1/movies/{id}/reviews`, `/v1/reviews/{id}` | Done | public |
| POST | `/v1/movies/{id}/reviews` | Done (one review per user and movie: 409) | user (author from the token) |
| PUT / DELETE | `/v1/reviews/{id}` | Done | owner / owner or admin |
| GET / POST / PUT / DELETE | `/v1/users/{userId}/watchlist[/{movieId}]` | Done | owner (admin may read) |
| GET / POST / PUT / DELETE | `/v1/me/watchlist[/{movieId}]` | Done | logged in |
| POST | `/v1/auth/register`, `/v1/auth/login` | Done | public (login rate-limited) |
| POST / GET | `/v1/auth/logout`, `/v1/auth/me` | Done | logged in |

## 5. Completed, partial and deferred

**Completed in Build 3** (each merged through its own pull request): migration 003 · auth endpoints · AuthMiddleware and the access
table on every route · login rate limit · pages login · OpenAPI security and 401/403/409/429 · security tests ·
YAML output · XML request bodies · representation matrix · duplicates → 409 · transactions and rollback ·
safe logging · composite with a test double · consumers · QA plan and executed evidence · peer testing setup ·
reproducible release · deployment readiness · demo script · this handoff.

Also closed from the Build 2 "not finished" list: authentication and authorization, XML input and YAML output,
the review rating `CHECK`, `UNIQUE(user_id, movie_id)` with 409, and `created_at`.

**Partial or deferred**

| Item | State | Why / next step |
|---|---|---|
| Public deployment | **Deferred** | Not published on a public host; demonstrated and tested locally, plus production-like checks on Apache ([DEPLOYMENT.md](DEPLOYMENT.md) §1). On a laptop setup `deploy-check.php` reports NOT READY because of the root DB user with no password and the published demo accounts, which is expected for a class setup |
| Unit tests (PHPUnit) | **Deferred** | Everything is tested from outside over HTTP (consumer, Newman, contract, matrix, rollback, concurrency...); no unit-level suite |
| YAML request bodies | **Not supported, by design** | Documented in FORMATS.md; answered with 415 |
| `Idempotency-Key` for `POST /v1/movies` | **Deferred** | Two identical posts create two movies (titles are not unique); see [TRANSACTIONS.md](TRANSACTIONS.md) |
| Watchlist and composite in the `client/` dashboard | **Partial** | They're on the web pages and in the PHP consumer ([CONSUMER_WORKFLOWS.md](CONSUMER_WORKFLOWS.md), Limits) |

## 6. Changes since Build 2

- **Database:** migration 003, which adds roles and levels, the unique keys, the rating `CHECK`, `reviews.created_at`, `api_tokens`, `login_attempts`, bcrypt demo passwords and an admin. Also `bin/db-reset.php`.
- **Security:** auth routes, `AuthMiddleware`, `Auth` helpers, `/v1/me/watchlist`, owner from the token, the rate limit and `WWW-Authenticate: Bearer`.
- **Representations:** `YamlEncoder`, `XmlDecoder`, and a Content-Type check that only runs when there is a body.
- **Integrity:** `isDuplicateKey` for 409, transactions proven by forced failures.
- **Errors and logs:**
  - 401, 403, 409 and 429 now have their own error codes.
  - `AUTH` log lines carry user ids only, and the logger hides secrets.
  - `zend.exception_ignore_args` keeps function arguments out of stack traces.
  - A missing config now gives a clear error.
- **Clients:**
  - Web pages: `login.html` and `watchlist.html`, plus login and logout on every page, and "Acting as" is gone.
  - Dashboard: login with `client/js/auth.js`.
  - The PHP consumer grew from 27 to 131 checks.
- **OpenAPI** `1.2.0-build2` → `1.3.0-build3`: `bearerAuth` on the protected operations, the auth paths, YAML and XML content, and the 401, 403, 409 and 429 responses.
- **Tests and tools:** `contract_check.py`, `format_matrix.py`, `composite_check.php` with the fake TMDB, `rollback_check.php`, `concurrency_check.php`, `edge_checks.php`, `migration_check.php`, `pages_workflow.py`, `log_check.php`, `qa-run.php`, `deploy-check.php`, the Postman Security folder, and `tests/requirements*.txt`.
- **Docs:** QA_PLAN, SECURITY_TESTS, TRANSACTIONS, CONSUMER_WORKFLOWS, DEPLOYMENT, PEER_TESTING, DEMO_SCRIPT, this handoff, and the README install steps.

## 7. Contributors and reviewers

| Area | Built by | Checked by |
|---|---|---|
| Auth endpoints, AuthMiddleware and the access table, login rate limit | James | Deven: Security tests (#75) and the QA run |
| OpenAPI security, contract check | James | Deven: representation matrix (#78) |
| YAML output, XML request bodies | James | Deven: representation matrix (#78) |
| Composite failure tests + fake TMDB, safe logging, reproducible release | James | Deven: QA run at `6aaaa2a` |
| Migration 003, pages login, duplicates → 409 | Deven | James: regression suites rerun after each merge |
| Security tests, representation matrix, transactions and rollback, consumers | Deven | James: independent QA rerun (§3) |
| QA runner and evidence, peer testing, deployment readiness, demo script | Deven | James: independent QA rerun (§3) |
| QA plan, Build 3 handoff | both | both |

Every change went through a pull request on its own branch.

## 8. Known limitations

- **Demo data is synthetic.** The demo passwords are public in this file and the README, so never load `seed.sql` on a real site ([DEPLOYMENT.md](DEPLOYMENT.md) §4).
- **Logins:** a login token is an opaque bearer token in the browser's `sessionStorage`. There are no refresh tokens, a logout ends only that one token, and changing a password doesn't end the user's other sessions.
- **Rate limit:** it counts by email and by `REMOTE_ADDR`. Behind a proxy every client would share one IP.
- **TMDB:** live data needs a `TMDB_API_KEY`. Without one, the details endpoint still answers and reports `not_configured`.
- **Single-threaded server:** `composer start` (`php -S`) handles one request at a time. The concurrency check needs parallel workers (README) or Apache.
- **Running the tests:**
  - The suites add and delete rows, so run `php bin/db-reset.php` before each run. The contract check registers `contract_user` and leaves `sam` rate-limited.
  - The migration check needs the full git history (`git fetch --unshallow` in a shallow clone).
  - The browser test needs a one-time Chromium download.
- **Seed data:** `seed.sql` and `db-reset.php` delete titles imported from TMDB. Run `php bin/tmdb-import.php` again afterwards.

## 9. Next tasks (for the Nov 27 QA report)

1. Triage the findings from the Nov 19 peer-testing session: each one becomes a GitHub issue labelled `bug` with its test ID, fixed or listed as a known limitation.
2. Rerun `php bin/qa-run.php` at the final commit and compare it with [qa/2026-11-18_6aaaa2a/results.md](qa/2026-11-18_6aaaa2a/results.md).
3. Report on the deferred items in §5: deployment, unit tests and the idempotency key.
