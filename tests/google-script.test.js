// Runs the real Google Apps Script (scripts/google-drive-backup.gs) against a
// real portal in a child process, with Drive, Sheets and the rest faked by
// tests/helpers/appsScriptMock.js.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const os = require('os');
const net = require('net');
const path = require('path');
const crypto = require('crypto');
const { spawn } = require('child_process');
const request = require('supertest');

const { createGoogle } = require('./helpers/appsScriptMock');
const { restoreBackup } = require('../scripts/restoreBackup');

const KEY = 'script-test-key';
const ENC = crypto.randomBytes(32).toString('hex');
const dataDir = fs.mkdtempSync(path.join(os.tmpdir(), 'kpis-gs-'));
const PNG = Buffer.concat([Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]), Buffer.alloc(64)]);
const DAY = 24 * 60 * 60 * 1000;

let server;
let base;

function freePort() {
  return new Promise((resolve) => {
    const s = net.createServer().listen(0, () => {
      const { port } = s.address();
      s.close(() => resolve(port));
    });
  });
}

test.before(async () => {
  const port = await freePort();
  base = `http://localhost:${port}`;
  server = spawn(process.execPath, [path.join(__dirname, '..', 'server', 'server.js')], {
    env: {
      ...process.env, PORT: String(port), DATA_DIR: dataDir, ADMIN_PASSWORD: 'test-admin-pw', SESSION_SECRET: 'test-session-secret',
      BACKUP_API_KEY: KEY, BACKUP_ENCRYPTION_KEY: ENC, CS_HOURS_RATE_LIMIT: '1000', NODE_ENV: 'test',
    },
    stdio: ['ignore', 'pipe', 'pipe'],
  });
  await new Promise((resolve, reject) => {
    let out = '';
    server.stdout.on('data', (c) => {
      out += c;
      if (out.includes('running at')) resolve();
    });
    server.stderr.on('data', (c) => (out += c));
    server.on('exit', (code) => reject(new Error(`server exited ${code}: ${out}`)));
  });
});

test.after(async () => {
  const exited = new Promise((resolve) => server.once('exit', resolve));
  server.kill();
  await exited;
  fs.rmSync(dataDir, { recursive: true, force: true });
});

let adminAgent;
async function admin() {
  if (!adminAgent) {
    adminAgent = request.agent(base);
    await adminAgent.post('/api/admin/login').send({ password: 'test-admin-pw' });
  }
  return adminAgent;
}

let student;
async function addReport(title) {
  if (!student) {
    const created = await (await admin()).post('/api/admin/students').send({ firstName: 'Gee', lastName: 'Script', email: 'gee.script@kpis.ac.th', grade: 'Grade 11' });
    assert.equal(created.status, 201, created.text);
    student = request.agent(base);
    await student.post('/api/login').send({ email: 'gee.script@kpis.ac.th', password: created.body.password });
    await student.post('/api/change-password').send({ currentPassword: created.body.password, newPassword: 'activepassword1' });
  }
  const photo = (await student.post('/api/cs-hours/evidence').attach('file', PNG, 'proof photo.png')).body.evidence;
  const today = new Date(Date.now() + 7 * 60 * 60 * 1000).toISOString().slice(0, 10);
  const saved = await student.post('/api/cs-hours').send({
    title, serviceGrade: 11, startDate: today, endDate: '', clubId: '', organization: '+Plus Org',
    sdgs: [4], need: 'Children need reading help.', planned: false, actionSummary: 'We read with them.',
    links: ['https://example.com/a'], evidence: [{ id: photo.id, section: 'action' }],
    reflection: 'Patience matters.', tasks: [{ task: 'Reading', hours: 3 }], advisorName: 'Ms. Advisor', advisorContact: '',
  });
  assert.equal(saved.status, 201, saved.text);
  return photo;
}

const google = createGoogle();
const { script, props, drive } = google;
const kpisbak = () => drive.byName('Database backups (encrypted)').flatMap((f) => drive.childrenOf(f.id, 'file')).filter((f) => f.name.endsWith('.kpisbak'));

test('setup explains what is missing before anything else', () => {
  assert.throws(() => script.setup(), /Add PORTAL_URL and BACKUP_KEY/);
  props.set('PORTAL_URL', base);
  props.set('BACKUP_KEY', 'wrong');
  assert.throws(() => script.setup(), /backup key is wrong/);
  assert.equal(google.triggers.length, 0);
});

