# Build 3 demo script (issue #90)

About 15 minutes. Every command below was run end to end before this script was written; the "Expect" lines are the real answers.
Two terminals: **T1** runs the server and nothing else, **T2** is where you type. Font size up, one browser tab ready on http://localhost:8080/movies.html (only for the closing look at the pages).

## 0. Before the demo (5 minutes earlier)

1. Close `composer start` / `composer client` and anything on ports 8080 and 5500.
2. Do section 1 once now to be sure it works on this machine, then reset the data (below) so the demo starts clean.
3. Have the QA evidence open in a tab: `docs/qa/2026-11-18_6aaaa2a/results.md` (56 of 56) in case something does not run.
4. **Reset between every rehearsal**: `php bin/db-reset.php`. The demo adds rows, and the login rate limit remembers failed logins.

| Time | Part | You show |
|---|---|---|
| 2 min | 1. Recreate from the tag | the release builds from a clean clone |
| 3 min | 2. Allowed workflow | login, review, watchlist, status, logout |
| 1 min | 3. Denied cross-user action | 403 and the data unchanged |
| 2 min | 4. Collection controls | filter, sort, pages, links, all errors in one 422 |
| 2 min | 5. JSON / XML / YAML | the same data in three formats, 406 for the rest |
| 1 min | 6. Composite endpoint | our data + reviews + TMDB in one answer |
| 2 min | 7. Rejected mutation | 422, no row changed, the log line by request ID |
| 2 min | 8. Newman and the consumer | 101 requests, 176 assertions; 131 checks |

## 1. Recreate from the tag (T1 and T2)

**Say:** "Everything I show now runs from a fresh clone of the `build-3` tag, not from my working folder."

```bash
cd /tmp && rm -rf cc-demo
git clone --branch build-3 https://github.com/fatherxcracker/Web-Services-Project.git cc-demo
cd cc-demo
git describe --tags && git log -1 --oneline
composer install --no-dev
cp /PATH/TO/YOUR/PROJECT/Database/config.local.php Database/config.local.php
php bin/db-reset.php
```

Expect: `build-3`, then `done: 11 titles, 4 users, 14 reviews, 4 watchlist items`.
`config.local.php` is your private database setting (git-ignored, so a clone never has it). Replace `/PATH/TO/YOUR/PROJECT` with your project folder.

In **T1**, in the same folder: `composer start`. Back in **T2**:

```bash
source bin/demo-env.sh
curl -s "$B/v1/movies?limit=2" | pp
```

Expect: `demo helpers ready ...`, then a page of 2 movies with `metadata` and `links`.

**If it fails:** `Class "Slim\..." not found` means `composer install` did not run; `config.local.php is missing` means the `cp` line; `Connection refused` means start the database. Fallback: run the demo from your normal project folder (`php bin/db-reset.php`, `composer start`) and say so.

## 2. Allowed workflow: Pat (2 to 3 minutes)

**Say:** "A normal user: log in, review a movie, add it to the watchlist, change its status, log out. The token is a random value; the database keeps only its hash."

```bash
PAT=$(tok pat); echo "token: ${PAT:0:12}..."
curl -s "$B/v1/auth/me" -H "Authorization: Bearer $PAT" | pp
curl -s -X POST "$B/v1/movies/7/reviews" -H "Authorization: Bearer $PAT" -H "$H" -d '{"rating":8,"body":"Demo review"}' | pp
curl -s -X POST "$B/v1/me/watchlist" -H "Authorization: Bearer $PAT" -H "$H" -d '{"movieId":7,"status":"planned"}' | pp
curl -s -X PUT "$B/v1/me/watchlist/7" -H "Authorization: Bearer $PAT" -H "$H" -d '{"status":"watching"}' | pp
```

Expect: `/auth/me` shows `popcornpat`, role `user`; the review is created (`"id": 15`, `"userId": 2`, from the token, never from the request body); the watchlist item is `planned`, then `watching`.

**Say:** "A second review of the same movie is refused, and after logout the token is dead."

