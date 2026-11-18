# CineCritique: peer tester guide (Nov 19 QA session)

CineCritique is a movie review API (Slim 4 + MariaDB) with a small website and a dashboard. You are testing the **`build-3`** snapshot. All data is synthetic: never type a real password or personal data.

## 1. Set up (about 10 minutes)

You need PHP 8.1+ (with `pdo_mysql`, `curl`, `dom`), Composer, MariaDB/MySQL running, and Git.

```
git clone https://github.com/fatherxcracker/Web-Services-Project.git
cd Web-Services-Project
git checkout build-3
composer install
cp Database/config.example.php Database/config.local.php     (Windows: copy)
php bin/db-reset.php          # expect: done: 11 titles, 4 users, 14 reviews, 4 watchlist items
composer start                # API + website on http://localhost:8080, keep it open
composer client               # (second terminal) dashboard on http://localhost:5500
```

Edit `Database/config.local.php` only if your database user or password is not `root` / empty. Stuck? The "If something goes wrong" table in the README covers the usual errors. Movie data from TMDB is optional: without a key the details page says "TMDB details unavailable", which is the intended behaviour.

## 2. Demo accounts

Log in with the **email** (website: http://localhost:8080/login.html, dashboard: http://localhost:5500/).

| Email | Password | Can do |
|---|---|---|
| `rita@example.com` | `rita-demo-2026` | curator: add and edit movies, write reviews |
| `pat@example.com` | `pat-demo-2026` | user: write reviews, watchlist |
| `sam@example.com` | `sam-demo-2026` | user: write reviews, watchlist |
| `admin@example.com` | `admin-demo-2026` | admin: everything, including delete a movie |

## 3. What to try

| # | Try | You should see |
|---|---|---|
| 1 | Browse http://localhost:8080/movies.html as a guest, open a movie | list and movie page; no review form, no "Add to watchlist" |
| 2 | Log in as Pat, write a review, add the movie to the watchlist, change its status, log out | each step works; after logout the form is gone |
| 3 | Write a second review of the same movie as Pat | a clear 409 message (one review per movie) |
| 4 | Dashboard, log in as Sam, press Edit or Delete on Pat's review | a clear 403 FORBIDDEN message; the review is unchanged |
| 5 | Dashboard, log in as Rita, add a movie, edit it | works; Pat and Sam cannot add movies |
| 6 | Log in with a wrong password 6 times | 429 and a wait time. Reset with `php bin/db-reset.php` |
| 7 | Try to break it: empty fields, rating 11, a very long review, `page=-1`, `?sort=nonsense`, a movie id that does not exist | a clear 4xx error (or a sensible result) each time, never a crash, a 500 or a blank page |
| 8 | `curl -H "Accept: application/xml" http://localhost:8080/v1/movies/1` (and `application/yaml`) | the same movie as XML / YAML |
| 9 | Read the API in `docs/openapi.yaml` and try 2 or 3 requests in Postman or curl with a token from `POST /v1/auth/login` | responses match the documentation |

Anything surprising counts, even if you are not sure it is a bug: wrong message, confusing page, slow response, typo.

## 4. Report what you find

Open a GitHub issue using the **Peer testing finding** template (Issues > New issue). One finding per issue. Please include:
- what you did (steps), what you expected, what happened
- the **request ID**: the `requestId` in an error message, or the `X-Request-Id` response header
- a screenshot for anything on a page
- your machine (OS, PHP version) and the commit: `git rev-parse --short HEAD`

Severity guide: **High** = data loss, security hole, or a 500 error; **Medium** = wrong status or wrong data; **Low** = wording, layout, typo. We triage after the session and list every finding in the QA report. Thank you!
