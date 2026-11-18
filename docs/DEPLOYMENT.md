# Deployment readiness (issue #88)

## 1. Decision for Build 3

CineCritique is **not published on a public host** for Build 3. It is demonstrated and QA-tested on our own machines (PHP built-in server, and Apache for the production-like checks below). Instead of a deployment we did the part that makes one safe and repeatable:

- the production settings are listed in section 2 and **checked by a script**: `php bin/deploy-check.php`
- the Apache routing is written (`public/.htaccess`, and `.htaccess` for hosts that cannot change the DocumentRoot) and was tested on a real Apache
- section 4 is the step-by-step for putting it on a host, and section 5 is the smoke test to run afterwards

## 2. Production checklist

| Item | How it is handled | Checked by `deploy-check.php` |
|---|---|---|
| `display_errors` off | `public/index.php` sets `display_errors=0` and hides stack-trace arguments, whatever `php.ini` says. Clients only get the standard JSON error with a `requestId`. | settings: "display_errors off" |
| Real CORS origins | `CORS_ALLOWED_ORIGINS` in `config.local.php` (or the environment variable): the exact https origin(s) of the client, never `*` | settings: FAIL on `*` or a plain `http://` origin, WARN while a localhost origin is listed or the list is empty. Smoke: an unlisted origin gets no `Access-Control-Allow-Origin` |
| HTTPS | at the web server: certificate, then uncomment the redirect and HSTS lines in `public/.htaccess` | smoke: FAIL on http for a non-local host; plain http must redirect to https; HSTS header |
| Strong DB password, own DB user | a long password and a user with rights on `cinecritique` only (not `root`) | settings: FAIL on empty / default / same-as-user, WARN under 12 characters or user `root` |
| Token expiry | `TOKEN_LIFETIME_HOURS` (default 24, the API accepts 1 to 720) | settings: PASS up to 24, WARN up to 168, FAIL above |
| Apache routes to `public/index.php` | `public/.htaccess` (DocumentRoot = `public/`) or the root `.htaccess` | smoke: routes answer, and `/Database/config.local.php`, `/vendor`, `/logs/app.log`, `/.git`, `/src` ... cannot be downloaded |
| Bearer tokens reach PHP | the `RewriteRule ... E=HTTP_AUTHORIZATION` line in `public/.htaccess` (Apache drops the header otherwise: every protected request would be 401) | smoke with `--login`: a token is accepted |
| No demo passwords | the demo accounts' passwords are published in the README | settings: FAIL if any account still has one |
| Secrets stay out of git and logs | `config.local.php` is git-ignored; `Logger` redacts tokens and passwords (`tests/log_check.php`) | settings: not committed, `logs/` writable and outside `public/` |
| Server tells strangers little | `expose_php = Off`, `ServerTokens Prod` | smoke: WARN if `X-Powered-By` or an Apache version is shown |

## 3. The check script

```
php bin/deploy-check.php                       the settings of Database/config.local.php (add --local on a development machine)
php bin/deploy-check.php --config=PATH         the settings of another config file (e.g. a copy of the server's)
php bin/deploy-check.php --url=https://HOST --login=EMAIL:PASSWORD     smoke tests against a running site
```

Every line is `PASS`, `WARN` (works, fix before real users) or `FAIL` (not ready). The exit code is 1 if anything failed. It only reads: GET and OPTIONS requests, one login that it logs out of again, and a read-only run of `tests/qa_baseline.php`.

## 4. Putting it on an Apache host

1. **Requirements:** PHP 8.1+ with `pdo_mysql`, `curl`, `dom`, `mbstring`; MariaDB 10.5+ (InnoDB); Apache with `mod_rewrite` and `mod_headers`.
2. **Upload** the project (or `git clone`, then `git checkout build-3`), then `composer install --no-dev --optimize-autoloader`.
3. **DocumentRoot = `public/`.** Example virtual host:
   ```apache
   <VirtualHost *:80>
       ServerName cinecritique.example
       DocumentRoot /var/www/cinecritique/public
       <Directory /var/www/cinecritique/public>
           AllowOverride All
           Require all granted
       </Directory>
   </VirtualHost>
   ```
   Hosting that fixes the DocumentRoot to the project folder? Then the root `.htaccess` sends everything into `public/`.
4. **Database:** create an empty database and a dedicated user; load `Database/schema.sql`. Do **not** run `bin/db-reset.php` or load `seed.sql` on a real site: they delete data and create the demo accounts. Create your own admin by registering through the API, then `UPDATE users SET role = 'admin' WHERE email = '...';`.
5. **Settings:** `cp Database/config.example.php Database/config.local.php` and fill in the database user and password, `CORS_ALLOWED_ORIGINS=https://your-client`, `TOKEN_LIFETIME_HOURS`, and `TMDB_API_KEY`. `logs/` must be writable by the web server.
6. **php.ini / Apache:** `expose_php = Off`; `ServerTokens Prod` and `ServerSignature Off`.
7. **HTTPS:** get a certificate (Let's Encrypt `certbot --apache`, or the host's panel), then uncomment the three redirect lines and the HSTS line in `public/.htaccess`.
8. **Validate:** section 5.

## 5. Validate after deploying

```
php bin/deploy-check.php --config=Database/config.local.php
php bin/deploy-check.php --url=https://HOST --login=EMAIL:PASSWORD
```

Both must end without `FAIL`. Do not run `bin/consumer.php`, Newman or the other write tests against a real site: they add and delete data. Run them on a copy (a staging virtual host with its own database): `php bin/consumer.php --base=https://staging`, `newman run docs/CineCritique.postman_collection.json --env-var baseUrl=https://staging`.

## 6. What was tested here

Tested on Apache 2.4.58 with PHP 8.3 (CGI), on a development machine, with these results from `deploy-check.php`:

| Setup | Result |
|---|---|
| DocumentRoot = `public/`, `public/.htaccess` | smoke tests pass, bearer token accepted, 12 sensitive paths blocked, directory listing off |
| DocumentRoot = project root, root `.htaccess` | same results |
| DocumentRoot = project root, **no** root `.htaccess` (misconfiguration) | **FAIL**: `Database/config.local.php`, `.git`, `vendor`, `logs/app.log` ... readable; API routes 404 |
| `public/.htaccess` without the `Authorization` line (misconfiguration) | **FAIL**: login works, token rejected (401) |
| `http://` on a non-local host name | **FAIL**: tokens would travel in clear text |
| HTTPS redirect lines uncommented | plain http answers 301 to https; a request marked `X-Forwarded-Proto: https` passes; HSTS header sent |
| A production-like config (strong password, own DB user, https origin, 12 hours) | settings: 17 PASS, 0 FAIL |

**Not tested here:** a real TLS certificate (the redirect and HSTS were tested without TLS), `mod_php` or PHP-FPM (the routing and header rules do not depend on how PHP runs, but `Header unset X-Powered-By` cannot hide a header added through CGI; `expose_php = Off` is the reliable way), and a public host. The script reports anything it finds wrong on the real host in section 5.
