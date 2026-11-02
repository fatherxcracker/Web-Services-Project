# CineCritique — Build 1 Handoff

| | |
|---|---|
| **Build SHA** | `72d98c5` |
| **Repository** | https://github.com/Superdev514/Web-Services-Project |
| **Stack** | PHP 8.1+ (tested on 8.3, team runs 8.5), Slim 4, MariaDB, Bootstrap 5 (CDN), plain JavaScript |
| **Owners** | James Luciano (API: routing, controller, repository) · Deven Shah-Phan (schema, seed data, pages) |
| **Reviewers** | Each owner reviews the other's half before the Build 1 commit |

Build 1 proves the layers talk to each other:

```
movies.html / movie.html  →  fetch GET /v1/movies[/{id}]  →  public/index.php (Slim router)
  →  MovieController  →  MovieRepository (PDO, SQL)  →  MariaDB `cinecritique`
  →  JSON response  →  rendered as a table / detail card
```

---

## 1. Setup and run (Windows + WAMPoon)

Run from the project folder (`D:\Wampoon\htdocs\Web-Services-Project`) in **Command Prompt**:

```bat
:: 1. Dependencies (Slim 4 + PSR-7)
composer install

:: 2. DB config — only if Database\config.local.php doesn't exist yet
copy Database\config.example.php Database\config.local.php

:: 3. Database: start MariaDB in WAMPoon first, then
mysql -u root < Database\schema.sql
mysql -u root < Database\seed.sql

:: 4. Start the API + pages
php -S localhost:8080 -t public
```

If `mysql` isn't on your PATH, use phpMyAdmin instead: **Import** → `Database/schema.sql` → Go, then **Import** → `Database/seed.sql` → Go.

Requirement: the PHP CLI needs `pdo_mysql` enabled. Check with `php -m | findstr pdo_mysql`.

## 2. Page locations

| Page | URL | Calls |
|---|---|---|
| Movie list | http://localhost:8080/movies.html (also `/`) | `GET /v1/movies` |
| Movie detail / ID lookup | http://localhost:8080/movie.html?id=1 | `GET /v1/movies/{id}` |


## 3. Endpoint map

| Method | URI | Purpose | Status |
|---|---|---|---|
| GET | `/v1/movies` | List all movies/series | **Implemented** |
| GET | `/v1/movies/{id}` | One movie/series | **Implemented** |

| GET | `/v1/movies/{id}/reviews` | Reviews for a movie | Planned (Build 2) | ----- (done for lab 6 part 4)

| GET | `/v1/users/{userId}/watchlist` | A user's watchlist | Planned (Build 2) | ----- (done for lab 6 part 4)

| POST | `/v1/movies` | Add a movie (high-level users) | Planned (Build 3) |

| POST | `/v1/movies/{id}/reviews` | Write and rate a review | Planned (Build 3) | ----- (done for lab 6 part 4)

| POST | `/v1/users/{userId}/watchlist` | Add to watchlist | Planned (Build 3) | ----- (done for lab 6 part 4)

| POST | `/v1/auth/register` | Create account | Planned (Build 3) |
| POST | `/v1/auth/login` | Log in | Planned (Build 3) |

| PUT | `/v1/reviews/{id}` | Update a review's rating and body (validated) | **Implemented** (Lab 6 Part 4) |
| PUT | `/v1/users/{userId}/watchlist/{movieId}` | Change an item's status (validated) | **Implemented** (Lab 6 Part 4) |

"Planned" routes are **not routed** in `public/index.php`. They're only documented (OpenAPI, tag `Planned`) and currently return a JSON 404. There are no stubs.

## 4. Relational model

```
users (user_id PK, username, email, password_hash, level)
movies (movie_id PK, tmdb_id, type, title, release_year, runtime_minutes, genre, synopsis, poster_url)
reviews (review_id PK, movie_id FK -> movies, user_id FK -> users, rating, body)
watchlist_items (PK(user_id, movie_id), user_id FK -> users, movie_id FK -> movies)
```

- One user has many reviews and many watchlist items. One movie has many reviews and can be on many watchlists.
- Only plain types are used: `INT` for ids, numbers and ratings, `VARCHAR` for text. `type` is `'movie'` or `'series'`.
- Schema: `Database/schema.sql`
- Seed data: `Database/seed.sql`. It has 11 real titles (9 movies, 2 series) with made-up users, reviews and watchlists: 3 users, 14 reviews and 4 watchlist rows.
- `averageRating` and `reviewCount` in the JSON are computed live with a `LEFT JOIN` on `reviews`, so the read goes through the relationship, not a hard-coded value.
- `tmdb_id` and `poster_url` are empty now. They're filled by the Build 2 TMDB import.