```bash
curl -s -X POST "$B/v1/movies/7/reviews" -H "Authorization: Bearer $PAT" -H "$H" -d '{"rating":8,"body":"again"}' | pp
curl -s -o /dev/null -w "logout: %{http_code}\n" -X POST "$B/v1/auth/logout" -H "Authorization: Bearer $PAT"
curl -s -o /dev/null -w "same token after logout: %{http_code}\n" "$B/v1/auth/me" -H "Authorization: Bearer $PAT"
php bin/sql.php "SELECT review_id, user_id, movie_id, rating FROM reviews WHERE movie_id = 7"
php bin/sql.php "SELECT user_id, movie_id, status FROM watchlist_items WHERE user_id = 2"
php bin/sql.php "SELECT LEFT(token_hash, 12) AS token_hash_start, user_id FROM api_tokens WHERE user_id = 2"
```

Expect: `409 CONFLICT "User 2 has already reviewed movie 7"`; `logout: 204`; `same token after logout: 401`; one review row; watchlist rows for movie 7 with status `watching`; no token row for Pat left after logout (`(no rows)`).

**Code if asked:** `src/Auth/Auth.php` (who may do what), `src/Controllers/ReviewController.php`, `src/Controllers/WatchlistController.php`.

## 3. Denied cross-user action: Sam (1 minute)

**Say:** "Sam is logged in and valid, but review 2 belongs to Pat. The answer is 403, not 401, and nothing changes."

```bash
SAM=$(tok sam)
curl -s -X PUT "$B/v1/reviews/2" -H "Authorization: Bearer $SAM" -H "$H" -d '{"rating":1,"body":"hacked"}' | pp
curl -s -X DELETE "$B/v1/reviews/2" -H "Authorization: Bearer $SAM" | pp
curl -s -X POST "$B/v1/movies/7/reviews" -H "$H" -d '{"rating":8,"body":"x"}' | pp
curl -s "$B/v1/reviews/2" | pp
```

Expect: two `403 FORBIDDEN "You can only change your own reviews"`; the guest request is `401 UNAUTHORIZED "Login required"`; review 2 still says rating 8, "Classic adventure, great score."

**Code if asked:** `src/Auth/Auth.php`, the owner check (line starting `You can only change your own ...`).

## 4. Collection controls (2 minutes)

**Say:** "The list endpoint filters, sorts and pages on the server, and tells the client where the next page is."

```bash
curl -s "$B/v1/movies?type=movie&genre=Crime&sort=year&order=desc&limit=2" | pp
curl -s "$B/v1/movies?limit=4&page=2&sort=title" | pp
curl -s "$B/v1/movies?q=star&yearFrom=1970&yearTo=1990" | pp
curl -s "$B/v1/movies?type=cartoon&sort=director&yearFrom=2020&yearTo=1990" | pp
```

Expect: Crime movies newest first (`The Departed` 2006, then `Goodfellas` 1990), `totalItems: 3`, `totalPages: 2`; page 2 of 3 with `prev` and `next` links (`Goodfellas, Grown Ups, Happy Gilmore, Star Wars`); the search returns `Star Wars`; the last request returns **one** 422 listing all three bad parameters (`type`, `yearFrom`, `sort`).

**Code if asked:** `src/Repositories/MovieRepository.php` (the filters are bound parameters; the sort column comes from a fixed list, never from the request).

## 5. JSON / XML / YAML (2 minutes)

**Say:** "The format follows the Accept header; the data is the same."

```bash
curl -s -H "Accept: application/xml" "$B/v1/movies/7"
curl -s -H "Accept: application/yaml" "$B/v1/movies/7"
curl -s -H "Accept: text/csv" "$B/v1/movies/7" | pp
python tests/format_matrix.py --out /tmp/fm | tail -2
```

Expect: XML with `<title>Good Time</title>` (and `<posterUrl nil="true"/>`); YAML with `title: "Good Time"`; `406 NOT_ACCEPTABLE ... Supported formats: application/json, application/xml, application/yaml.`; and `85 of 85 checks pass, 0 do not`. The matrix result is saved in `docs/evidence/format_matrix.md`.
(If `python` is not found: `source .venv/bin/activate`.)

**Code if asked:** `src/Http/Negotiator.php`, `src/Middleware/ContentNegotiationMiddleware.php`, the encoders in `src/Http/`.

## 6. Composite endpoint (1 minute)

**Say:** "One request returns our movie, its latest reviews and live data from TMDB. If TMDB is down or not configured, the movie and reviews still come back and `tmdb` says why."

