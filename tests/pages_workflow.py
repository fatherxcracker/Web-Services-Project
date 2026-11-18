"""Browser workflow check (issue #83): the web pages and the client dashboard do an allowed and a denied workflow.

bin/consumer.php (section 8) does this for a PHP client. This script does it for the JavaScript clients, in a real
browser (Chromium), the way a person would click through it:

  1. Public pages (port 8080)   allowed: guest, wrong password (401), log in, composite details,
                                write a review, add to the watchlist, see it on the watchlist page, log out
                                handled:  a second review (409), the movie already on the watchlist (409), a dead
                                session token (401 -> back to the login page), six wrong logins (429)
  2. Client dashboard (port 5500, another origin, so CORS is part of the test)
                                a guest saves a review (401), sam logs in, tries to edit and delete pat's review (403),
                                writes his own review (201), writes it again (409), logs out
  3. TMDB unavailable           a second API server whose TMDB address is dead: the movie page still shows our movie
                                and reviews, plus "TMDB details unavailable"

Setup, once (inside the .venv from the README):
    pip install -r tests/requirements-browser.txt
    playwright install chromium

Run (the API and the dashboard must be running, with fresh data):
    php bin/db-reset.php
    composer start                      (terminal 1: http://localhost:8080)
    composer client                     (terminal 2: http://localhost:5500)
    python tests/pages_workflow.py      (terminal 3)

Options: --api URL  --client URL  --headed (watch the browser)  --slow MS (pause between actions)
         --screenshots DIR (save a PNG of every important moment, e.g. docs/evidence/pages_workflow)

It creates one test movie and removes it again (its review and watchlist entry go with it).
Exit code 0 = every check passed, 1 = a check failed, 2 = something it needs is not running.
"""
import argparse
import os
import re
import shutil
import subprocess
import sys
import time
import uuid

import requests
from playwright.sync_api import TimeoutError as PlaywrightTimeout
from playwright.sync_api import sync_playwright

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))

ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
ap.add_argument("--api", default="http://localhost:8080")
ap.add_argument("--client", default="http://localhost:5500")
ap.add_argument("--headed", action="store_true")
ap.add_argument("--slow", type=int, default=0)
ap.add_argument("--screenshots", default=None)
ap.add_argument("--tmdb-down-port", type=int, default=8092)
args = ap.parse_args()
API = args.api.rstrip("/")
CLIENT = args.client.rstrip("/")

passed = failed = 0


def check(ok, what):
    global passed, failed
    if ok:
        passed += 1
    else:
        failed += 1
    print(("  [PASS] " if ok else "  [FAIL] ") + what)
    return ok


def need(cond, message):
    if not cond:
        print(message, file=sys.stderr)
        sys.exit(2)


def api(method, path, token=None, **kw):
    headers = {"Accept": "application/json"}
    if token:
        headers["Authorization"] = "Bearer " + token
    return requests.request(method, API + path, headers=headers, timeout=15, **kw)


def api_login(name):
    r = api("POST", "/v1/auth/login", json={"email": f"{name}@example.com", "password": f"{name}-demo-2026"})
    need(r.status_code == 200, f"Could not log in as {name}@example.com ({r.status_code}). Reset the data: php bin/db-reset.php")
    return r.json()["token"]


def text(page, selector):
    return page.inner_text(selector).replace("\n", " ").strip()


def shot(page, name):
    if args.screenshots:
        os.makedirs(args.screenshots, exist_ok=True)
        page.screenshot(path=os.path.join(args.screenshots, name + ".png"), full_page=True)


def login_through_form(page, base, email, password, next_page=None):
    """The login page of the public site. Returns the HTTP status of the login request."""
    url = f"{base}/login.html" + (f"?next={next_page}" if next_page else "")
    page.goto(url, wait_until="domcontentloaded")
    page.fill("#login-email", email)
    page.fill("#login-password", password)
    with page.expect_response(lambda r: r.url.endswith("/v1/auth/login") and r.request.method == "POST") as info:
        page.click("#login-form button[type=submit]")
    return info.value.status


# ---------------------------------------------------------------------------------------
# setup: is everything running, and a movie to work on
# ---------------------------------------------------------------------------------------
print(f"CineCritique pages workflow -> pages {API}, dashboard {CLIENT}")
try:
    need(requests.get(API + "/v1/movies?limit=1", timeout=5).status_code == 200,
         f"The API at {API} answered, but not with 200. Is the database running and seeded?")
