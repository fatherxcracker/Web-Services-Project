# CineCritique: security plan (Build 2 → Build 3)

**Status:** plan only. In Build 2 every route is public and nothing below is enforced yet.
Build 3 implements it. Any route not listed here stays public until it is added to this document.

What Build 2 already does safely (kept in Build 3):

- SQL values always go in as PDO parameters; `ORDER BY` columns come from an allowlist (`MovieRepository::SORT_COLUMNS`).
- Every input is validated, and bad input returns `400`/`422` with field details.
- Errors use one JSON shape with a `requestId`. Stack traces and PHP warnings only go to `logs/app.log`, never to the client.
- Secrets (`DB_PASS`, `TMDB_API_KEY`) live in `Database/config.local.php`, which is git-ignored. The TMDB key is redacted from logs and never returned. Build 3 extends this to tokens and passwords (section 7).
- TMDB calls have a 3 s timeout, a 1 MB cap, no redirects, and only a validated numeric `tmdb_id` goes upstream.
- The pages escape all API data before inserting it into HTML (`esc()` in `public/assets/app.js`).
- CORS only allows listed origins (`CORS_ALLOWED_ORIGINS`, by default the `client/` dashboard on port 5500), never `*`. `Authorization` is already an allowed header, ready for Build 3 tokens.

---

## 1. Roles

| Role | Who | How it is decided |
|---|---|---|
| **guest** | anyone without a valid token | no `Authorization` header, or an invalid or expired token |
| **user** | a registered account | valid token, `users.role = 'user'` |
| **curator** | an experienced user | `users.role = 'user'` **and** `users.level >= 3` |
| **admin** | the site team | `users.role = 'admin'` |

- `level` stays what it is now: a progression value (1–3) that grows with review activity. It only unlocks the **curator** abilities (add and edit movies).
- `role` is a new column. Only an admin can change it, directly in the database; there is no API for promoting yourself.
- Each role can do everything the roles listed before it can (an admin can do everything a curator can).
- Seed accounts for testing: `reelrita` (level 3, curator), `popcornpat` (level 1, user), `cinesam` (level 2, user). Migration 003 adds one `admin` account. All four get real password hashes for the demo (see section 5).

## 2. Ownership

| Resource | Owner | Rule |
|---|---|---|
| Review (`reviews.user_id`) | the user who wrote it | Only the owner can edit it. The owner **or an admin** can delete it (moderation). Everyone can read it. |
| Watchlist (`watchlist_items.user_id`) | the user it belongs to | Private. Only the owner (or an admin) can read or change it. |
| Account (`users`) | the user | You can only see your own account details (`/v1/auth/me`). Email and password hash are never returned by any other route. |
| Movie | nobody (shared catalogue) | Curators and admins edit it, and only admins delete it. |

**The owner always comes from the token, never from the request.**

- `POST /v1/movies/{id}/reviews` stops reading `userId` from the body. The review belongs to the logged-in user. A `userId` that is still sent is ignored.
- `/v1/users/{userId}/watchlist...` checks that `{userId}` is the logged-in user. Build 3 also adds `/v1/me/watchlist` as a shortcut so pages don't need to know the id.
- One review per user per movie: a second one returns **409 CONFLICT** (a `UNIQUE (user_id, movie_id)` key in migration 003).

## 3. Public and private routes

**Legend:** **Public** = no login needed; **User** = logged in; **Owner** = logged in and owns the resource; **Curator** / **Admin** = that role or higher.

