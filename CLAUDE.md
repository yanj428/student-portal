# CLAUDE.md

Guidance for Claude Code (and any other agent) working in this repo.

## What this is

A student portal for KPIS International School: Node/Express 5 backend,
EJS server-rendered pages, vanilla HTML/CSS/JS on the frontend (no build
step, no framework), SQLite (better-sqlite3) for storage. Two separate
login systems — students (email/password) and admins (username/password,
with owner/editor roles) — sharing one Express app and one
`kpis.sid` session cookie, backed by a SQLite-backed session store so
sessions survive a server restart.

This repo is **private** and contains a real school's real data (student
council members' names, real calendar events, etc.) via `server/seed/`.
Never assume it's safe to make public, and never copy that data elsewhere
without thinking about it first.

## Running it

```bash
npm install
npm run seed   # loads server/seed/content.json into a fresh local db (see below)
npm start      # http://localhost:8791
npm test       # node's built-in test runner + supertest
```

`.env` (see `.env.example`) needs `ADMIN_PASSWORD` and `SESSION_SECRET` set
for anything beyond throwaway local testing; `GEMINI_API_KEY` is optional
and only powers "Extract events with AI" on the School Calendar admin page.

## The PHP version (being switched to)

The school wants the portal on its own PHP website, so there is a full PHP
port alongside the Node code (plan: `docs/php-conversion-plan.md`; the last
Node-only state is the `node-final` tag). It uses the **same SQLite file and
schema** and the same session cookie format, so data and sign-ins carry over.
No framework and no Composer packages.

It needs **PHP 8.4 or newer** (`request_parse_body()` is 8.4) with the
`pdo_sqlite`, `intl`, `mbstring`, `fileinfo`, `curl`, `openssl` and `zip`
extensions. Keep it that way: don't use anything newer than 8.4, since the
school's hosting may not have it. That is why links are parsed by our own
`app/WebUrl.php` rather than PHP 8.5's `Uri\WhatWg\Url`. It also runs on
Windows: compare paths with `DIRECTORY_SEPARATOR`, and treat `C:\...` as
absolute.

Any feature added to the Node side must be ported to PHP in the same change
until the switch-over, or the two drift apart (the `live-sync` community
service work had to be ported after the fact).