test('setup makes the folders and sheet, starts the 15-minute trigger and backs up', async () => {
  const photo = await addReport('=HYPERLINK("http://evil.example","click")');
  fs.mkdirSync(path.join(dataDir, 'uploads', 'club-logos'), { recursive: true });
  fs.writeFileSync(path.join(dataDir, 'uploads', 'club-logos', 'chess.png'), PNG);

  props.set('BACKUP_KEY', KEY);
  props.set('PORTAL_URL', `${base}/`);
  script.setup();
  script.setup(); // running it again does not add a second trigger
  assert.equal(google.triggers.length, 1);
  assert.equal(google.triggers[0].minutes, 15);

  const [root] = drive.byName('Student Portal Backups');
  assert.ok(root);
  assert.equal(kpisbak().length, 1, 'one copy: nothing changed between the two setups');

  // Photos keep their folder layout and their real type.
  const [filesFolder] = drive.byName('Photos and files');
  const [evidenceFolder] = drive.childrenOf(filesFolder.id, 'folder').filter((f) => f.name === 'cs-evidence');
  const [copied] = drive.childrenOf(evidenceFolder.id, 'file');
  assert.equal(copied.name, `${photo.id}.png`);
  assert.equal(copied.blob.contentType, 'image/png');
  assert.deepEqual(copied.blob.bytes, PNG);
  assert.equal(drive.byName('chess.png').length, 1);

  // The sheet: the whole report, evidence linked to its copy in Drive, and a
  // title that looks like a formula kept as text.
  const sheet = drive.spreadsheet(props.get('SHEET_ID'));
  assert.deepEqual(sheet.getSheets().map((s) => s.getName()), ['Reports', 'Students', 'About']);
  const rows = sheet.getSheetByName('Reports').dump();
  const header = rows[0].map((c) => c.value);
  const row = Object.fromEntries(header.map((h, i) => [h, rows[1][i]]));
  assert.equal(rows.length, 2);
  assert.equal(row['Student'].value, 'Gee Script');
  assert.equal(row['Project title'].value, '\'=HYPERLINK("http://evil.example","click")');
  assert.equal(row['Project title'].formula, false);
  assert.equal(row['Club or organization'].value, "'+Plus Org");
  assert.equal(row['Reflection'].value, 'Patience matters.');
  assert.equal(row['Hours'].value, 3);
  assert.equal(row['Photos and files'].value, 'proof photo.png');
  assert.deepEqual(row['Photos and files'].rich.links, [{ start: 0, end: 15, url: `https://drive.google.com/file/d/${copied.id}/view` }]);
  assert.equal(row['Links'].rich.links[0].url, 'https://example.com/a');
  const students = sheet.getSheetByName('Students').dump();
  assert.equal(students[1][0].value, 'Gee Script');
  assert.ok(rows.length && sheet.getSheetByName('Reports').getProtections()[0].warningOnly);

  // The admin panel hears about it.
  const status = (await (await admin()).get('/api/admin/backup-status')).body;
  assert.equal(status.lastError, '');
  assert.match(status.lastSavedFile, /^portal-\d{4}-\d{2}-\d{2}-\d{4}\.kpisbak$/);
  assert.equal(status.folderUrl, `https://drive.google.com/drive/folders/${root.id}`);
  assert.match(status.sheetUrl, /^https:\/\/docs\.google\.com\//);

  // And the copy in Drive restores.
  const file = path.join(dataDir, 'from-drive.kpisbak');
  fs.writeFileSync(file, kpisbak()[0].blob.bytes);
  const restored = restoreBackup(file, { key: ENC, out: path.join(dataDir, 'restored.db') });
  assert.equal(restored.accounts, 1);
  assert.equal(restored.collections.csHours, 1);
});

test('a run with nothing new only asks and reports', () => {
  google.fetches.length = 0;
  script.backup();
  assert.deepEqual(google.fetches, ['GET /api/backup/status', 'POST /api/backup/result']);
  assert.equal(kpisbak().length, 1);
});

test('new work on the portal makes a new copy and a new sheet', async () => {
  await addReport('Library reading');
  script.backup();
  assert.equal(kpisbak().length, 2);
  const rows = drive.spreadsheet(props.get('SHEET_ID')).getSheetByName('Reports').dump();
  assert.equal(rows.length, 3);
  assert.equal(drive.byName('Photos and files').length, 1);
});

test('old copies are thinned out: all for a week, one a day, then one a month', () => {
  const folder = drive.byName('Database backups (encrypted)')[0];
  const fake = (daysAgo, hour) => {
    // Morning hours of that day, so the copies of one day never spill into
    // the next when the tests run late in the evening.
    const created = new Date(Date.now() - daysAgo * DAY);
    created.setHours(9 + hour, 0, 0, 0);
    const item = { id: `old-${daysAgo}-${hour}`, kind: 'file', name: `portal-old-${daysAgo}-${hour}.kpisbak`, parent: folder.id, trashed: false, created, blob: null };
    drive.items.set(item.id, item);
    return item;
  };
  const recent = [fake(2, 1), fake(2, 2)];
  const sameDay = [fake(20, 1), fake(20, 2), fake(20, 3)];
  const sameMonth = [fake(200, 0), fake(201, 0)];

  // Pretend the portal changed, so this run saves a copy and tidies up.
  props.delete('LAST_DATABASE');
  script.backup();

  assert.ok(recent.every((f) => !f.trashed), 'everything from the last week is kept');
  assert.equal(sameDay.filter((f) => !f.trashed).length, 1);
  assert.equal(sameDay[2].trashed, false, 'the newest of the day is the one kept');
  assert.equal(sameMonth.filter((f) => !f.trashed).length, 1);
});

test('a file removed from the portal is kept in Drive for 30 days', async () => {
  fs.rmSync(path.join(dataDir, 'uploads', 'club-logos', 'chess.png'));
  script.backup();
  const [logo] = drive.byName('chess.png');
  assert.ok(logo, 'still there');

  const [root] = drive.byName('Student Portal Backups');
  const indexFile = drive.childrenOf(root.id, 'file').find((f) => f.name === 'backup-index.json');
  const index = JSON.parse(indexFile.blob.bytes.toString());
  index.files['uploads/club-logos/chess.png'].goneSince = Date.now() - 31 * DAY;
  index.fingerprint = 'force a file check';
  indexFile.blob.bytes = Buffer.from(JSON.stringify(index));
  script.backup();
  assert.equal(drive.byName('chess.png').length, 0, 'binned after 30 days');
});

test('a file deleted by hand in Drive is copied again at the daily check', () => {
  const [copy] = drive.byName('Photos and files').flatMap((f) => drive.childrenOf(f.id, 'folder')).flatMap((f) => drive.childrenOf(f.id, 'file'));
  copy.trashed = true;
  const [root] = drive.byName('Student Portal Backups');
  const indexFile = drive.childrenOf(root.id, 'file').find((f) => f.name === 'backup-index.json');
  const index = JSON.parse(indexFile.blob.bytes.toString());
  index.checkedAt = Date.now() - 2 * DAY;
  indexFile.blob.bytes = Buffer.from(JSON.stringify(index));
  script.backup();
  assert.equal(drive.byName(copy.name).length, 1);
});

test('published as a web app, it backs up on request from the admin panel, only with the key', async () => {
  google.service.url = 'https://script.google.com/macros/s/AKfy-test_1/exec';
  script.backup(); // reports its web app address
  let status = (await (await admin()).get('/api/admin/backup-status')).body;
  assert.equal(status.canRunNow, true);

  const before = kpisbak().length;
  const wrong = JSON.parse(script.doPost({ postData: { contents: JSON.stringify({ key: 'nope' }) } }).getContent());
  assert.deepEqual(wrong, { ok: false, message: 'Wrong key.', savedFile: '' });
  assert.equal(kpisbak().length, before);

  // Nothing changed on the portal, but a manual backup still saves a copy.
  const reply = script.doPost({ postData: { contents: JSON.stringify({ key: KEY }) } });
  assert.equal(reply.mime, 'application/json');
  const ok = JSON.parse(reply.getContent());
  assert.equal(ok.ok, true);
  assert.match(ok.savedFile, /\.kpisbak$/);
  assert.equal(kpisbak().length, before + 1);
  assert.equal(script.doGet().getContent(), 'KPIS Student Portal backup.');

  // An address that is not Google's is never kept.
  google.service.url = 'https://evil.example/exec';
  script.backup();
  status = (await (await admin()).get('/api/admin/backup-status')).body;
  assert.equal(status.canRunNow, false);
});

test('failures are reported, and email only after they keep happening', async () => {
  props.set('BACKUP_KEY', 'changed-by-someone');
  assert.throws(() => script.backup(), /backup key is wrong/);
  assert.throws(() => script.backup(), /backup key is wrong/);
  assert.equal(google.mail.length, 0);
  assert.throws(() => script.backup(), /backup key is wrong/);
  assert.equal(google.mail.length, 1);
  assert.equal(google.mail[0].to, 'stuco@kpis.ac.th');
  assert.match(google.mail[0].body, /failed 3 times/);
  assert.throws(() => script.backup());
  assert.equal(google.mail.length, 1, 'not again within 6 hours');

  props.set('BACKUP_KEY', KEY);
  script.backup();
  assert.equal(google.mail.length, 2);
  assert.match(google.mail[1].subject, /working again/);

  script.stopBackups();
  assert.equal(google.triggers.length, 0);
});
