# Transactions, rollback and retries (Build 3)

A failed write must leave **nothing half-changed**, and a client that is not sure whether its request arrived must know what is safe to send again.

## Which writes need a transaction

Almost every write in the API is **one SQL statement**, which the database already applies all-or-nothing. Only two operations change several rows in several steps, and both use a transaction (`beginTransaction`, `commit`, and `rollBack` on any error, then the error is re-thrown so the client gets a clean 500):

| Operation | Steps | Where |
|---|---|---|
| `DELETE /v1/movies/{id}` | delete its watchlist entries, delete its reviews, delete the movie | `MovieRepository::delete()` |
| TMDB import (`bin/tmdb-import.php`) | for each title on a page: insert it, or fill in its empty fields | `TmdbImporter::savePage()`, one transaction per TMDB page |

Transactions need **InnoDB** tables (the default in MariaDB 10 and MySQL 8, and what `schema.sql` creates). On MyISAM the same code would run without error but could not roll anything back.

## What was proved (`php tests/rollback_check.php`)

The script forces the failure with a temporary database trigger (removed again at the end), then compares the row counts **and a fingerprint of every row** of `movies`, `reviews`, `watchlist_items` and `users` before and after. The numbers are saved in [evidence/rollback_check.md](evidence/rollback_check.md).

| Forced failure | Result |
|---|---|
| Movie DELETE: the database refuses the last delete (the movie row), after the watchlist entries and reviews were already deleted | 500 `INTERNAL_ERROR` (no database text in the body). The movie, its 2 reviews and its 2 watchlist entries are all back; every table is identical |
| The same DELETE without the failure | 204; exactly that movie's rows are gone; repeating it gives 404 and changes nothing |
| 20 rejected writes (401, 403, 404, 409, 415, 422, 400) | row counts and fingerprints identical before and after, one by one |
| Importer: the database fails on the 4th title of a page, after 2 inserts and 1 update | nothing of the page is kept: the inserts are gone and the title that was filled in is empty again |
| Importer: TMDB answers 500 on page 2 | page 1 is kept (it was committed), page 2 leaves nothing; running the import again adds page 2 and does not duplicate page 1 |
| Importer: TMDB sends broken data | nothing is written |

Without the transactions the same script fails 6 checks (a failed delete lost 2 reviews and 2 watchlist entries; the importer kept part of a page), so it really tests the rollback.

## Which operations are safe to retry

"Safe" means: sending the same request again cannot create a duplicate or damage data. The second answer may still differ (that is fine and expected).

| Operation | Retry gives | Safe? |
|---|---|---|
| Every `GET` | the same data | Yes |
| `PUT /v1/movies/{id}`, `PUT /v1/reviews/{id}`, `PUT .../watchlist/{movieId}` | 200, same result (the whole record is replaced) | Yes |
| `DELETE` (movie, review, watchlist entry) | first 204, then 404 | Yes: the end state is the same, only the status differs |
| `POST /v1/auth/register` | first 201, then 409 | Yes: one account |
| `POST /v1/movies/{id}/reviews` | first 201, then 409 | Yes: one review per user and movie (unique key) |
| `POST /v1/me/watchlist` | first 201, then 409 | Yes: one entry per user and movie (primary key) |
| `POST /v1/auth/logout` | first 204, then 401 (the token is already revoked) | Yes |
| `POST /v1/auth/login` | 200 with a **new** token each time; the older tokens stay valid until they expire | Yes, but leaves extra tokens. Failed logins count towards the 429 limit |
| TMDB import (`bin/tmdb-import.php`, `--refresh`) | titles are matched on `tmdb_id` + type, never duplicated or overwritten; only empty fields are filled | Yes, and it can simply be run again after a failure |
| **`POST /v1/movies`** | 201 **again: a second movie with the same title** | **No** |
| `php bin/db-reset.php` | rebuilds every table | Destructive: deletes everything, on purpose |

**Known limit: `POST /v1/movies` is not safe to retry.** Two identical posts create two movies, because movie titles are not unique (different movies can share a title, so a unique key would be wrong) and the API has no idempotency key. A client that loses the answer to a `POST /v1/movies` should look the movie up (`GET /v1/movies?q=...`) before posting again. Adding an `Idempotency-Key` header would fix it; it is not part of Build 3.

Also note: if the importer hits a database error, it stops with a PHP error on the terminal (the failed page is rolled back and earlier pages stay saved). Run it again to continue.
