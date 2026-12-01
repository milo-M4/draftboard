# Test evidence

All tests were run locally against the real app — PHP 8.3 built-in server
(`php -S`) serving this exact codebase, exercised over HTTP with a
cookie-aware client (the way a browser drives it), plus direct SQLite
reads where the point was to verify what the database retained.
Environment: PHP 8.3.6 (cli + pdo_sqlite + curl installed for the test),
SQLite via PDO, 2026-11-29.

## Main user walkthrough — 41/41 checks passed

Setup & auth:
- First visit (no config) shows the setup screen; mismatched passwords
  rejected; successful setup creates the password, logs in, lands on the
  Boards home.
- Fresh install seeds exactly one board — *Sample: The Lighthouse
  Keeper's Daughter* — with 11 cards.
- Logout → boards URL shows the login screen; wrong password rejected
  with "Wrong password."; correct password logs in.
- API calls are blocked when logged out.

Board & cards:
- Opening a board renders the tree and writes an **"Opened app"**
  snapshot (the seed's "Board created" snapshot also present).
- Create two cards under the root via the API: they appear in order.
- Edit a card's body (with non-ASCII text): persists exactly.
- Move a card up: sibling order swaps and persists.
- Snapshots **"Before add: …"**, **"Before edit: …"**, **"Before move: …"**
  were each written *before* their mutation.

Delete & restore (the critical test):
- Exported the board JSON; deleted a card; a **"Before delete: …"**
  snapshot was written; restored it from the Backups view.
- Exported again: the card list is **byte-identical** to the pre-delete
  export (same ids, parents, order, titles, bodies — nothing else moved).
- The restore itself first wrote a **"Before restore"** snapshot.

Exports:
- Markdown export starts with the board name as H1 and contains the
  nested tree headings (acts, chapters).
- JSON export matches the documented shape (`version`, `board`,
  `exported`, flat `cards` with `parent_id` / `sort_order`).

Multi-board:
- Created a second board; added a card to it. The card does **not**
  appear in board 1's export; board 2's export contains only its own
  cards. Snapshot counts are independent per board.
- Renamed board 2: new name shows on the Boards home.
- **Soft delete**: after deleting board 2 it no longer appears on the
  Boards home, and direct SQLite reads confirm `deleted_at` is set while
  its 2 cards and all its snapshots remain in the database, the newest
  snapshot labeled **"Final snapshot before board deletion"**.
- Wipe + import round-trip: exported board 1's JSON, soft-deleted
  board 1, then imported the JSON — a **new** board was created (new id,
  exported name kept), and its tree signature (depth, order, title, body
  for every card) matches the exported file exactly.

Snapshot retention:
- Wrote 211 snapshots to one board via the app's own snapshot function;
  exactly **200** remain (the documented cap).

Subdirectory hosting:
- Served the app as `/board/` under a different document root. Login
  page, stylesheet, password login (302 → Boards home), boards list, and
  board view all work under the subpath — all links/assets are relative.

Server log scanned after the runs: no PHP warnings, fatals, or
deprecations from the app.

## Google sign-in — what is and isn't verified

Verified locally (no real Google credentials exist in this environment):

- **Unconfigured (default):** the login page contains no Google button,
  and the `google_login` route returns 404. No external calls are made.
- **Configured with dummy credentials** (dummy client ID/secret +
  allowlist injected into `data/config.php`, password hash preserved):
  - Login page shows "Sign in with Google" **and** keeps the password form.
  - `google_login` issues a 302 to `accounts.google.com/o/oauth2/v2/auth`
    with the configured client_id, `response_type=code`,
    `scope=openid email profile`, a random `state`, and a `redirect_uri`
    derived from the request — verified at the domain root
    (`…/index.php?page=google_callback`) **and** under a subdirectory
    (`…/board/index.php?page=google_callback`).
  - Callback with a wrong `state` is rejected ("state did not match")
    and does **not** create a session.
  - Callback with the right `state` but a fake code fails gracefully
    with a "Google sign-in failed" page (token exchange rejected) and
    does **not** create a session.
  - Callback with `error=access_denied` shows the cancelled message.
  - Password login still works with Google configured.
- **Decision logic (stubbed claims, no network):** the exact functions
  the callback uses were unit-tested with fabricated claim sets —
  allowlisted email (incl. case-insensitive match and a second
  allowlisted address) → `ok`; verified-but-unlisted email →
  `not_authorized`; wrong audience, wrong issuer, expired token,
  `email_verified=false`, missing email, and null claims (tokeninfo
  rejection) → `invalid`. 10/10 passed.

**Not verified — can only be verified at deployment with real
credentials:** a complete live Google round-trip (real consent screen →
real ID token → allowlisted session, and the "Not authorized" page for a
real non-allowlisted Google account). No successful Google login is
claimed by these tests. The token verification path uses Google's
tokeninfo endpoint plus in-app audience/issuer/expiry checks; the
exchange and verification code paths were exercised only up to Google's
rejection of the dummy credentials/fake code.

## Test-harness notes (failures found & fixed during testing)

- A first version of the *test script* (not the app) mis-extracted the
  board page's embedded JSON and crashed; fixed to parse it properly.
- A first configured-state Google run was polluted by the test script
  re-running the unconfigured checks and by it following the Google
  redirect off-box with no timeout; the script was fixed (state-gated
  checks, no-redirect client for the authorize step, 20s timeouts) and
  the suite then passed 14/14.
- The app code itself needed no fixes during the walkthroughs above.

## Not covered

- No real browser was used; the board view's JavaScript (column
  rendering, in-place editor) was verified by the API contract it
  consumes and by the server-rendered pages, not by clicking in a GUI.
- Apache/LiteSpeed `.htaccess` behaviour was not testable under the PHP
  built-in server (it ignores `.htaccess`); the protection files ship
  with the app and the README tells installers to verify
  `data/config.php` is not served. Under the built-in server the config
  file executes harmlessly (it returns an array and prints nothing) if
  requested directly.

## Fix — editor clicks navigating away (2026-11-30)
- Report (Charlie, iPhone Safari): while editing a card, tapping into the body
  field bounced him into the card's child column; the editor was destroyed.
- Cause: the card's selection click handler is registered on the card element
  before the editor's stopPropagation listener; listeners on the same element
  run in registration order, and stopPropagation does not stop same-element
  listeners — so a click in the body field still selected/navigated.
- Fix (assets/app.js): the selection handler now returns early while the card
  carries the 'editing' class, and the title/body fields stop their own click
  propagation.
- Evidence: jsdom click simulation, 7/7 checks — initial render, root click
  opens child column, Edit opens the editor, body click keeps the editor open
  with no navigation, title click likewise, Save closes the editor.
