# Plan: converting the student portal to PHP

## In short

- The school wants the portal on a `kpis.ac.th` address, running on its PHP hosting.
- **Students and staff will see no difference.** The pages, the design and everything students click stay the same. Only the server code behind the pages changes.
- **No data is lost.** The PHP version reads the same database file, so every account, password, service hour, report and photo carries over by copying the files across. Nobody has to reset their password.
- **The current site keeps running** until the PHP version has passed every check. If anything goes wrong after the switch, we switch back.
- The current version is already saved (git tag `node-final`, branch `node-version`).

## Before starting: questions for school IT

These decide a few parts of the build, so they need answers first.

| # | Question | Why it matters |
|---|---|---|
| 1 | Which PHP version? (8.4 or newer needed), and are the `pdo_sqlite`, `intl`, `mbstring`, `fileinfo`, `curl`, `openssl` and `zip` extensions on? | The code uses PHP 8.4 features and these extensions. |
| 2 | Can the site use **SQLite** (the `pdo_sqlite` extension), or must it use **MySQL**? | SQLite means the data moves by copying one file. MySQL adds a conversion step (about one extra day). |
| 3 | Apache or Nginx? Does it read `.htaccess` files? | Needed for clean addresses (`/clubs`) and to block access to private files. |
| 4 | Can files be placed **outside** the public web folder (`public_html`)? | The database and students' evidence photos must never be downloadable by URL. |
| 5 | Address: `portal.kpis.ac.th` or `kpis.ac.th/portal`? | Small differences in setup. A subdomain is simpler. |
| 6 | Maximum upload size? | Students upload photos and certificates (the site shrinks photos first, but PDFs can be several MB). |
| 7 | Is HTTPS set up for that address? | Logins must never travel unencrypted. |
| 8 | Are scheduled tasks (cron) allowed? Does the server already back itself up? | For the daily backup and clearing old login records. |
| 9 | How will updates be uploaded: cPanel, FTP or Git? Who has access? | Decides how future fixes get onto the site. |

## What changes and what stays

**Stays the same**
- Every page's look, all images and styling, and all the browser-side scripts.
- The database: same tables, same data, same file.
- Every web address (`/clubs`, `/community-service`, `/admin`, ...) and every data request the pages make, so the browser scripts don't need changes.
- All security protections (see the checklist below).

**Rewritten in PHP**

| Today (Node.js) | PHP version |
|---|---|
| Express server and routing | One entry file (`index.php`) plus a small router. No framework, so it runs on ordinary school hosting. |
| 96 data endpoints (logins, accounts, clubs, calendar, lunch, slides, council, quick links, Student Voice, service hours, admin tools) | The same endpoints, returning exactly the same data. |
| 12 page templates (EJS) | The same 12 pages as PHP templates. |
| Login sessions stored in the database | Same idea: sessions stored in the database, so logins survive a restart and "log out everywhere" keeps working. |
| bcrypt passwords | PHP's built-in password functions read the existing passwords directly (already checked). |
| Upload handling | PHP uploads, with the same real file-type checks. |
| Security headers (helmet) | The same headers sent by the PHP entry file. |
| Rate limits (express-rate-limit) | Stored in the database, since PHP keeps nothing in memory between requests. |
| "Extract events with AI" (Gemini) | A direct web request from PHP; same feature. |
| PDF lunch menu to picture | Done in the browser already; only the helper files move into the site's folder. |
| Command-line tools (backup, hours importer, content seed) | PHP command-line scripts. |

## How it's tested

- The project has 224 automated checks today. They test the site by sending it real requests.
- The same checks will be pointed at the PHP version. **The PHP version is only finished when all of them pass.** This is the main protection against something being quietly missed.
- Then a hands-on check of every page as a student, a coordinator and an admin, on a laptop and a phone.

## Security checklist (must match today's site)

- [ ] Only school emails; accounts created by admins
- [ ] Passwords stored hashed; starting password must be changed
- [ ] Lockout after repeated wrong passwords, the same for real and non-existent emails
- [ ] Login attempts and admin actions logged
- [ ] Blocks requests from other websites (CSRF check)
- [ ] Students see only their own hours and reports
- [ ] Evidence files only viewable by the student and the coordinator, never by direct URL
- [ ] Uploads checked by real file type, not by file name
- [ ] Every admin-entered link must be http(s)
- [ ] Database and private files unreachable from the web
- [ ] HTTPS only, secure cookies, the same Content-Security-Policy

## Steps

| Phase | What | Rough time |
|---|---|---|
| 0 | Get IT's answers; set up a test copy of the school's PHP environment on this computer | ½ day |
| 1 | Foundations: entry file, router, database, sessions, login protection, security headers | 1 day |
| 2 | Student and admin login, accounts, admin panel endpoints | 1 day |
| 3 | Content: clubs, calendar, lunch, slides, council, quick links, Student Voice, home layout | 1 day |
| 4 | Community service hours: reports, evidence, approvals, export, importer | 1 day |
| 5 | Page templates; run all the checks until they pass; hands-on checks | 1 day |
| 6 | Put it on the school's server at the test address; copy the live data; final checks with Ms. Gia and an admin | ½ day |
| 7 | Switch: announce a short pause, copy the latest data, point the address to the PHP site | 1 hour |

**Progress (4 Dec 2026):** phases 1 to 5 are done on this computer with PHP 8.6. All 212 checks pass against the PHP version, and a hands-on run (sign in, home page, logging hours with a photo, approving them, the admin panel) worked with throwaway accounts. Phase 0's questions for IT are still open, and phases 6 and 7 need the school's server.

**Progress (5 Dec 2026):** the community service features added to the live site after the port (event registration, club leaders and My Club Events, the grade question, resubmitted reports, per-student hour targets, the report to sign, the hours importer fixes) are now in the PHP version too. It runs on PHP 8.4 (no longer needs 8.6) and on Windows. All 224 checks pass against both versions, and a hands-on run as a club leader, a student, the coordinator and an admin worked with throwaway accounts.

About **5 to 7 working days** in total, plus however long IT takes to answer and set things up. MySQL instead of SQLite adds about a day.

## Switching over safely

1. The PHP version runs at a test address first, with a copy of the real data.
2. On switch day, the old site is briefly paused, the latest data is copied across, and the new address goes live.
3. The Fly.io site stays available (not deleted) for **two weeks** as a fallback. If a serious problem appears, the address goes back to it.
4. After two weeks with no problems, the Fly.io site is shut down. This also ends its monthly cost.

## Things to agree on

- **Who maintains it.** After the switch, the school's server holds the data. Someone on staff needs access and needs to know about backups.
- **Backups.** The daily copy that Fly.io makes today will not exist on the school's server. The school's own server backups, or the planned daily copy to Google Drive, must be in place **before** the switch.
- **Future changes.** Updates will be uploaded to the school's server, not deployed with `fly deploy`.
- **The Node version** stays saved in git permanently, in case it is ever needed again.
