const express = require('express');
const crypto = require('crypto');
const fs = require('fs');
const os = require('os');
const path = require('path');
const Database = require('better-sqlite3');

const db = require('../db');
const { requireAdmin, requireOwnerAdmin } = require('../middleware/auth');
const { backupKeyLimiter } = require('../middleware/rateLimit');
const { UPLOADS_DIR } = require('../uploads');
const { EVIDENCE_DIR } = require('../csEvidence');
const { keyFrom, lock } = require('../utils/backupCrypto');
const { backupReports } = require('./csHours');

// The Google script on the Student Council's school account
// (scripts/google-drive-backup.gs) calls these every 15 minutes to keep a
// copy of the portal in the school's Google Drive: a locked copy of the
// database, every uploaded photo and file, and a "Service hours reports"
// sheet. It signs in with BACKUP_API_KEY; without that key set on the server
// these addresses answer 503 and nothing can be read.
const router = express.Router();

// Folders copied to Drive, by the name they have there.
const FILE_ROOTS = { uploads: UPLOADS_DIR, 'cs-evidence': EVIDENCE_DIR };

const digest = (value) => crypto.createHash('sha256').update(String(value)).digest();

function requireBackupKey(req, res, next) {
  const expected = process.env.BACKUP_API_KEY;
  if (!expected) return res.status(503).json({ error: 'Backups are not set up on this server.' });
  const match = /^Bearer (.+)$/.exec(req.get('authorization') || '');
  if (!match || !crypto.timingSafeEqual(digest(match[1]), digest(expected))) {
    return res.status(401).json({ error: 'Wrong backup key.' });
  }
  res.set('Cache-Control', 'no-store');
  next();
}

const guard = [backupKeyLimiter, requireBackupKey];

// Every stored file under the backed-up folders: [{ path, size, modified }],
// with paths like "uploads/club-logos/abc.png" and "cs-evidence/xyz.jpg".
function listFiles() {
  const files = [];
  const walk = (dir, prefix) => {
    let entries;
    try {
      entries = fs.readdirSync(dir, { withFileTypes: true });
    } catch {
      return;
    }
    for (const entry of entries) {
      if (entry.name.startsWith('.')) continue;
      const full = path.join(dir, entry.name);
      const rel = `${prefix}/${entry.name}`;
      if (entry.isDirectory()) walk(full, rel);
      else if (entry.isFile()) {
        const stat = fs.statSync(full);
        files.push({ path: rel, size: stat.size, modified: Math.floor(stat.mtimeMs) });
      }
    }
  };
  for (const [name, dir] of Object.entries(FILE_ROOTS)) walk(dir, name);
  return files.sort((a, b) => a.path.localeCompare(b.path));
}

// "uploads/club-logos/abc.png" -> the file on disk, or null for anything
// outside the backed-up folders.
function resolveFile(relPath) {
  if (typeof relPath !== 'string' || relPath.length > 300 || relPath.includes('\0')) return null;
  const [root, ...rest] = relPath.split('/');
  const base = Object.hasOwn(FILE_ROOTS, root) ? FILE_ROOTS[root] : null;
  if (!base || !rest.length || rest.some((part) => !part || part === '.' || part === '..')) return null;
  const full = path.resolve(base, ...rest);
  const inside = path.relative(base, full);
  if (!inside || inside.startsWith('..') || path.isAbsolute(inside)) return null;
  try {
    return fs.statSync(full).isFile() ? full : null;
  } catch {
    return null;
  }
}

// What counts as a change worth a new copy. Signing in is not: sessions, login
// throttling, admin sign-ins in the audit log and a student's wrong-password
// count are all left out, and so is the backup status itself, so that
// reporting a backup does not count as a change.
const FINGERPRINT_QUERIES = [
  'SELECT * FROM students ORDER BY rowid',
  'SELECT * FROM content ORDER BY rowid',
  'SELECT * FROM admins ORDER BY rowid',
  "SELECT * FROM admin_audit_log WHERE action != 'admin.login' ORDER BY rowid",
  'SELECT * FROM app_flags ORDER BY rowid',
  'SELECT * FROM student_home_layouts ORDER BY rowid',
  "SELECT * FROM collection_items WHERE collection != 'backupStatus' ORDER BY collection, position, id",
];

