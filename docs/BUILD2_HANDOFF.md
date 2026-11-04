# CineCritique: Build 2 handoff

| | |
|---|---|
| **Build SHA** | fill in after the last Build 2 merge: `git rev-parse --short HEAD` on `main` |
| **Repository** | https://github.com/fatherxcracker/Web-Services-Project |
| **Stack** | PHP 8.1+ (team runs 8.5), Slim 4, MariaDB (WAMPoon), Bootstrap 5 (CDN), plain JavaScript, TMDB API |
| **Owners** | James Luciano (API, middleware, TMDB, composite, PHP consumer) · Deven Shah-Phan (schema, reviews and watchlist API, pages, JS consumer, Postman) |

Build 2 extends Build 1's two GETs into a working service: write operations, list controls, shared
error handling and logging, JSON/XML negotiation, a TMDB-backed composite resource with PHP and JS
consumers, and the security plan for Build 3.

---

## 1. Setup, migration and reseed

From the project folder, with MariaDB running in WAMPoon:

```bat
composer install
copy Database\config.example.php Database\config.local.php   :: only if it doesn't exist yet
```

Edit `Database\config.local.php`: set the database password, and add `define('TMDB_API_KEY', '...');` (free key from themoviedb.org > Settings > API).

**Database.** Build 2 changes the schema (`watchlist_items.status`) and the seed data (`tmdb_id` for every seed title).

- **Keep your Build 1 data:** in phpMyAdmin select `cinecritique`, **Import** `Database/migrations/002_build2.sql`. It is safe to run twice.
- **Or reseed from scratch (deletes all data):** **Import** `Database/schema.sql`, then **Import** `Database/seed.sql`, in this order.

Then load real titles:

```bat
php bin/tmdb-import.php            :: ~200 popular movies and series
php bin/tmdb-import.php --refresh  :: fills in runtimes and posters
composer start                     :: http://localhost:8080
```


## 2. What works: requirement → evidence

| Requirement | What we built | How to check |
|---|---|---|
| **Keep the first flow working** (item GET, list GET, simple pages, regression checks) | `GET /v1/movies/{id}`, `GET /v1/movies`, `movies.html`, `movie.html` | `php bin/consumer.php` re-runs the item, list and 404 checks; Build 1 checks are in [BUILD1_HANDOFF.md](BUILD1_HANDOFF.md) §5 |
| **Domain operations and pages** (create, update, delete) | `POST`/`PUT`/`DELETE /v1/movies`, reviews CRUD, watchlist CRUD; DELETE movie removes its reviews and watchlist rows in one transaction | README "Testing" tables; consumer section 3 creates, updates and deletes a movie |
| **Collection behaviour** (filter, sort, pagination, tie-breaker, bounded inputs, query-preserving navigation, edge cases) | `GET /v1/movies?type=&genre=&q=&yearFrom=&yearTo=&sort=&order=&page=&limit=`; sort allowlist + `movie_id` tie-breaker; `limit` 1–50, `page` 1–10000 (clamped); `links.first/prev/next/last` keep every filter | README "Testing": empty page past the end (200), invalid filter and sort (422), empty database (200 + empty `data`) |
| **Shared policy, errors, logging** | `RequestIdMiddleware`, `RequestLoggingMiddleware`, `ErrorHandler` + `ApiException`; one error shape `{"error":{status,code,message,requestId,details?}}`; PHP warnings become clean 500s; parameterized SQL, allowlisted `ORDER BY` | `logs/app.log` (one line per request, matching `X-Request-Id`); consumer section 4 |
| **Representation and negotiation** | JSON (default) and XML output on every route via `Accept` with q-values; 406 and 415; `Vary: Accept` | [FORMATS.md](FORMATS.md) has the input/output matrix and the semantic-consistency check; consumer section 5 |
| **Composite service and consumer** | `GET /v1/movies/{id}/details` = our movie + latest reviews + live TMDB (cast, rating, poster). 3 s timeout, 1 MB cap, validated numeric id, failure policy `{"status":"unavailable","reason":...}` with 200 | **PHP:** `php bin/consumer.php` (section 2). **JS:** `movie.html?id=1` shows the poster, cast and TMDB rating |
| **Client layer** (Exercise 4: CORS + `client/` dashboard) | `CorsMiddleware` (preflight 204, origin allowlist, exposed `Location`/`X-Request-Id`); `client/` dashboard on its own origin with movies (a) filtered, paginated list with Previous/Next, (b) POST/PUT form with browser checks + the API's 422 shown per field, (c) Delete button | `composer start` + `composer client`, open http://localhost:5500; README "Client dashboard". Reviews section (Deven, #38): list with `minRating`/`userId` filters + Previous/Next, POST/PUT form with 422 per field, Delete |
| **Security preparation and progress evidence** | Roles, ownership, public/private routes, login approach | [SECURITY_PLAN.md](SECURITY_PLAN.md); `x-build3-access` on every operation in [openapi.yaml](openapi.yaml); this file |