```bash
curl -s "$B/v1/movies/1/details" | pp
```

Expect: `movie` (Star Wars), `reviews` with `totalItems: 2`, then `tmdb`: either `"status": "ok"` with poster and cast (real key) or `"status": "unavailable"` with a `reason` (`not_configured`, `unreachable`, `timeout` ...). **Both are the right behaviour**; the HTTP status is 200 either way.

**Code if asked:** `src/Controllers/MovieDetailsController.php`, `src/External/TmdbClient.php` (3 second limit, every failure becomes a `reason`). The proof for every reason is `php tests/composite_check.php`.

## 7. Rejected mutation: DB rows and the log line (2 minutes)

**Say:** "A write that is refused must change nothing, and we can prove it from the database and the log."

```bash
php bin/sql.php "SELECT COUNT(*) AS reviews_before FROM reviews"
SAM=$(tok sam)
R=$(curl -s -X POST "$B/v1/movies/4/reviews" -H "Authorization: Bearer $SAM" -H "$H" -d '{"rating":11,"body":"x"}'); echo "$R" | pp
php bin/sql.php "SELECT COUNT(*) AS reviews_after FROM reviews"
grep "$(echo "$R" | rid)" logs/app.log
```

Expect: `422 VALIDATION_FAILED` with `rating: is required and must be a whole number from 1 to 10`; the same review count before and after (15 on a fresh seed plus the one created in part 2: 15 before and after); and two log lines with the request ID, for example `WARNING [6f11470ad295cb82] 422 POST /v1/movies/4/reviews Validation failed`. The log never contains the token, the password or the request body.

**Say (optional, if asked about half-done writes):** "Deleting a movie removes its watchlist entries, reviews and the movie in one transaction; `php tests/rollback_check.php` forces a failure on the last step and shows 42 checks that nothing was left half-changed (evidence: `docs/evidence/rollback_check.md`)."

## 8. Newman and the consumer (2 minutes)

**Say:** "The same behaviour as automated tests: a Postman collection run by Newman, and a PHP program that uses the API like a client would."

Reset first (the tests add rows and the rate limit), then:

```bash
php bin/db-reset.php
newman run docs/CineCritique.postman_collection.json | tail -22
php bin/db-reset.php
php bin/consumer.php | tail -3
```

Expect: Newman `iterations 1 / requests 101 / assertions 176`, `failed 0`; the consumer ends `131 passed, 0 failed`. If asked how the whole thing was run for the QA report: `php bin/qa-run.php` (evidence in `docs/qa/2026-11-18_6aaaa2a/`, 56 of 56).

## 9. Optional last look: the pages (30 seconds)

In the browser: http://localhost:8080/movies.html (guest: no review form), log in as `pat@example.com` / `pat-demo-2026` on the login page.

## If something goes wrong

| Symptom | Do this |
|---|---|
| `429` on login, or the consumer fails right after rehearsing | `php bin/db-reset.php` (the rate limit remembers failed logins for 15 minutes) |
| `Connection refused` / 500 | the database is not running; start MAMP / WAMPoon, then `php bin/db-reset.php` |
| `Address already in use` | something else is on port 8080: `lsof -i :8080`, stop it |
| `tok` returns nothing | the server is not running, or the data is not reset; check T1 |
| TMDB shows `unavailable` | expected without a key or without internet: show it as the resilience feature |
| Anything unexplained | say "this is what the QA run showed" and open `docs/qa/2026-11-18_6aaaa2a/results.md` and the screenshots in the same folder |

## Questions to be ready for

- **Why 401 for the guest but 403 for Sam?** 401 = we do not know who you are; 403 = we know, and you are not allowed.
- **Where does the owner of a review come from?** From the token, never from the request body (`src/Auth/Auth.php`).
- **Why is the sort a fixed list?** So a request can never put its own text into the SQL; values are bound parameters.
- **How are passwords and tokens stored?** Passwords with `password_hash`; tokens only as a SHA-256 hash (`api_tokens.token_hash`).
- **What if TMDB is down?** The composite answer is still 200, with `tmdb.reason`; tested in `tests/composite_check.php`.
- **What did you not do?** No public deployment (`docs/DEPLOYMENT.md` says why and how it would be done); the full list of limits is in the Build 3 handoff.