| Method | Route | Build 2 (now) | Build 3 access | Without access |
|---|---|---|---|---|
| GET | `/v1/movies` | public | **Public** | |
| GET | `/v1/movies/{id}` | public | **Public** | |
| GET | `/v1/movies/{id}/details` | public | **Public** | |
| POST | `/v1/movies` | public | **Curator** | 401 / 403 |
| PUT | `/v1/movies/{id}` | public | **Curator** | 401 / 403 |
| DELETE | `/v1/movies/{id}` | public | **Admin** | 401 / 403 |
| GET | `/v1/movies/{id}/reviews` | public | **Public** | |
| POST | `/v1/movies/{id}/reviews` | public, `userId` in body | **User** (owner = token) | 401 |
| GET | `/v1/reviews/{id}` | public | **Public** | |
| PUT | `/v1/reviews/{id}` | public | **Owner** | 401 / 403 |
| DELETE | `/v1/reviews/{id}` | public | **Owner or Admin** | 401 / 403 |
| GET | `/v1/users/{userId}/watchlist` | public | **Owner or Admin** | 401 / 403 |
| POST | `/v1/users/{userId}/watchlist` | public | **Owner** | 401 / 403 |
| GET | `/v1/users/{userId}/watchlist/{movieId}` | public | **Owner or Admin** | 401 / 403 |
| PUT | `/v1/users/{userId}/watchlist/{movieId}` | public | **Owner** | 401 / 403 |
| DELETE | `/v1/users/{userId}/watchlist/{movieId}` | public | **Owner** | 401 / 403 |
| POST | `/v1/auth/register` | not built | **Public** | |
| POST | `/v1/auth/login` | not built | **Public** (rate-limited) | 429 |
| POST | `/v1/auth/logout` | not built | **User** | 401 |
| GET | `/v1/auth/me` | not built | **User** | 401 |

Pages: `movies.html` and `movie.html` stay public; the review form and "Add to watchlist" button only show when logged in. The watchlist page and a new `login.html` need a login. Until Build 3, Deven's **"Acting as"** selector (#39) stands in for login: it only picks which `userId` the page sends, and it is removed when tokens arrive.

## 4. Login approach: opaque bearer tokens

Chosen: **random tokens stored hashed in the database**, sent as `Authorization: Bearer <token>`.

**Why not the alternatives**

- **PHP sessions with cookies:** these work for our pages, but the PHP consumer and Postman would have to manage cookies, and cookies need CSRF protection.
- **JWT:** this needs a signing key and extra libraries, and a token can't be revoked before it expires (logout wouldn't really log out).
- **Opaque tokens:** simple with plain PHP and PDO, easy to revoke (delete the row), and the same for the browser, the PHP consumer and Postman.

**Flow**

1. `POST /v1/auth/register` with `{"username","email","password"}`. The server validates the input (username 3–50 characters, a valid email, a password of at least 10 characters), rejects duplicates with 409, stores `password_hash($password, PASSWORD_DEFAULT)`, and returns 201 with the new user (never the hash). New accounts are `role = 'user'`, `level = 1`.
2. `POST /v1/auth/login` with `{"email","password"}`. The server checks the password with `password_verify()`, and rehashes it if `password_needs_rehash()` says so. It then creates `bin2hex(random_bytes(32))`, stores only its **SHA-256 hash** in `api_tokens` with `expires_at = now + 24 h`, and returns `200 {"token": "...", "expiresAt": "...", "user": {...}}`.
3. Every protected request sends `Authorization: Bearer <token>`. `AuthMiddleware` hashes the token and looks it up. If it is found and not expired, the user's `id`, `role` and `level` go on the request as the `user` attribute. Otherwise the request carries on as a guest.
4. Route checks use small helpers: `requireUser()`, `requireRole('curator'|'admin')`, `requireOwner($ownerId)`.
5. `POST /v1/auth/logout` deletes the token row, and expired rows are cleaned up on login.

**Errors** (same JSON shape as today; three new `code` values):

| Situation | Status | `code` | Extra |
|---|---|---|---|
| No token, bad token or expired token on a protected route | 401 | `UNAUTHORIZED` | `WWW-Authenticate: Bearer` header |
| Logged in but not allowed (wrong role, not the owner) | 403 | `FORBIDDEN` | |
| Wrong email or password | 401 | `UNAUTHORIZED` | always the same message, `"Invalid email or password"` (never says which one was wrong) |
| Too many failed logins | 429 | `RATE_LIMITED` | `Retry-After` header |

