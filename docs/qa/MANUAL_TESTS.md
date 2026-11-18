# Manual tests (UI-01 to UI-04)

These four are done by a person, with a screenshot each. Everything else in `docs/QA_PLAN.md` is run by `php bin/qa-run.php`.

Before you start: `php bin/db-reset.php`, then `composer start` (terminal 1) and `composer client` (terminal 2).
Demo accounts: `rita@example.com`, `pat@example.com`, `sam@example.com` (password = the part before `@`, then `-demo-2026`).

| ID | Steps | Pass when | Screenshot to save |
|---|---|---|---|
| UI-01 | Open http://localhost:8080/ as a guest. Browse the list, open a movie. | List and movie page load; the review form and "Add to watchlist" are hidden. | `UI-01.png` |
| UI-02 | Log in as Pat. Write a review on a movie, add it to the watchlist, change its status, log out. | Every step works; after logout the form is hidden again. | `UI-02.png` (after the review is saved) |
| UI-03 | Open http://localhost:5500/ (dashboard), log in as Sam, try Edit and Delete on Pat's review. | A clear `403 FORBIDDEN` message; Pat's review is unchanged. | `UI-03.png` |
| UI-04 | Dashboard, log in as Rita (curator). Add a movie, edit it. In DevTools > Network, find the `OPTIONS` call. | Add and edit work; the preflight returns 204. | `UI-04.png` (Network tab visible) |

## Recording the results

1. Put the screenshots in `docs/qa/<run folder>/screenshots/manual/`.
2. Copy `docs/qa/manual_results.template.csv` to `<run folder>/manual_results.csv` and fill `result` (`PASS` or `FAIL`), `date`, `tester`, `defect` (issue link if it failed) and a short `note`.
3. Rebuild the report: `php bin/qa-run.php --report-only docs/qa/<run folder>`.

A failed manual test becomes a GitHub issue with the `bug` label, titled `UI-0x: ...` (QA plan, section 6).
