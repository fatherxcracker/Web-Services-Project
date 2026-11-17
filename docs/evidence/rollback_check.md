# Rollback evidence (issue #80)

Written by `php tests/rollback_check.php`. Counts are **movies / reviews / watchlist_items / users** before and after each step. The check also compares a fingerprint (md5) of every row of those four tables, so a changed value would show even when the counts match. The importer scenarios use a FAKE TMDB (`tests/fake-tmdb/router.php`, fixture data). The forced failures are temporary database triggers that the script removes again.

| Part | Step | Expected | Result | Before | After |
|---|---|---|---|---|---|
| 1. movie DELETE | forced failure on the last delete (the movie row) | 500, nothing changed | PASS | 12 / 16 / 6 / 4 | 12 / 16 / 6 / 4 |
| 1. movie DELETE | the same DELETE with no failure | 204, only that movie's rows gone | PASS | 12 / 16 / 6 / 4 | 11 / 14 / 4 / 4 |
| 1. movie DELETE | repeat the DELETE | 404, nothing changed | PASS | 11 / 14 / 4 / 4 | 11 / 14 / 4 / 4 |
| 2. rejected write | create a movie with invalid fields | 422, nothing changed | PASS | 12 / 15 / 5 / 4 | 12 / 15 / 5 / 4 |
| 2. rejected write | create a movie, no token | 401, nothing changed | PASS | 12 / 15 / 5 / 4 | 12 / 15 / 5 / 4 |
| 2. rejected write | create a movie as a level-1 user | 403, nothing changed | PASS | 12 / 15 / 5 / 4 | 12 / 15 / 5 / 4 |
| 2. rejected write | create a movie with broken JSON | 400, nothing changed | PASS | 12 / 15 / 5 / 4 | 12 / 15 / 5 / 4 |
| 2. rejected write | create a movie with a text/plain body | 415, nothing changed | PASS | 12 / 15 / 5 / 4 | 12 / 15 / 5 / 4 |
| 2. rejected write | update a movie as a level-1 user | 403, nothing changed | PASS | 12 / 15 / 5 / 4 | 12 / 15 / 5 / 4 |
| 2. rejected write | update an unknown movie | 404, nothing changed | PASS | 12 / 15 / 5 / 4 | 12 / 15 / 5 / 4 |
| 2. rejected write | delete a movie as the curator | 403, nothing changed | PASS | 12 / 15 / 5 / 4 | 12 / 15 / 5 / 4 |
| 2. rejected write | delete a movie, no token | 401, nothing changed | PASS | 12 / 15 / 5 / 4 | 12 / 15 / 5 / 4 |
| 2. rejected write | delete an unknown movie as admin | 404, nothing changed | PASS | 12 / 15 / 5 / 4 | 12 / 15 / 5 / 4 |
| 2. rejected write | register with an existing email | 409, nothing changed | PASS | 12 / 15 / 5 / 4 | 12 / 15 / 5 / 4 |
| 2. rejected write | register with invalid fields | 422, nothing changed | PASS | 12 / 15 / 5 / 4 | 12 / 15 / 5 / 4 |
| 2. rejected write | second review of the same movie | 409, nothing changed | PASS | 12 / 15 / 5 / 4 | 12 / 15 / 5 / 4 |
| 2. rejected write | review with rating 11 | 422, nothing changed | PASS | 12 / 15 / 5 / 4 | 12 / 15 / 5 / 4 |
| 2. rejected write | review of an unknown movie | 404, nothing changed | PASS | 12 / 15 / 5 / 4 | 12 / 15 / 5 / 4 |
| 2. rejected write | edit another user's review | 403, nothing changed | PASS | 12 / 15 / 5 / 4 | 12 / 15 / 5 / 4 |
| 2. rejected write | delete another user's review | 403, nothing changed | PASS | 12 / 15 / 5 / 4 | 12 / 15 / 5 / 4 |
| 2. rejected write | add a movie that is already on the watchlist | 409, nothing changed | PASS | 12 / 15 / 5 / 4 | 12 / 15 / 5 / 4 |
| 2. rejected write | add to another user's watchlist | 403, nothing changed | PASS | 12 / 15 / 5 / 4 | 12 / 15 / 5 / 4 |
| 2. rejected write | add an unknown movie to the watchlist | 422, nothing changed | PASS | 12 / 15 / 5 / 4 | 12 / 15 / 5 / 4 |
| 3. importer | database fails on the 4th title of page 1 (after 2 inserts and 1 update) | error, nothing changed | PASS | 13 / 15 / 5 / 4 | 13 / 15 / 5 / 4 |
| 3. importer | the same import, no failure (10 titles, 1 already there) | 9 new, 1 updated | PASS | 13 / 15 / 5 / 4 | 22 / 15 / 5 / 4 |
| 3. importer | run the import again | 10 unchanged, nothing changed | PASS | 22 / 15 / 5 / 4 | 22 / 15 / 5 / 4 |
| 3. importer | TMDB answers 500 on page 2 | page 1 saved (5 new), page 2 nothing | PASS | 12 / 15 / 5 / 4 | 17 / 15 / 5 / 4 |
| 3. importer | run the import again after the failure | 5 new, 5 unchanged | PASS | 17 / 15 / 5 / 4 | 22 / 15 / 5 / 4 |
| 3. importer | TMDB sends broken JSON for the list | nothing changed | PASS | 12 / 15 / 5 / 4 | 12 / 15 / 5 / 4 |

Result: **42 checks passed, 0 failed.**
