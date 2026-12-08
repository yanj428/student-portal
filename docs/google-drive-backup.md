# Backups to Google Drive

The Student Council's school Google account keeps a copy of the whole portal
in its Google Drive. A small Google Apps Script on that account does this
every 15 minutes:

1. If anything changed on the portal, it saves a **locked copy of the
   database** (every account, report, club, event and setting) to
   `Student Portal Backups / Database backups (encrypted)`.
2. It copies **every uploaded photo and file** (club logos, lunch menus,
   event pictures, service hours evidence) to
   `Student Portal Backups / Photos and files`.
3. It rewrites the **"Service hours reports" Google Sheet**: every report in
   full (what the student wrote, hours, status, who approved it, links to
   the photos) and every student's totals. Reports are newest first: the
   last one sent in, approved or declined is at the top, with the time it
   was reviewed and sent in (Bangkok time). This is a copy for reading:
   anything typed into the sheet is overwritten, and nothing goes back to the
   portal.
4. It tells the portal how it went. Admin panel > Overview > **Last Drive
   backup** shows when the last good run was, with links to the folder and
   the sheet. If backups stop working, a red card appears under
   "Needs your attention", and the Google account gets an email after about
   45 minutes of failures (then at most every 6 hours).

What is kept: every database copy from the last 7 days, then one a day for
90 days, then one a month. A photo deleted on the portal stays in Drive for
30 days. Removed copies go to Drive's bin, which keeps them 30 more days.

The database copies are locked with `BACKUP_ENCRYPTION_KEY`, because they
contain password hashes as well as student work. Without that key no copy
can be opened, so it **must** be kept in the school's password manager. The
photos and the sheet are not locked: they are as private as the Google
account and whoever it shares them with.

The script can only read from the portal and report its result. It cannot
change anything on the site.

---

## Setting it up

### Part 1: the keys (whoever looks after the server)

1. In the portal's code folder, run:

   ```
   node scripts/makeBackupKeys.js
   ```

   It prints two lines, `BACKUP_API_KEY=...` and `BACKUP_ENCRYPTION_KEY=...`.
2. Save **both** in the school's password manager, as "Student portal backup
   keys". Do not paste them into chats, emails or documents.
3. Put both on the server (this restarts the site, about 30 seconds):

   ```
   flyctl secrets set -a kpis-student-portal BACKUP_API_KEY=... BACKUP_ENCRYPTION_KEY=...
   ```

### Part 2: the script (on the Student Council Google account)

Use a computer where you can sign in as the Student Council account. A
private/incognito window is easiest, so your own account doesn't get mixed in.

1. Go to **script.google.com** and sign in as the Student Council account.
2. Click **New project**.
3. At the top, click **Untitled project** and rename it
   `Student Portal Backup`.
4. You are in `Code.gs`. Select everything in it and delete it. Open
   `scripts/google-drive-backup.gs` from the portal's code, copy all of it,
   and paste it in. Press **Ctrl+S** to save.
5. On the left, click the **gear (Project Settings)**. Scroll down to
   **Script Properties** and click **Add script property** twice:

   | Property      | Value                                       |
   | ------------- | ------------------------------------------- |
   | `PORTAL_URL`  | `https://www.kpisstudentportal.com`         |
   | `BACKUP_KEY`  | the `BACKUP_API_KEY` value from Part 1      |

   Click **Save script properties**.
6. On the left, click **< > (Editor)**. In the bar above the code, pick
   **setup** in the function list, then click **Run**.
7. Google asks for permission:
   - **Review permissions**, then choose the Student Council account.
   - It says **"Google hasn't verified this app"**. That is normal for a
     script you wrote yourself. Click **Advanced**, then
     **Go to Student Portal Backup (unsafe)**.
   - Click **Allow**. The script asks to: manage its own files in Drive and
     Sheets, connect to an external service (the portal), send email as you
     (only to this same account, when backups fail), and run while you are
     away (the 15-minute timer).
   - If it says the app is **blocked by your administrator**, the school's
     Google admin has to allow it first (Google Admin console > Security >
     API controls).
8. The **Execution log** at the bottom shows "Connected to the portal..." and
   then "Execution completed". The first run copies everything, which can
   take a minute or two.
9. Check it worked:
   - In Google Drive there is a folder **Student Portal Backups** with
     `Database backups (encrypted)`, `Photos and files`, the
     **Service hours reports** sheet and `backup-index.json` (the script's
     list of what it has copied; leave it alone).
   - On the portal, Admin panel > Overview shows **Last Drive backup: just
     now**.

That's it: from now on it runs by itself every 15 minutes. To see past runs,
open the script and click **Executions** (the list icon) on the left.

### Part 3 (optional): the "Back up to Drive now" button

The admin panel's Overview has a **Download a copy** button (owner admins)
that works straight away: it downloads a locked copy to your computer.

The **Back up to Drive now** button needs the script published as a web app
first:

1. Open the script (script.google.com, signed in as the Student Council).
2. Make sure it has the newest code: paste `scripts/google-drive-backup.gs`
   in again (it gained the button in December 2026), then **Ctrl+S**.
3. Click **Deploy** (top right) > **New deployment**.
4. Click the gear next to "Select type" and choose **Web app**.
5. Description: `Back up now`. **Execute as: Me**. **Who has access:
   Anyone**. (The script ignores any request without the backup key, so
   "Anyone" only means "anyone who has the key".)
6. Click **Deploy**, then **Authorize access** and allow it like in Part 2.
7. Done. Within 15 minutes the button appears on the admin Overview.

If your school's Google settings don't offer "Anyone", the button can't be
used; the automatic backups and the download button still work.

When the script's code changes later, paste it in, then **Deploy > Manage
deployments > (pencil) > Version: New version > Deploy**, so the button
uses the new code too.

### Sharing

- The **Service hours reports** sheet can be shared (Viewer) with the
  Community Service Coordinator. For the photo links in it to open, share the
  `Photos and files` folder with them too (Viewer).
- Don't share `Database backups (encrypted)`: the copies are useless without
  the key anyway, and nobody needs them day to day.
- Don't make yourself (or anyone) an owner instead of the Student Council
  account, so the backups stay with the school when people leave.

---

## Putting a backup back

### Look inside a database copy (safe, changes nothing)

1. In Drive, open `Database backups (encrypted)` and download the copy you
   want (for example `portal-2026-12-07-0915.kpisbak`).
2. In the portal's code folder, with `BACKUP_ENCRYPTION_KEY` in `.env`:

   ```
   node --env-file=.env scripts/restoreBackup.js "C:/Users/you/Downloads/portal-2026-12-07-0915.kpisbak"
   ```

   It unlocks the copy, checks it, writes `portal-2026-12-07-0915.db` next to
   it and prints how many accounts, reports and so on are inside. You can
   open that `.db` with any SQLite viewer, or run the portal on it locally
   (put it in `data/` as `portal.db`).

### Put the database back on the live site

Only do this when the live data is really lost or damaged: everything done
on the site since that copy is lost.

1. Unlock and check the copy as above (you need the `.db` file).
2. Take a snapshot of the server's disk first, so this can be undone:

   ```
   flyctl volumes snapshots create vol_42k1ej9j6gpnqy14
   ```
3. Wake the site (open it in a browser), then upload the copy as
   `restore.db`:

   ```
   flyctl ssh console -a kpis-student-portal --pty=false -C "sh -c 'cat > /data/restore.db'" < portal-2026-12-07-0915.db
   ```
4. Restart the site:

   ```
   flyctl apps restart kpis-student-portal
   ```

   On start, `scripts/start-fly.sh` puts `restore.db` in place before the
   site opens it, and keeps the old database next to it as
   `portal.before-restore-<date>.db`. `flyctl logs` shows
   "Found restore.db: putting it in place".
5. Sign in and check things look right. The old database can be deleted from
   `/data` once you are sure.

### Put photos and files back

1. In Drive, right-click `Photos and files` > **Download**. Drive makes a zip.
2. Unzip it. Inside are the folders `uploads` and `cs-evidence`.
3. In that unzipped folder, pack them and send them to the server:

   ```
   tar -cf files.tar uploads cs-evidence
   flyctl ssh console -a kpis-student-portal --pty=false -C "sh -c 'tar -xf - -C /data'" < files.tar
   ```

   Files already on the server with the same name are replaced; nothing else
   is touched.

---

## When something goes wrong

The red card in the admin panel, and the email, say what failed. Common ones:

- **"the backup key is wrong"**: `BACKUP_KEY` in the script's Script
  properties doesn't match `BACKUP_API_KEY` on the server. Someone changed
  one of them. Put the same value in both.
- **"Backups are not set up on this server"** (503): the server has no
  `BACKUP_API_KEY`. Do Part 1 again.
- **"BACKUP_ENCRYPTION_KEY is missing"**: set it on the server. If you make a
  new one, older copies still need the **old** key to open: keep both in the
  password manager, labelled with the dates they were used.
- **"PORTAL_URL is being redirected"**: use exactly
  `https://www.kpisstudentportal.com` (with `www`).
- **"Backups to Google Drive have stopped"** with no error: the 15-minute
  timer is gone (for example, the script was deleted, or the Student Council
  account's password was reset and Google removed it). Open the script and
  run **setup** again.
- **"N files still copying"**: a big first copy is done in pieces (a run can
  only last a few minutes). It finishes by itself over the next runs.
- To **pause** backups: open the script, pick **stopBackups**, click Run.
  **setup** starts them again.

## Costs

None from Google: this fits well inside a school account's free Apps Script
and Drive limits. On Fly.io the site may wake up every 15 minutes to answer,
which costs a little more than staying asleep. To check less often, change
`everyMinutes: 15` near the top of the script to `everyMinutes: 30` (Google
allows 1, 5, 10, 15 or 30), save, and run setup again.