**Abuse limits:** 5 failed logins for the same email within 15 minutes gives 429 (with `Retry-After`) until the oldest of those failures is 15 minutes old. The limit per IP address is 20 failures in 15 minutes: higher than per email, so several people behind one address (a classroom, localhost during peer testing) aren't all locked out by one person's typos. Once blocked, even the correct password gets 429. A successful login clears that email's failures. Failures are counted in a `login_attempts` table (email, IP and time only, never the password).

**Token storage in the pages:** the JS keeps the token in `sessionStorage`, so it is gone when the tab closes. This is safe because the API never sets a cookie (so there is no CSRF risk) and the pages already escape all output (so there is no XSS to steal it).

**Logging:** `Authorization` headers, passwords and tokens are never logged. The request log keeps logging the method, path, status and time only, plus the user id once authentication exists.

## 5. Database changes (migration 003, Build 3)

```sql
ALTER TABLE users
    ADD COLUMN role VARCHAR(10) NOT NULL DEFAULT 'user',
    ADD UNIQUE KEY uq_users_email (email),
    ADD UNIQUE KEY uq_users_username (username);

ALTER TABLE reviews
    ADD UNIQUE KEY uq_reviews_user_movie (user_id, movie_id);

CREATE TABLE api_tokens (
    token_hash CHAR(64) PRIMARY KEY,          -- SHA-256 of the token; the token itself is never stored
    user_id    INT NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
);

CREATE TABLE login_attempts (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    email        VARCHAR(255) NOT NULL,
    ip           VARCHAR(45)  NOT NULL,
    attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX (email, attempted_at),
    INDEX (ip, attempted_at)
);
```

The seed data replaces the `'placeholder'` password hashes with real `password_hash()` values for the demo accounts and adds an admin. The demo passwords go in the README, never in production.

## 6. Build 3 work list

| # | Task | Owner |
|---|---|---|
| 1 | Migration 003 and reseed (section 5) | Deven |
| 2 | `POST /v1/auth/register`, `login`, `logout`, `GET /v1/auth/me` | James |
| 3 | `AuthMiddleware` plus `requireUser` / `requireRole` / `requireOwner`; 401/403 in `ApiException` and `ErrorHandler` | James |
| 4 | Apply the access column of section 3 to every route; reviews take the owner from the token | James |
| 5 | Login and logout on the pages, token in `sessionStorage`, hide forms for guests, remove "Acting as" | Deven |
| 6 | Login rate limit (`login_attempts`) | James |
| 7 | Tests: every row of section 3 as guest, as the wrong user, as the owner and as an admin; add them to `bin/consumer.php` and Postman | Both |
| 8 | Update the OpenAPI doc: switch the `x-build3-access` notes to real `security: [bearerAuth]` requirements | James |

## 7. Safe logging (Build 3)

| What | Logged? | How |
|---|---|---|
| Tokens, the `Authorization` header | never | `AuthMiddleware` logs only `user=<id>` or the reason (no token, invalid token, malformed header) |
| Passwords, request bodies | never | bodies are never logged; `zend.exception_ignore_args=1` keeps arguments out of stack traces |
| Email of a failed login | never | `AUTH login failed user=<id>` or `(unknown account)` |
| TMDB key | never | removed from TMDB error details, then hidden again by the Logger |
| 401 / 403 / 429 messages | code only | e.g. `401 GET /v1/auth/me UNAUTHORIZED`, plus one `AUTH 401 ...` line |

`src/Logging/Logger.php` is the safety net: before writing, it replaces anything that looks like a bearer
token, a 64-character token, `api_key=...` or a password in a query string or JSON body.

Production settings in `public/index.php`: `display_errors=0`, `zend.exception_ignore_args=1`, and Slim's
`addErrorMiddleware(false, false, false)`. Clients only ever get the standard error body with a `requestId`.

**Check:** `tests/log_check.php` (README, "Safe-logging check"), run after the consumer, Newman and the
contract check. The result is in `docs/evidence/log_check.txt`.
