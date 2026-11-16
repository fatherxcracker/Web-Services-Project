# Security tests (Build 3, issue #75)

Two suites run the same access table from [SECURITY_PLAN.md](SECURITY_PLAN.md) against the running API.
Reseed first (`php bin/db-reset.php`, or import `Database/schema.sql` then `Database/seed.sql`).

| Suite | Run | Result when everything works |
|---|---|---|
| `bin/consumer.php`, section 7 | `php bin/consumer.php` | `106 passed, 0 failed` |
| Postman folder "8. Security" | `newman run docs/CineCritique.postman_collection.json` | `0 failed` (whole collection: 101 requests, 176 assertions) |

Save evidence for the QA report: `php bin/consumer.php > docs/evidence/security_consumer.txt` and
`newman run docs/CineCritique.postman_collection.json > docs/evidence/security_newman.txt`.

## What is checked

| Case | Expected | Examples |
|---|---|---|
| Guest on a protected route | 401 `UNAUTHORIZED` + `WWW-Authenticate` | POST/PUT/DELETE movies, POST/PUT/DELETE reviews, every watchlist route, `/v1/auth/me`, `/v1/auth/logout` |
| Bad token or wrong header | 401 | `Bearer not-a-real-token`, `Basic ...` |
| Bad token on a public GET | 200 (treated as a guest) | `GET /v1/movies/1` |
| Right account, wrong role | 403 `FORBIDDEN` | pat or sam POST/PUT/DELETE movie; rita (curator) DELETE movie |
| Another user's data | 403 | sam or rita PUT/DELETE pat's review; admin PUT pat's review; pat reads or writes sam's watchlist; admin writes pat's watchlist |
| Owner | 2xx | pat PUT own review; pat uses `/v1/me/watchlist` and `/v1/users/2/watchlist` |
| Admin | 2xx | admin DELETE any review; admin READ any watchlist |
| Author from the token | `userId` in the body ignored | pat POSTs a review with `"userId": 3`, the review belongs to pat |
| Duplicate register | 409 `CONFLICT` | existing email, existing username (invalid fields: 422) |
| Rate limit | 429 `RATE_LIMITED` + `Retry-After` | five wrong logins for one email (401 each), the sixth is 429 |
| Token after logout | 401 | logout 204, then the same token on `/v1/auth/me` and `/v1/auth/logout` |

**Nothing changed after a denial.** Every group of denied writes is followed by a GET that proves the
data is unchanged (movie genre, review text and rating, review count, watchlist status, movie count).

## Same checks in the database (phpMyAdmin, after a run)

```sql
SELECT COUNT(*) FROM movies;                                   -- 11: the test movie was deleted again
SELECT COUNT(*) FROM reviews  WHERE body IN ('Security review', 'Security test review', 'Hijacked');   -- 0
SELECT COUNT(*) FROM watchlist_items WHERE movie_id > 11;      -- 0
SELECT COUNT(*) FROM users;                                    -- 4: nothing was registered
SELECT email, COUNT(*) FROM login_attempts GROUP BY email;     -- only ghost-...@example.com rows (the rate-limit test)
SELECT LENGTH(token_hash) FROM api_tokens LIMIT 1;             -- 64: only a SHA-256 hash is stored, never the token
```

## Notes

- The rate-limit test uses an email nobody owns (`ghost-<random>@example.com`), so no demo account gets locked.
  The limit also counts failures per IP (20 in 15 minutes). Each suite adds about six, so after many
  runs in a row wait 15 minutes or reseed.
- The consumer needs the demo accounts from the seed (rita, pat, sam, admin).