except requests.RequestException:
    need(False, f"The API is not running at {API}. Start it with: composer start")
try:
    requests.get(CLIENT + "/", timeout=5)
except requests.RequestException:
    need(False, f"The dashboard is not running at {CLIENT}. Start it with: composer client")

rita = api_login("rita")
admin = api_login("admin")
r = api("POST", "/v1/movies", rita, json={"title": "Pages Workflow Movie", "type": "movie", "releaseYear": 2024})
need(r.status_code == 201, f"Could not create the test movie ({r.status_code})")
MOVIE = r.json()["id"]
MOVIE_PAGE = f"movie.html?id={MOVIE}"
ghost = f"ghost-{uuid.uuid4().hex[:8]}@example.com"
ghost2 = f"ghost-{uuid.uuid4().hex[:8]}@example.com"
down = None

try:
    with sync_playwright() as pw:
        browser = pw.chromium.launch(headless=not args.headed, slow_mo=args.slow)
        context = browser.new_context(viewport={"width": 1100, "height": 900})
        context.set_default_timeout(8000)
        js_errors = []

        def new_page():
            p = context.new_page()
            p.on("pageerror", lambda e: js_errors.append(str(e)))
            return p

        # ===================================================================================
        print("\n== 1. public pages: the allowed workflow, as pat ==")
        # ===================================================================================
        page = new_page()

        page.goto(f"{API}/{MOVIE_PAGE}", wait_until="domcontentloaded")
        page.wait_for_selector("#reviews-panel")
        check("Log in" in text(page, "#auth-nav"), "a guest sees a Log in link in the navbar")
        check(page.locator("#rv-form").count() == 0 and "Log in" in text(page, "#reviews-panel"), "a guest sees no review form, only a Log in link")
        check(page.locator("#wl-add-button").count() == 0, "a guest has no Add to watchlist button")

        page.goto(f"{API}/watchlist.html", wait_until="domcontentloaded")
        page.wait_for_url("**/login.html*")
        check("Log in to see your watchlist" in text(page, "#login-message"), "a guest on the watchlist page is sent to the login page with a message")

        status = login_through_form(page, API, ghost, "wrong-password")
        page.wait_for_selector("#login-message .alert-danger")
        check(status == 401 and "401" in text(page, "#login-message") and "Invalid email or password" in text(page, "#login-message"),
              "wrong password -> 401 \"Invalid email or password\" shown on the login page")
        shot(page, "1a_login_401")

        status = login_through_form(page, API, "pat@example.com", "pat-demo-2026", next_page=MOVIE_PAGE.replace("?", "%3F"))
        page.wait_for_url(f"**/{MOVIE_PAGE}")
        page.wait_for_selector("#auth-nav b")
        check(status == 200 and "popcornpat" in text(page, "#auth-nav"), "log in as pat -> back on the movie page, navbar says \"Logged in as popcornpat\"")
        pat_token = page.evaluate("JSON.parse(sessionStorage.getItem('cc.session')).token")

        page.wait_for_selector("#rv-form")
        title_text = text(page, "#result .card-title")
        tmdb_text = text(page, "#result .card-body")
        check("Pages Workflow Movie" in title_text, "the composite endpoint shows our movie")
        check("TMDB" in tmdb_text, "the TMDB line is there: " + ("TMDB details unavailable (handled)" if "TMDB details unavailable" in tmdb_text else "TMDB answered"))

        page.fill("#rv-rating", "8")
        page.fill("#rv-body", "Great workflow, would test again.")
        page.click("#rv-form button[type=submit]")
        page.wait_for_selector("#rv-form-message .alert-success")
        check("Review added" in text(page, "#rv-form-message") and page.locator("#rv-list li").count() == 1, "write a review -> \"Review added.\", 1 review in the list")
        shot(page, "1b_review_added")

        page.fill("#rv-rating", "9")
        page.fill("#rv-body", "A second review of the same movie.")
        page.click("#rv-form button[type=submit]")
        page.wait_for_selector("#rv-form-message .alert-danger")
        check("409" in text(page, "#rv-form-message") and page.locator("#rv-list li").count() == 1, "a second review -> 409 shown, still 1 review")
        shot(page, "1c_review_409")

        page.click("#wl-add-button")
        page.wait_for_selector("#wl-add-message .alert-success")
        check("Added to your watchlist" in text(page, "#wl-add-message"), "add to my watchlist -> success message")
        page.click("#wl-add-button")
        page.wait_for_selector("#wl-add-message .alert-warning")
        check("Already on your watchlist" in text(page, "#wl-add-message"), "add it again -> 409 shown as \"Already on your watchlist\"")
        shot(page, "1d_watchlist_409")

        page.goto(f"{API}/watchlist.html", wait_until="domcontentloaded")
        page.wait_for_selector("#wl-table tbody tr")
        check("Pages Workflow Movie" in text(page, "#wl-table"), "the watchlist page lists the movie")

        page.click("#logout-button")
        page.wait_for_selector("#auth-nav a")
        check("Log in" in text(page, "#auth-nav") and page.evaluate("sessionStorage.getItem('cc.session')") is None, "log out -> navbar back to Log in, session forgotten")
        check(api("GET", "/v1/auth/me", pat_token).status_code == 401, "the old token is dead on the API (401)")

        # ===================================================================================
        print("\n== 1b. public pages: the denied and failing cases ==")
        # ===================================================================================
        page.goto(f"{API}/login.html", wait_until="domcontentloaded")
        page.evaluate("sessionStorage.setItem('cc.session', JSON.stringify({token: 'expired-or-fake', expiresAt: 'x', user: {id: 2, username: 'popcornpat', role: 'user', level: 1}}))")
        page.goto(f"{API}/watchlist.html", wait_until="domcontentloaded")
        page.wait_for_url("**/login.html*")
        check("session expired" in text(page, "#login-message").lower() and page.evaluate("sessionStorage.getItem('cc.session')") is None,
              "a dead token (401 from the API) -> session dropped, login page says \"Your session expired\"")
        shot(page, "1e_session_expired_401")

        statuses = []
        page.goto(f"{API}/login.html", wait_until="domcontentloaded")
        for _ in range(6):
            page.fill("#login-email", ghost2)
            page.fill("#login-password", "wrong-password")
            with page.expect_response(lambda r: r.url.endswith("/v1/auth/login") and r.request.method == "POST") as info:
                page.click("#login-form button[type=submit]")
            statuses.append(info.value.status)
            page.wait_for_function("!document.querySelector('#login-form button[type=submit]').disabled")
        check(statuses == [401] * 5 + [429], "six wrong logins -> " + " ".join(map(str, statuses)))
        check("Too many failed attempts" in text(page, "#login-message"), "the 429 is explained on the page: \"" + text(page, "#login-message")[:70] + "\"")
        shot(page, "1f_login_429")

        # ===================================================================================
        print("\n== 2. client dashboard (another origin): 401, 403 and 409 ==")
        # ===================================================================================
        r = api("GET", f"/v1/movies/{MOVIE}/reviews")
        # pat's review was deleted with nothing: it is still there (we only logged out). Find its id.
        pat_review = r.json()["data"][0]["id"]
        dash = new_page()
        dash.goto(CLIENT + "/", wait_until="domcontentloaded")
        dash.wait_for_selector("#rv-movie option", state="attached")
        dash.select_option("#rv-movie", str(MOVIE))
        dash.wait_for_selector(f"[data-rv-edit='{pat_review}']")
        check("Not logged in (guest)" in text(dash, "#auth-box"), "the dashboard starts as a guest")

        dash.fill("#rv-rating", "7")
        dash.fill("#rv-body", "A guest tries to save a review")
        dash.click("#rv-form button[type=submit]")
        dash.wait_for_selector("#rv-form-status .alert-danger")
        check("401" in text(dash, "#rv-form-status") and "UNAUTHORIZED" in text(dash, "#rv-form-status"), "a guest saving a review -> 401 UNAUTHORIZED shown (cross-origin, so CORS works)")
        shot(dash, "2a_dashboard_guest_401")

        dash.fill("#login-email", "sam@example.com")
        dash.fill("#login-password", "sam-demo-2026")
        dash.click("#login-form button[type=submit]")
        dash.wait_for_selector("#logout-button")
        check("sam" in text(dash, "#auth-box").lower(), "log in as sam on the dashboard -> \"Logged in as ...\"")

        dash.click(f"[data-rv-edit='{pat_review}']")
        dash.fill("#rv-body", "Sam rewrites pat's review")
        dash.click("#rv-form button[type=submit]")
        dash.wait_for_selector("#rv-form-status .alert-danger")
        check("403" in text(dash, "#rv-form-status") and "FORBIDDEN" in text(dash, "#rv-form-status"), "sam edits pat's review -> 403 FORBIDDEN shown")
        shot(dash, "2b_dashboard_edit_403")

        dash.click(f"[data-rv-delete='{pat_review}']")          # first click arms the button ("Confirm?")
        dash.click(f"[data-rv-delete='{pat_review}']")
        dash.wait_for_selector("#rv-list-status .alert-danger")
        check("403" in text(dash, "#rv-list-status"), "sam deletes pat's review -> 403 shown")
        shot(dash, "2c_dashboard_delete_403")
        check(api("GET", f"/v1/reviews/{pat_review}").json().get("body") == "Great workflow, would test again.", "pat's review is unchanged in the API")

        dash.click("#rv-cancel-edit")
        dash.fill("#rv-rating", "6")
        dash.fill("#rv-body", "Sam's own review")
        dash.click("#rv-form button[type=submit]")
        dash.wait_for_selector("#rv-form-status .alert-success")
        check("Created review" in text(dash, "#rv-form-status"), "sam writes his own review -> \"Created review #...\" (201)")
        dash.fill("#rv-rating", "5")
        dash.fill("#rv-body", "Sam again")
        dash.click("#rv-form button[type=submit]")
        dash.wait_for_selector("#rv-form-status .alert-danger")
        check("409" in text(dash, "#rv-form-status") and "CONFLICT" in text(dash, "#rv-form-status"), "sam's second review -> 409 CONFLICT shown")
        shot(dash, "2d_dashboard_review_409")

        dash.click("#logout-button")
        dash.wait_for_selector("#login-form")
        check("Not logged in (guest)" in text(dash, "#auth-box"), "log out on the dashboard -> guest again")

        # ===================================================================================
        print("\n== 3. TMDB unavailable: the pages still work ==")
        # ===================================================================================
        php = shutil.which("php")
        need(php is not None, "php is not on the PATH (needed to start a second API with a dead TMDB address)")
        env = dict(os.environ, TMDB_BASE_URL="http://127.0.0.1:9")      # nothing listens on port 9
        null = subprocess.DEVNULL
        down = subprocess.Popen([php, "-S", f"127.0.0.1:{args.tmdb_down_port}", "-t", os.path.join(ROOT, "public")],
                                cwd=ROOT, env=env, stdout=null, stderr=null)
        dead_api = f"http://127.0.0.1:{args.tmdb_down_port}"
        for _ in range(50):
            try:
                requests.get(dead_api + "/v1/movies?limit=1", timeout=1)
                break
            except requests.RequestException:
                time.sleep(0.1)
        d = requests.get(dead_api + "/v1/movies/1/details", timeout=15).json()
        check(d.get("tmdb", {}).get("status") == "unavailable", f"the API with a dead TMDB answers tmdb.status=unavailable ({d.get('tmdb', {}).get('reason')})")

        tpage = new_page()
        tpage.goto(f"{dead_api}/movie.html?id=1", wait_until="domcontentloaded")
        tpage.wait_for_selector("#reviews-panel")
        body = text(tpage, "#result .card-body")
        check("TMDB details unavailable" in body, "the page says \"TMDB details unavailable: ...\" instead of failing")
        check(tpage.locator("#result .card-title").count() == 1 and tpage.locator("#rv-list li").count() >= 1, "our movie and its reviews are still shown")
        shot(tpage, "3_tmdb_unavailable")

        check(not js_errors, "no JavaScript errors in any page" + (f" ({js_errors[:2]})" if js_errors else ""))
        browser.close()
except PlaywrightTimeout as e:
    failed += 1
    print(f"\n  [FAIL] a page did not behave as expected (timed out waiting): {" / ".join(l.strip() for l in str(e).splitlines()[:4])}")
    if not args.headed:
        print("         Run with --headed to watch it.")
finally:
    if down is not None:
        down.terminate()
    r = api("DELETE", f"/v1/movies/{MOVIE}", admin)
    print(f"\n  cleanup: admin DELETE /v1/movies/{MOVIE} -> {r.status_code}")

print(f"\n{passed} passed, {failed} failed")
sys.exit(0 if failed == 0 else 1)