## 5. Focused checks

Start the seeded server (`php -S localhost:8080 -t public`), then open each URL in your browser. Check the status code with F12, then the Network tab.

| Check | URL |
|---|---|
| Existing item | http://localhost:8080/v1/movies/1 |
| Missing item | http://localhost:8080/v1/movies/9999 |
| Populated list | http://localhost:8080/v1/movies |
| List and item agree | compare http://localhost:8080/v1/movies/7 with the 7th entry of the list |

**Empty-list check (isolated fixture).** This uses a *separate* database, `cinecritique_test`, with an empty `movies` table, so the seeded `cinecritique` database is never modified:

```bat
mysql -u root < Database\empty_fixture.sql
set DB_NAME=cinecritique_test
php -S localhost:8081 -t public
```
Then open http://localhost:8081/v1/movies.

**Cleanup.** Stop the :8081 server and run `mysql -u root -e "DROP DATABASE cinecritique_test"`. To confirm the seed is intact, reload http://localhost:8080/v1/movies and check it still shows `"count":11`. To fully reset the seed at any time, re-run `mysql -u root < Database\seed.sql`.

### Results

Recorded 2026-10-14 on the dev build (PHP 8.3, MariaDB 10.11). **Re-run on your machine and update the "Actual" column before submitting.**

| # | Check | Request | Expected | Actual | Result |
|---|---|---|---|---|---|
| 1 | Existing item | `GET /v1/movies/1` | 200, `id 1`, "Star Wars", movie, 1977, `averageRating 8.5` (seed reviews 9 + 8), `reviewCount 2` | `200 {"id":1,"type":"movie","title":"Star Wars","releaseYear":1977,"runtimeMinutes":121,"genre":"Sci-Fi",…,"averageRating":8.5,"reviewCount":2}` | PASS |
| 2 | Missing item | `GET /v1/movies/9999` | 404 `{"error":{"status":404,"message":"Movie with id 9999 not found"}}` | `404 {"error":{"status":404,"message":"Movie with id 9999 not found"}}` | PASS |
| 3 | Populated list | `GET /v1/movies` | 200, `count 11`, titles in seed order (ids 1–11) | `200 {"data":[{"id":1,…"Star Wars"…}, … {"id":11,…"The Sopranos"…}],"count":11}` | PASS |
| 4 | List ↔ item agree | `GET /v1/movies/7` vs `data[6]` | identical objects | identical ("Good Time", no reviews → `averageRating null`, `reviewCount 0`) | PASS |
| 5 | Empty list | `GET /v1/movies` on `cinecritique_test` | 200 `{"data":[],"count":0}` | `200 {"data":[],"count":0}` | PASS |

Extra checks also observed: `GET /v1/movies/abc` returns a JSON 404, `POST /v1/movies` returns a JSON 405, and every response is `Content-Type: application/json`.

**Seed agreement:** checks 1, 3 and 4 compare the API output to the rows in `Database/seed.sql` (ids, titles, order and computed rating), not just to status codes.

### OpenAPI validation

`docs/openapi.yaml` (OpenAPI 3.0.3):
- `openapi-spec-validator` reports **OK**.
- Redocly CLI `lint` reports **valid**. The only warnings left are that planned operations have no 4xx responses yet and that the server URL is localhost.
- Live responses were also checked against the `Movie`, `MovieList` and `Error` schemas, and all 4 matched.
- To check it yourself, paste the file into https://editor.swagger.io.

## 6. Next builds

**Build 2**
1. TMDB import script (CLI, `bin/import_tmdb.php`). It pulls popular movies and series using `TMDB_API_KEY` and upserts them by `tmdb_id`.
2. Filtering on `GET /v1/movies` (`?type=`, `?genre=`, `?q=` title search).
3. Sorting (`?sort=title|year|rating`).
4. Pagination (`?page=&limit=`), with `meta.total`/`page` added to the list envelope.
5. `GET /v1/movies/{id}/reviews` and `GET /v1/users/{userId}/watchlist`.
6. Poster images on the list and detail pages.

**Build 3**
1. Registration and login (`password_hash`, token or session).
2. `POST` reviews (one per user per movie, rating 1–10) and watchlist add/remove.
3. User progression: compute `users.level` from review count and gate features by level (e.g. level 3 can add movies).
4. Input validation and consistent 400/401/403 error responses.
5. Automated test suite (PHPUnit) in place of the check script.
