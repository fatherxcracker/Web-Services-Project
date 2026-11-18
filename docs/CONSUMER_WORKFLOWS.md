# Consumer workflows: an allowed and a denied path (Build 3, #83)

Three clients use the API from the outside, and each one does the same story: **log in, review, add to the watchlist, read the movie, log out (allowed), then try something that is not theirs and get refused (denied).**

| Client | Where | Proof |
|---|---|---|
| PHP consumer | `bin/consumer.php`, section 8 | `php bin/consumer.php` |
| Web pages (JavaScript) | `public/` on port 8080 | `python tests/pages_workflow.py` (part 1) |
| Client dashboard (JavaScript, another origin) | `client/` on port 5500 | `python tests/pages_workflow.py` (part 2) |

## The workflow, step by step

| Step | PHP consumer | Web pages | Dashboard |
|---|---|---|---|
| Not logged in | guest gets 401 on protected routes (section 7) | no review form, no watchlist button; watchlist page sends a guest to the login page | the forms stay visible on purpose; saving as a guest shows **401** |
| Log in | `POST /v1/auth/login`, token sent as `Bearer` | login page, navbar says "Logged in as ..." | login box on the page |
| Review | `POST /v1/movies/{id}/reviews`, author comes from the token | review form, "Review added." | review form, "Created review #..." |
| Add to watchlist | `POST /v1/me/watchlist` | "+ Add to my watchlist" | (not part of the dashboard) |
| Read the composite | `GET /v1/movies/{id}/details` shows the new review | movie page shows our movie, reviews and a TMDB line | (not part of the dashboard) |
| Log out | `POST /v1/auth/logout`, then the token gives 401 | Log out button, session forgotten, old token gives 401 | Log out button |
| **Denied:** another user's review | sam `PUT` and `DELETE` pat's review: **403**; a guest: 401; the review is unchanged | the page hides Edit/Delete on other people's reviews (the API still enforces it) | sam presses **Edit** and **Delete** on pat's review: **403 FORBIDDEN** shown |

## How each status is handled

| Status | PHP consumer | Web pages (`public/assets/app.js`) | Dashboard (`client/js/api.js`) |
|---|---|---|---|
| **401** not logged in or dead token | checks `UNAUTHORIZED` and the `WWW-Authenticate` header | a token that is refused ends the session: back to the login page with "Your session expired" (`callApi`); a guest sees "Please log in." | forgets the token and shows `401 UNAUTHORIZED` |
| **403** not allowed | checks `FORBIDDEN` and that nothing changed | "Your account is not allowed to do this." (`apiErrorHtml`) | shows `403 FORBIDDEN` with the request ID |
| **409** already exists | second review and second watchlist add: `CONFLICT`, still one row | watchlist: "Already on your watchlist"; review: the API's 409 message | shows `409 CONFLICT` |
| **429** too many logins | sixth wrong login: `RATE_LIMITED` and a `Retry-After` header | login page: "Too many failed attempts. Try again in N minute(s)." from `Retry-After` | shows the API's message ("Try again in 15 minutes"; `Retry-After` itself is not exposed by CORS) |
| **TMDB unavailable** | the composite answer is 200 with our movie and reviews; `tmdb.status` is `ok` or `unavailable` plus a reason, both accepted | "TMDB details unavailable: ..." instead of an error; our data is shown | does not use the composite endpoint |

TMDB being down is forced two ways: a new movie has no `tmdb_id`, so the consumer always meets `unavailable (no_tmdb_id)`; and `pages_workflow.py` starts a second API whose TMDB address is dead (movie 1 has a TMDB id) and checks the page. The full list of TMDB failure modes is in `tests/composite_check.php`.

## Run it

```
php bin/db-reset.php
composer start                          (terminal 1)
composer client                         (terminal 2)
php bin/consumer.php                    (terminal 3)       129 passed, 0 failed
python tests/pages_workflow.py          (terminal 3)       31 passed, 0 failed
```

The browser test needs a one-time setup inside the `.venv`: `pip install -r tests/requirements-browser.txt` and `playwright install chromium` (about 150 MB). `--headed` shows the browser, `--screenshots docs/evidence/pages_workflow` saves a PNG of each important moment (login 401, 409, 429, dashboard 403, TMDB unavailable) for the QA report.

Run `php bin/db-reset.php` between full runs: the login limit also counts wrong logins per IP address (20 in 15 minutes), and these runs make 11 of them.

## Try it by hand (about 5 minutes)

**Web pages** (http://localhost:8080/movies.html):
1. Open a movie as a guest: no review form, a "Log in" link. Open `watchlist.html`: you land on the login page with a message.
2. Log in with a wrong password: **401**. Log in as `pat@example.com` / `pat-demo-2026`.
3. On a movie page: write a review, then try to save another one: **409**. Press "+ Add to my watchlist" twice: the second says "Already on your watchlist".
4. In DevTools > Application > Session Storage, change the `token` in `cc.session` to `abc` and open `watchlist.html`: "Your session expired" (401).
5. Log out. On the login page enter a wrong password six times: the sixth shows "Too many failed attempts" (429).

**Dashboard** (http://localhost:5500):
1. As a guest, save a review: **401**. Log in as `sam@example.com` / `sam-demo-2026`.
2. Pick the movie with pat's review, press **Edit** on it and Save: **403 FORBIDDEN**. Press **Delete** twice (the first press asks "Confirm?"): **403**.
3. Save your own review: created. Save another: **409 CONFLICT**.

## Limits

- The dashboard has no watchlist and no composite view, so "add to the watchlist" and "TMDB unavailable" are shown on the web pages and in the PHP consumer.
- The web pages hide Edit and Delete on other people's reviews, so their own 403 is reached from the dashboard; the PHP consumer and the API tests cover the same denial directly.
- The browser test needs Chromium (a download), the PHP consumer needs nothing extra.