// Changes whenever anything worth backing up changes, so the script only
// saves a new copy when there is something new to save.
function databaseFingerprint() {
  const hash = crypto.createHash('sha256');
  for (const sql of FINGERPRINT_QUERIES) {
    for (const row of db.rawConnection.prepare(sql).iterate()) {
      const { failedLoginAttempts, ...kept } = row;
      hash.update(JSON.stringify(kept));
    }
    hash.update('|');
  }
  return hash.digest('hex');
}

function filesFingerprint(files) {
  return crypto.createHash('sha256').update(JSON.stringify(files)).digest('hex');
}

router.get('/api/backup/status', guard, (req, res) => {
  const files = listFiles();
  res.json({
    database: databaseFingerprint(),
    files: filesFingerprint(files),
    fileCount: files.length,
    encryptionReady: !!keyFrom(process.env.BACKUP_ENCRYPTION_KEY),
  });
});

// A point-in-time copy of the whole database, without anyone's sign-in
// sessions, gzipped and locked with `key`. scripts/restoreBackup.js opens it.
async function lockedDatabaseCopy(key) {
  const tmp = path.join(os.tmpdir(), `kpis-backup-${crypto.randomUUID()}.db`);
  try {
    await db.rawConnection.backup(tmp);
    const copy = new Database(tmp);
    try {
      copy.exec('DELETE FROM sessions; VACUUM;');
    } finally {
      copy.close();
    }
    return lock(fs.readFileSync(tmp), key);
  } finally {
    fs.rm(tmp, { force: true }, () => {});
  }
}

const NO_ENCRYPTION_KEY = 'BACKUP_ENCRYPTION_KEY is missing or is not 64 hex characters.';

router.get('/api/backup/database', guard, async (req, res) => {
  const key = keyFrom(process.env.BACKUP_ENCRYPTION_KEY);
  if (!key) return res.status(503).json({ error: NO_ENCRYPTION_KEY });
  const locked = await lockedDatabaseCopy(key);
  res.set('Content-Type', 'application/octet-stream');
  res.set('X-Backup-Fingerprint', databaseFingerprint());
  res.send(locked);
});

router.get('/api/backup/files', guard, (req, res) => {
  const files = listFiles();
  res.json({ fingerprint: filesFingerprint(files), files });
});

router.get('/api/backup/file', guard, (req, res) => {
  const full = resolveFile(req.query.path);
  if (!full) return res.status(404).json({ error: 'File not found.' });
  res.set('Content-Type', 'application/octet-stream');
  res.sendFile(full);
});

router.get('/api/backup/reports', guard, (req, res) => {
  res.json(backupReports());
});

const shortText = (value, max) => (typeof value === 'string' ? value.slice(0, max) : '');

// The script reports how each run went, for the admin panel's "Last backup".
router.post('/api/backup/result', guard, (req, res) => {
  const body = req.body || {};
  const now = new Date().toISOString();
  const status = { ...(db.readBackupStatus() || {}), lastCheckAt: now };
  if (body.ok === true) {
    status.lastSuccessAt = now;
    status.lastError = '';
    if (body.savedFile) {
      status.lastSavedFile = shortText(body.savedFile, 200);
      status.lastSavedAt = now;
    }
    status.filesLeft = Number.isInteger(body.filesLeft) && body.filesLeft >= 0 ? body.filesLeft : 0;
  } else {
    status.lastError = shortText(body.message, 500) || 'The backup did not finish.';
    status.lastErrorAt = now;
  }
  if (body.folderUrl) status.folderUrl = /^https:\/\/drive\.google\.com\//.test(body.folderUrl) ? shortText(body.folderUrl, 300) : status.folderUrl;
  // Where the script answers "back up now" (only once it is published as a web app).
  if (body.webAppUrl !== undefined) status.webAppUrl = /^https:\/\/script\.google\.com\/(a\/[^/]+\/)?macros\/s\/[\w-]+\/exec$/.test(body.webAppUrl) ? body.webAppUrl : '';
  if (body.sheetUrl) status.sheetUrl = /^https:\/\/docs\.google\.com\//.test(body.sheetUrl) ? shortText(body.sheetUrl, 300) : status.sheetUrl;
  db.writeBackupStatus(status);
  res.json({ ok: true });
});