- `public/index.php` is the only entry point (`public/.htaccess` sends every
  request that isn't a plain file to it); everything else is in `app/`,
  outside the web root. Routes are `app/routes/<name>.php`, one per Node
  route file, registered in the same order (`app/bootstrap.php`).
- Page templates are `app/views/**.php`, converted from `views/**.ejs`.
  Escape with `e()`, which matches EJS's `<%= %>` exactly.
- `npm run start:php` serves it at http://localhost:8792.
  `npm run test:php` runs the **same** test files against PHP
  (`tests/helpers/php-target.js` swaps the Express app for a `php -S`
  server per test file); the tests still use Node's `server/db.js` to set up
  and check data directly. Both `npm test` and `npm run test:php` must pass
  while both versions exist.
- CLI scripts: `scripts/php/backup.php`, `seed-import.php`, `seed-export.php`
  and `import-cs-hours.php` (same options as the Node ones).
- PHP quirks already handled: PHP renames a cookie with a dot in its name
  (`kpis.sid`), so `Session` reads the raw Cookie header; JSON `{}` and `[]`
  both decode to an empty array (`Request::isJsonObject` tells them apart);
  PHP only parses multipart bodies for POST, so PUT uploads use
  `request_parse_body()`; any warning becomes an exception (a 500 with the
  details in the log) instead of being printed into a page.
- pdf.js for the admin's PDF-to-picture conversion is copied into
  `public/vendor/pdfjs/` (the school's server has no npm).

## Data model

Everything lives in one SQLite file (`data/portal.db`, gitignored).
Most admin-managed lists — clubs, calendar events, council,
quick links, CS events, slide archive, Student Voice posts — are
generic JSON-blob rows via `jsonCollection()` in `server/db.js`, all
sharing one `collection_items` table keyed by collection name. Adding or
removing a field on one of these is just a JS object shape change — no
migration needed. Students and admins get real typed tables instead, since
those need actual SQL lookups (login by email, uniqueness, etc.).

### The content seed (`server/seed/`)

`server/seedWriter.js` automatically regenerates `server/seed/content.json`
(plus copies of any images those items reference) every time one of the
content collections above is written — but **only** during a normal local
dev run where `DATA_DIR` is unset and `NODE_ENV` is not `production`. The
test suite sets `DATA_DIR` and a real deployment sets `NODE_ENV=production`,
so this can never overwrite the checked-in seed with test fixtures or
clobber a live deployment's own data. When copying referenced images it
only reads files that resolve inside `uploads/` (an `/uploads/../` value
once could have copied the live database into the seed).
`npm run seed` loads that seed into a fresh database (skips any collection
that already has data — never overwrites real content). This is what lets
someone else clone the repo and see the same clubs/council/calendar/etc.
without ever needing the real `data/portal.db` file, which also holds
accounts, password hashes, sessions, and security logs that should never
be shared.

Never manually edit `server/seed/content.json` — it's generated. Run
`npm run seed:export` only if you need to force a re-sync by hand.

## Deploying (Fly.io)

The live site runs on Fly.io: `fly.toml`, `Dockerfile` and
`scripts/start-fly.sh`. Fly builds the image remotely, so Docker isn't
needed locally. The database and uploaded images live on a Fly volume
mounted at `/data` (`DATA_DIR=/data`; `server/uploads.js` keeps uploads
under `DATA_DIR` whenever it's set). On the very first start against an
empty volume, `start-fly.sh` runs the content seed once.
`ADMIN_PASSWORD`, `SESSION_SECRET` and `GEMINI_API_KEY` are Fly secrets
(`fly secrets set`), never files in the image — `.dockerignore` excludes
`.env`, `data/` and `uploads/`. Deploy with `fly deploy`.

### Community service hours

Grade 9-12 students log service as a Project Report (`/service-report`,
mirroring the school's old Google Doc); the coordinator (a Teacher/Staff
account an admin gives "hours access", the `csCoordinator` column) approves
them on `/service-hours`. Reports live in the `csHours` collection and the
100-hour / 25-per-year targets in `csHourTargets`; neither feeds the content
seed. Evidence photos and PDFs are **not** in the public `uploads/` folder:
they are in `DATA_DIR/cs-evidence/` and only served through
`GET /api/cs-hours/evidence/:id`, which checks the viewer is the uploader or
the coordinator. The report form shrinks photos in the browser before upload
(the Fly volume is only 1 GB).

`/report-to-sign?id=` (coordinator only, "Download to sign" on Service Hours)
lays one report out on A4 with a signature line; the browser's print window
saves it as a PDF. It says "Community Service Coordinator", never a person's
name, because the person can change each year.

### Community service events and club leaders

Events (`csEvents`) are posted by StuCo in the admin panel (stored with
`host: 'stuco'`, shown as hosted by the Student Council with the crest) or by
club leaders from `/club-events` (`postedBy: 'leader'`). An admin makes an
account a leader of a club (`clubLeaders`, Clubs -> Club leaders). Every event
has a real `eventDay`, optional time, place, spots and up to 4 pictures in
`uploads/event-images`. Students register on Community Service -> Events
(`csEventRegistrations`); the club's leaders, the coordinator and admins see
who registered. Dated events also appear on the Upcoming Events calendar
(`server/utils/serviceEvents.js`) in their own Community Service colour.
Posting events while testing locally rewrites `server/seed/content.json`
(csEvents is seed-synced): restore it with `git checkout` before committing.

## Security patterns already in place — don't relax without a reason

- Every admin-editable URL field goes through `server/utils/validateUrl.js`,
  which rejects anything but `http(s)://` (blocks `javascript:` etc.). Quick
  Links is the one field that allows plain `http://`; everything else
  (club Instagram/application/signup links, CS event signup) is
  https-only. Extend via the `allowHttp` option, don't loosen the shared
  default.
- File uploads (`server/uploads.js`) are checked by real magic bytes
  (`detectImageType`), not by the claimed `Content-Type` or extension.
- Student and admin login are both rate-limited and have their own
  exponential-backoff lockout (`server/db.js`'s `recordFailedAttempt`).
  A nonexistent email locks out identically to a real one — don't add a
  code path that reveals whether an email exists.
- Reordering endpoints (council, quick links) use **Pointer Events**, never
  native HTML5 drag-and-drop. A native-draggable `<img>` dropped anywhere
  the app doesn't handle falls back to the browser navigating the whole
  tab to that file — this actually happened during development. If you add
  another reorderable list with images in the rows, follow the same
  pointer-events pattern (see `public/admin/council.js`), not
  `draggable="true"`.
- `PUT /reorder`-style routes must be registered **before** any sibling
  `PUT /:id` route on the same base path, or Express matches
  `:id` = `"reorder"` first. Bit twice already (council, then quick links).
- The first admin's password comes from `ADMIN_PASSWORD` in `.env` and is
  re-synced on every start (`db.js`); there is deliberately no admin
  change-password route or screen. Don't add one back without asking.
- A route that accepts an upload writes the file before validating the
  rest of the request, so every early return after it must call
  `discardUpload(req)` (`server/uploads.js`), and replacing or deleting an
  item must `removeUpload()` the old file.
- Pages use clean URLs (`/clubs`, `/login`, `/admin`; the home page is `/`).
  `server/middleware/cleanUrls.js` permanently redirects old `.html` and
  trailing-slash URLs. Link with absolute clean paths (`href="/clubs"`), never
  `.html`. `/admin` is served by an explicit route because `public/admin/` is
  also a folder: leaving it to the static handler loops with the redirect.
- Admin fetch helpers treat a 401 as an expired session and reload to the
  login gate (`public/admin/api.js`). The admin login form therefore uses a
  raw `fetch`: a wrong password is also a 401.

## Testing

`tests/helpers/setup.js` gives every test file its own fresh temp
`DATA_DIR` — tests never share state with each other or with your local
`data/portal.db`. Run `npm test` after any server-side change. When adding
something that touches the content seed or `DATA_DIR` logic, verify by hand
that a test run doesn't touch `server/seed/content.json` (check its mtime
before/after) — that guarantee is easy to accidentally break.

## Conventions

- No dead code, no speculative abstraction, no comments that just restate
  the code. Comments exist to explain *why* (a past incident, a non-obvious
  constraint) — see the existing comments in `server/db.js` and
  `server/utils/validateUrl.js` for the house style.
- Client-side admin panels: one `public/admin/<feature>.js` module per
  panel, wired up from `public/admin/main.js`. Shared helpers live next to
  them: `api.js` (fetch wrappers, `confirmDelete`, `withBusy`),
  `crud.js` (`crudPanel`: the add/edit/cancel/delete form lifecycle),
  `reorder.js` (pointer-based drag reorder) and `viewMore.js`. New list
  panels should use these rather than copying the pattern again.
- Student pages: `public/common.js` is loaded on every page (`escapeHtml`,
  `fetchJson`, `renderList`, logout); `public/home.js` is the homepage
  widgets only; each other page has its own `public/<page>.js`. Don't define
  another `escapeHtml` per page. The CSP blocks inline `style=` attributes,
  so set styles from script (`el.style.x`) instead.
- Always run the full test suite before calling something done, and verify
  UI changes live (a throwaway test student/admin account, cleaned up
  after) rather than assuming a code read is enough.
- **Never** touch the real `test.student@kpis.ac.th` account's password or
  data when verifying something live — create and delete your own
  throwaway accounts/content instead.
- Static files under `public/` are served as-is (no build step) and take
  effect on the next page load. Anything under `server/` needs the dev
  server restarted to take effect.

## Known environment quirks

- Windows/PowerShell: an `&` character anywhere in a `git commit -m`
  message breaks PowerShell's argument parsing to `git.exe`. Assign the
  message to a variable via a here-string first, and avoid `&` in commit
  messages (write "and" instead).
- The Gemini flash models are inconsistently available/overloaded; the
  calendar AI extraction (`server/utils/calendarEventsAi.js`) already
  retries transient 503s automatically. If you change the model name,
  check it's actually reachable with a real request before assuming it
  works — several `gemini-*-flash` model names have turned out to be
  deprecated or 503 on first try.
