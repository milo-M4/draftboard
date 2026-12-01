# DraftBoard

A card-tree outline & drafting board for writers — Gingko-style columns of
cards you can edit, rearrange, and annotate, with automatic backups of
everything. Built to be hosted anywhere: **PHP 8 + SQLite, zero external
dependencies, no build step, no framework.**

DraftBoard is multi-board: one install holds as many boards as you like
(a novel, a nonfiction book, a course — each its own tree), and every
board is backed up, exported, and imported independently.

## Features

- **Card tree in columns** — column 1 is the top level; selecting a card
  shows its children in the next column, and so on. Works on phone screens
  (columns scroll horizontally, cards are touch-friendly).
- **Cards have a title and a body**, both editable in place. Edits save
  server-side (SQLite) — phone and desktop always see the same board.
- **Add** a card under any card, **move** cards up/down among siblings,
  **delete** with a two-step confirmation.
- **Automatic backups** — a full snapshot of the board is saved when the
  board is opened and immediately *before* every create / edit / move /
  delete. The most recent **200** snapshots per board are kept.
- **Restore** — the Backups view lists snapshots newest-first with their
  timestamp and trigger ("Opened app", "Before edit: …", "Before delete: …").
  Restoring a snapshot first backs up the current state ("Before restore"),
  so a restore can itself be undone. There's also **Back up now** and
  **Download a copy** (Markdown or JSON).
- **Boards home** — lists all boards with card counts and last-modified
  times. Create, rename, open, switch (a switcher sits at the top of every
  board), and delete boards. Deleting a board is a **soft delete**: a final
  full snapshot is written, the board leaves the list, and its cards and
  snapshots stay in the database, recoverable later.
- **Export / Import** — per board, as Markdown (readable) or JSON
  (machine-readable, format below). Importing a JSON file **creates a new
  board** — it never overwrites — which is also how you migrate a board
  between installs.
- **Single-user login** — one password, set on first visit. Optional
  **Google sign-in** can be enabled by configuration (below); password
  login always remains available.
- **Sample content** — a fresh install seeds one generic sample board,
  *Sample: The Lighthouse Keeper's Daughter* (invented), so you can see
  how a board is organised. Delete it whenever.

## Requirements

- PHP 8.0+ with `pdo_sqlite` (standard on shared hosting).
- For the optional Google sign-in only: the PHP `curl` extension.
- A web server — Apache/LiteSpeed (which honour the included `.htaccess`
  files that protect `data/` and `lib/`), or anything that can run PHP.
  If your server does **not** honour `.htaccess`, protect the `data/`
  directory with your server's equivalent, or move it outside the web
  root and adjust the paths in `lib/db.php` / `lib/auth.php`.

## Install (shared hosting)

1. Download/clone this repository.
2. Upload the whole folder to your hosting — either a subdomain root
   (e.g. `board.example.com`) or a subdirectory (e.g.
   `example.com/board`). No build step.
3. Make sure the `data/` directory is writable by PHP (it usually is;
   `chmod 775 data` if your host needs it). The SQLite database and the
   config file are created there automatically.
4. Visit the site. The first visit shows a **setup screen**: choose the
   password for the install (minimum 8 characters). You're in.
5. Sanity-check the privacy guard: visit `your-site/data/config.php` —
   you should get a blank page or a 403, never the file's contents.

That's it. To back up the whole install, copy the `data/` folder.

## Google sign-in (optional)

Password login is the default and needs nothing external. To *also* offer
"Sign in with Google":

1. Go to the [Google Cloud Console](https://console.cloud.google.com/) and
   create (or pick) a project.
2. **APIs & Services → OAuth consent screen**: choose External, fill in the
   app name and your email, save. (While the app is in "Testing" mode, add
   your Google account under Test users.)
3. **APIs & Services → Credentials → Create credentials → OAuth client ID**:
   application type **Web application**.
4. Under **Authorized redirect URIs**, add the exact URI your install will
   use — the pattern is:
   `https://YOUR-DOMAIN[/SUBDIRECTORY]/index.php?page=google_callback`
   e.g. `https://board.example.com/index.php?page=google_callback` or
   `https://example.com/board/index.php?page=google_callback`.
   (The app derives this URI from the request at runtime, so it matches
   whatever domain/path the install actually lives on.)
5. Copy the **Client ID** and **Client secret**, and add them — together
   with an **allowlist** of the Google account emails permitted to sign
   in — to `data/config.php` on your server:

   ```php
   <?php
   return [
       'password_hash'       => '…', // already there — keep it
       'google_client_id'     => '….apps.googleusercontent.com',
       'google_client_secret' => '…',
       'google_allowlist'     => ['you@example.com'],
   ];
   ```

6. Reload the login page: a **Sign in with Google** button now appears
   next to the password form. Remove the three `google_*` keys (or empty
   the allowlist) to disable it again — no button, no external calls.

How it works: standard OAuth 2.0 authorization-code flow in plain PHP.
The returned ID token is verified with Google (signature via the
tokeninfo endpoint), and audience, issuer, and expiry are checked in the
app. Only a verified email on the allowlist gets a session; anyone else
sees a plain "Not authorized" message. Requires the PHP `curl` extension.

## JSON export / import format

```json
{
  "version": 1,
  "board": "My Novel",
  "exported": "2026-01-01T12:00:00Z",
  "cards": [
    {"id": 1, "board_id": 1, "parent_id": null, "sort_order": 0,
     "title": "My Novel", "body": "Premise…"},
    {"id": 2, "board_id": 1, "parent_id": 1, "sort_order": 0,
     "title": "Act I", "body": ""}
  ]
}
```

- `cards` is a flat list; the tree is expressed by `parent_id`
  (`null` = top level) and sibling order by `sort_order`.
- On import, ids are remapped to fresh ones and a **new board** is
  created (named after `board`, unless you type a different name).
  `board_id` in the file is ignored on import.
- Snapshots use this same shape internally.

## File layout

```
index.php        Single entry point: setup/login, boards home, board view,
                 backups view, JSON API, export/import endpoints.
lib/db.php       PDO SQLite bootstrap, schema, first-run sample seed.
lib/board.php    Boards, cards, snapshots, restore, export/import logic.
lib/auth.php     Session auth, protected config (password hash + options).
lib/google.php   Optional Google OAuth (config-gated; inert otherwise).
assets/app.js    Board view: column rendering, in-place editing, tools.
assets/style.css All styling.
data/            Runtime data (gitignored): SQLite DB + config.php.
                 Blocked from web access by data/.htaccess.
```

## License

MIT — see [LICENSE](LICENSE). Copyright (c) 2026 Charles Krueger.