## 3. Endpoint status

| Method | Route | Status | Build 3 access |
|---|---|---|---|
| GET | `/v1/movies` | **Done** (filters, sort, pagination) | public |
| GET | `/v1/movies/{id}` | **Done** | public |
| GET | `/v1/movies/{id}/details` | **Done** (composite + TMDB) | public |
| POST / PUT | `/v1/movies`, `/v1/movies/{id}` | **Done** (validation, 201 + `Location`) | curator |
| DELETE | `/v1/movies/{id}` | **Done** (transaction) | admin |
| GET / POST | `/v1/movies/{id}/reviews` | **Done** (pagination, `minRating`, `userId`) | public / user |
| GET / PUT / DELETE | `/v1/reviews/{id}` | **Done** | public / owner / owner or admin |
| GET / POST | `/v1/users/{userId}/watchlist` | **Done** | owner |
| GET / PUT / DELETE | `/v1/users/{userId}/watchlist/{movieId}` | **Done** | owner |
| POST | `/v1/auth/register`, `/login`, `/logout`; GET `/v1/auth/me` | **Planned** (documented, not routed) | see SECURITY_PLAN §3 |

The full contract is in `docs/openapi.yaml` (version `1.2.0-build2`). Both `openapi-spec-validator` and Redocly `lint` report it valid. The two remaining warnings are the localhost server URL and the planned `Forbidden` response that no live route uses yet.

## 4. Tests and requests

| What | Where | Result to expect |
|---|---|---|
| PHP consumer (regression + composite + CRUD + errors + XML) | `php bin/consumer.php` | `27 passed, 0 failed`, exit code 0 |
| Browser checks (list controls, details, 404, 422) | README "Testing" | the status in each row |
| Write operations | README "Testing" second table (Postman) | 201 / 200 / 204 / 404 / 422 |
| Empty list | README "Empty list" (`cinecritique_test` on port 8081) | 200 with empty `data` |
| TMDB failures | stop the network or remove the key, then open `/v1/movies/1/details` | still 200, `"tmdb":{"status":"unavailable","reason":...}` |
| Postman collection (regression + all Build 2 checks) | `docs/CineCritique.postman_collection.json` (run in Postman or `newman run`) | 42 requests, 73 assertions, 0 failed on a fresh seed |

## 5. Not finished in Build 2 (scheduled for Build 3)

Done during Build 2 and no longer open: migration 002 (#35), list page filters/sort + Prev/Next (#37), review write/edit/delete on the movie page and the `client/` Reviews section (#38), watchlist page + "Add to watchlist" + "Acting as" (#39), poster and cast on `movie.html` (#40), Postman collection (#41).

| Item | Owner | Notes |
|---|---|---|
| Authentication and authorization | James and Deven | everything in [SECURITY_PLAN.md](SECURITY_PLAN.md) §6; removes "Acting as" |
| XML request bodies; YAML output | James | named in FORMATS.md "Deferred to Build 3" |
| Review rating `CHECK`, `UNIQUE(user_id, movie_id)` with 409, `created_at` | Deven | migration 003 |
| Automated test suite (PHPUnit) | both | `bin/consumer.php` and the Postman collection cover the API from outside for now |

## 6. Known limits

- Every route is public until Build 3, so anyone can create or delete movies and act as any `userId`.
- TMDB data needs a valid `TMDB_API_KEY`. Without one, the details endpoint still works and reports `not_configured`.
- Re-importing `seed.sql` removes TMDB-imported titles. Run `bin/tmdb-import.php` again afterwards.
- `schema.sql` is destructive (drop + create); use `migrations/002_build2.sql` to upgrade a Build 1 database without losing data.