router.get('/api/admin/backup-status', requireAdmin, (req, res) => {
  const status = db.readBackupStatus() || {};
  res.json({
    configured: !!process.env.BACKUP_API_KEY && !!keyFrom(process.env.BACKUP_ENCRYPTION_KEY),
    lastCheckAt: status.lastCheckAt || '',
    lastSuccessAt: status.lastSuccessAt || '',
    lastSavedAt: status.lastSavedAt || '',
    lastSavedFile: status.lastSavedFile || '',
    lastError: status.lastError || '',
    lastErrorAt: status.lastErrorAt || '',
    filesLeft: status.filesLeft || 0,
    folderUrl: status.folderUrl || '',
    sheetUrl: status.sheetUrl || '',
    canRunNow: !!status.webAppUrl,
    canDownload: req.admin.role === 'owner',
  });
});

// "Download a copy": the same locked copy the Google script saves, straight
// to the admin's computer. Owner admins only: it holds every account.
router.get('/api/admin/backup/download', requireOwnerAdmin, async (req, res) => {
  const key = keyFrom(process.env.BACKUP_ENCRYPTION_KEY);
  if (!key) return res.status(503).json({ error: NO_ENCRYPTION_KEY });
  const locked = await lockedDatabaseCopy(key);
  const stamp = new Date().toLocaleString('sv-SE', { timeZone: 'Asia/Bangkok' }).slice(0, 16).replace(' ', '-').replace(':', '');
  db.logAuditEvent(req.session.adminUsername, 'backup.download', null);
  res.set('Content-Type', 'application/octet-stream');
  res.set('Content-Disposition', `attachment; filename="portal-${stamp}.kpisbak"`);
  res.set('Cache-Control', 'no-store');
  res.send(locked);
});

// "Back up to Drive now": asks the Google script (published as a web app, see
// docs/google-drive-backup.md) to run a backup straight away and waits for it.
let runningSince = 0;
router.post('/api/admin/backup/run', requireAdmin, async (req, res) => {
  const status = db.readBackupStatus() || {};
  if (!status.webAppUrl || !process.env.BACKUP_API_KEY) {
    return res.status(409).json({ error: 'The "Back up now" button is not set up yet: publish the Google script as a web app (see the backup guide).' });
  }
  if (Date.now() - runningSince < 6 * 60 * 1000) return res.status(409).json({ error: 'A backup is already running. Please wait for it to finish.' });
  runningSince = Date.now();
  db.logAuditEvent(req.session.adminUsername, 'backup.run', null);
  try {
    const reply = await fetch(status.webAppUrl, {
      method: 'POST',
      headers: { 'Content-Type': 'text/plain' },
      body: JSON.stringify({ key: process.env.BACKUP_API_KEY }),
      signal: AbortSignal.timeout(5.5 * 60 * 1000),
    });
    let result = null;
    try {
      result = await reply.json();
    } catch {
      result = null;
    }
    if (!result || typeof result.ok !== 'boolean') {
      return res.status(502).json({ error: 'Google did not run the backup. Check the web app is published with access for "Anyone".' });
    }
    if (!result.ok) return res.status(502).json({ error: `The backup failed: ${String(result.message || '').slice(0, 300)}` });
    res.json({ ok: true, savedFile: typeof result.savedFile === 'string' ? result.savedFile.slice(0, 200) : '' });
  } catch {
    res.status(504).json({ error: 'Could not reach the Google script. Please try again in a minute.' });
  } finally {
    runningSince = 0;
  }
});

module.exports = router;
module.exports.listFiles = listFiles;
module.exports.resolveFile = resolveFile;
