const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const os = require('os');
const path = require('path');
const crypto = require('crypto');

const { initTestEnv } = require('./helpers/setup');
const dataDir = initTestEnv();

const request = require('supertest');
const app = require('../server/server');
const db = require('../server/db');
const { schoolToday } = require('../server/utils/csHours');
const { restoreBackup } = require('../scripts/restoreBackup');

const KEY = 'test-backup-key-123';
const ENC = crypto.randomBytes(32).toString('hex');
const outDir = fs.mkdtempSync(path.join(os.tmpdir(), 'kpis-restore-'));

test.after(() => {
  db.close();
  fs.rmSync(dataDir, { recursive: true, force: true });
  fs.rmSync(outDir, { recursive: true, force: true });
});

const asScript = (req) => req.set('Authorization', `Bearer ${KEY}`);
const binary = (res, done) => {
  const chunks = [];
  res.on('data', (c) => chunks.push(c));
  res.on('end', () => done(null, Buffer.concat(chunks)));
};

let adminAgent;
async function admin() {
  if (!adminAgent) {
    adminAgent = request.agent(app);
    await adminAgent.post('/api/admin/login').send({ password: 'test-admin-pw' });
  }
  return adminAgent;
}

const PNG = Buffer.concat([Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]), Buffer.alloc(64)]);

// A Grade 10 student with one full report and a photo attached.
async function studentWithReport() {
  const created = await (await admin()).post('/api/admin/students').send({ firstName: 'Bee', lastName: 'Backup', email: 'bee.backup@kpis.ac.th', grade: 'Grade 10' });
  assert.equal(created.status, 201, created.text);
  const agent = request.agent(app);
  await agent.post('/api/login').send({ email: 'bee.backup@kpis.ac.th', password: created.body.password });
  await agent.post('/api/change-password').send({ currentPassword: created.body.password, newPassword: 'activepassword1' });
  const photo = (await agent.post('/api/cs-hours/evidence').attach('file', PNG, 'beach.png')).body.evidence;
  const saved = await agent.post('/api/cs-hours').send({
    title: 'Beach clean-up', serviceGrade: 10, startDate: schoolToday(), endDate: '', clubId: '', organization: 'Green Earth',
    sdgs: [14], need: 'Plastic harms sea life.', planned: false, actionSummary: 'We picked up rubbish.',
    links: ['https://example.com/video'], evidence: [{ id: photo.id, section: 'action' }],
    reflection: 'I learned a lot.', tasks: [{ task: 'Cleaning', hours: 2.5 }], advisorName: 'Mr. Advisor', advisorContact: '',
  });
  assert.equal(saved.status, 201, saved.text);
  return { photo, entry: saved.body.entry };
}

test('the backup addresses are off until a key is set, and refuse a wrong key', async () => {
  delete process.env.BACKUP_API_KEY;
  assert.equal((await asScript(request(app).get('/api/backup/status'))).status, 503);

  process.env.BACKUP_API_KEY = KEY;
  process.env.BACKUP_ENCRYPTION_KEY = ENC;
  assert.equal((await request(app).get('/api/backup/status')).status, 401);
  assert.equal((await request(app).get('/api/backup/database').set('Authorization', 'Bearer nope')).status, 401);
  assert.equal((await request(app).post('/api/backup/result').set('Authorization', `Bearer ${KEY}x`).send({ ok: true })).status, 401);
  // A signed-in admin is not the script: the key is the only way in.
  assert.equal((await (await admin()).get('/api/backup/reports')).status, 401);
  assert.equal((await asScript(request(app).get('/api/backup/status'))).status, 200);
});

test('the fingerprint only changes when something worth saving changes', async () => {
  const first = (await asScript(request(app).get('/api/backup/status'))).body;
  assert.match(first.database, /^[0-9a-f]{64}$/);
  assert.equal(first.encryptionReady, true);
  assert.deepEqual((await asScript(request(app).get('/api/backup/status'))).body, first);

  // Reporting a backup, or someone signing in, is not new data.
  await asScript(request(app).post('/api/backup/result')).send({ ok: true });
  await request(app).post('/api/admin/login').send({ password: 'test-admin-pw' });
  assert.equal((await asScript(request(app).get('/api/backup/status'))).body.database, first.database);

  await (await admin()).post('/api/admin/students').send({ firstName: 'New', lastName: 'Person', email: 'new.person@kpis.ac.th', grade: 'Grade 9' });
  assert.notEqual((await asScript(request(app).get('/api/backup/status'))).body.database, first.database);
});

test('the database copy is locked, and the restore script opens it again', async () => {
  const res = await asScript(request(app).get('/api/backup/database')).buffer(true).parse(binary);
  assert.equal(res.status, 200);
  assert.equal(res.body.subarray(0, 8).toString(), 'KPISBAK1');
  // Locked: no SQLite header or student emails readable in the file.
  assert.equal(res.body.includes(Buffer.from('SQLite format')), false);
  assert.equal(res.body.includes(Buffer.from('new.person@kpis.ac.th')), false);

  const file = path.join(outDir, 'portal-test.kpisbak');
  fs.writeFileSync(file, res.body);
  const out = path.join(outDir, 'restored.db');
  const result = restoreBackup(file, { key: ENC, out });
  assert.equal(result.accounts, db.readStudents().length);

  const Database = require('better-sqlite3');
  const copy = new Database(out, { readonly: true });
  assert.ok(copy.prepare("SELECT 1 FROM students WHERE email = 'new.person@kpis.ac.th'").get());
  assert.equal(copy.prepare('SELECT COUNT(*) FROM sessions').pluck().get(), 0, 'sign-in sessions are left out of the copy');
  copy.close();

  assert.throws(() => restoreBackup(file, { key: ENC, out }), /already exists/);
  assert.throws(() => restoreBackup(file, { key: crypto.randomBytes(32).toString('hex'), out, force: true }), /key is wrong/);
  const damaged = Buffer.from(res.body);
  damaged[damaged.length - 1] ^= 1;
  fs.writeFileSync(file, damaged);
  assert.throws(() => restoreBackup(file, { key: ENC, out, force: true }), /damaged/);
});

test('uploaded photos and evidence are listed and can be copied, nothing else', async () => {
  const { photo } = await studentWithReport();
  fs.mkdirSync(path.join(dataDir, 'uploads', 'club-logos'), { recursive: true });
  fs.writeFileSync(path.join(dataDir, 'uploads', 'club-logos', 'logo.png'), PNG);

  const list = (await asScript(request(app).get('/api/backup/files'))).body;
  const paths = list.files.map((f) => f.path);
  assert.ok(paths.includes('uploads/club-logos/logo.png'));
  assert.ok(paths.includes(`cs-evidence/${photo.id}.png`));
  assert.ok(paths.every((p) => p.startsWith('uploads/') || p.startsWith('cs-evidence/')));

  const got = await asScript(request(app).get('/api/backup/file').query({ path: `cs-evidence/${photo.id}.png` })).buffer(true).parse(binary);
  assert.equal(got.status, 200);
  assert.deepEqual(got.body, PNG);

  for (const bad of ['portal.db', 'uploads/../portal.db', 'cs-evidence/../portal.db', 'uploads/..', 'uploads', '../portal.db', '/etc/passwd', 'uploads//club-logos/logo.png', 'uploads/club-logos/nope.png', 'uploads/club-logos']) {
    assert.equal((await asScript(request(app).get('/api/backup/file').query({ path: bad }))).status, 404, bad);
  }
});

test('the sheet rows carry the whole report and each student\'s totals', async () => {
  const { reports, students } = (await asScript(request(app).get('/api/backup/reports'))).body;
  const row = reports.find((r) => r.email === 'bee.backup@kpis.ac.th');
  assert.equal(row.student, 'Bee Backup');
  assert.equal(row.title, 'Beach clean-up');
  assert.equal(row.hours, 2.5);
  assert.equal(row.status, 'Waiting for approval');
  assert.equal(row.need, 'Plastic harms sea life.');
  assert.equal(row.reflection, 'I learned a lot.');
  assert.equal(row.unGoals, '14. Life Below Water');
  assert.equal(row.tasks, 'Cleaning (2.5)');
  assert.deepEqual(row.links, ['https://example.com/video']);
  assert.equal(row.evidence.length, 1);
  assert.match(row.evidence[0].path, /^cs-evidence\/.+\.png$/);
  assert.equal(row.evidence[0].name, 'beach.png');
  assert.equal(row.source, 'Report on the portal');

  const bee = students.find((s) => s.email === 'bee.backup@kpis.ac.th');
  assert.equal(bee.waiting, 2.5);
  assert.equal(bee.approved, 0);
  assert.ok(bee.target > 0);
});

test('the sheet lists the newest reports first, with Bangkok times', async () => {
  const all = db.readCsHours();
  const bee = all.find((e) => e.title === 'Beach clean-up');
  const studentId = bee.studentId;
  const base = { studentId, hours: 1, date: '2026-11-01', status: 'approved', note: '', updatedAt: '2026-11-01T00:00:00.000Z' };
  db.writeCsHours([
    ...all,
    // Sent in long ago but approved just now: it should be at the top.
    { ...base, id: 'old-approved-now', title: 'Old, approved now', createdAt: '2026-11-01T02:00:00.000Z', reviewedAt: '2099-01-01T23:30:00.000Z', reviewedBy: 'Coordinator' },
    { ...base, id: 'old-approved-old', title: 'Old, approved long ago', createdAt: '2026-11-02T02:00:00.000Z', reviewedAt: '2026-11-03T02:00:00.000Z', reviewedBy: 'Coordinator' },
  ]);
  try {
    const { reports } = (await asScript(request(app).get('/api/backup/reports'))).body;
    assert.equal(reports[0].title, 'Old, approved now');
    // 23:30 UTC is 06:30 the next morning in Bangkok.
    assert.equal(reports[0].reviewedOn, '2099-01-02 06:30');
    assert.equal(reports[0].submittedOn, '2026-11-01 09:00');
    const at = (title) => reports.findIndex((r) => r.title === title);
    assert.ok(at('Beach clean-up') < at('Old, approved long ago'), 'a report sent in today is above one approved last month');
    assert.equal(reports.find((r) => r.title === 'Beach clean-up').reviewedOn, '');
    assert.ok(!('lastChange' in reports[0]));
  } finally {
    db.writeCsHours(all);
  }
});

test('each run is reported to the admin panel', async () => {
  assert.equal((await request(app).get('/api/admin/backup-status')).status, 401);

  await asScript(request(app).post('/api/backup/result')).send({ ok: false, message: 'Drive is full' });
  let status = (await (await admin()).get('/api/admin/backup-status')).body;
  assert.equal(status.configured, true);
  assert.equal(status.lastError, 'Drive is full');

  await asScript(request(app).post('/api/backup/result')).send({
    ok: true, savedFile: 'portal-2026-12-07-0915.kpisbak', filesLeft: 3,
    folderUrl: 'https://drive.google.com/drive/folders/abc', sheetUrl: 'javascript:alert(1)',
  });
  status = (await (await admin()).get('/api/admin/backup-status')).body;
  assert.equal(status.lastError, '');
  assert.equal(status.lastSavedFile, 'portal-2026-12-07-0915.kpisbak');
  assert.equal(status.filesLeft, 3);
  assert.equal(status.folderUrl, 'https://drive.google.com/drive/folders/abc');
  assert.equal(status.sheetUrl, '', 'only Google links are kept');
  assert.ok(status.lastSuccessAt && status.lastSavedAt);

  delete process.env.BACKUP_ENCRYPTION_KEY;
  assert.equal((await (await admin()).get('/api/admin/backup-status')).body.configured, false);
  assert.equal((await asScript(request(app).get('/api/backup/database'))).status, 503);
  process.env.BACKUP_ENCRYPTION_KEY = ENC;
});

test('an owner admin can download a locked copy, and start a Drive backup when the script is published', async () => {
  assert.equal((await request(app).get('/api/admin/backup/download')).status, 401);
  const res = await (await admin()).get('/api/admin/backup/download').buffer(true).parse(binary);
  assert.equal(res.status, 200);
  assert.match(res.headers['content-disposition'], /attachment; filename="portal-\d{4}-\d{2}-\d{2}-\d{4}\.kpisbak"/);
  const file = path.join(outDir, 'downloaded.kpisbak');
  fs.writeFileSync(file, res.body);
  assert.ok(restoreBackup(file, { key: ENC, out: path.join(outDir, 'downloaded.db') }).accounts > 0);
  assert.equal((await (await admin()).get('/api/admin/backup-status')).body.canDownload, true);

  // Not published yet.
  db.writeBackupStatus({ ...db.readBackupStatus(), webAppUrl: '' });
  const notYet = await (await admin()).post('/api/admin/backup/run');
  assert.equal(notYet.status, 409);
  assert.match(notYet.body.error, /not set up yet/);

  // A stand-in for the Google web app.
  const http = require('http');
  let sent = null;
  let answer = { ok: true, savedFile: 'portal-now.kpisbak' };
  const fake = http.createServer((req, res) => {
    let body = '';
    req.on('data', (c) => (body += c));
    req.on('end', () => {
      sent = JSON.parse(body);
      res.setHeader('Content-Type', 'application/json');
      res.end(typeof answer === 'string' ? answer : JSON.stringify(answer));
    });
  });
  await new Promise((r) => fake.listen(0, r));
  db.writeBackupStatus({ ...db.readBackupStatus(), webAppUrl: `http://localhost:${fake.address().port}/exec` });
  try {
    const ran = await (await admin()).post('/api/admin/backup/run');
    assert.equal(ran.status, 200, ran.text);
    assert.equal(ran.body.savedFile, 'portal-now.kpisbak');
    assert.deepEqual(sent, { key: KEY });

    answer = { ok: false, message: 'Drive is full' };
    const failed = await (await admin()).post('/api/admin/backup/run');
    assert.equal(failed.status, 502);
    assert.match(failed.body.error, /Drive is full/);

    answer = '<html>Sign in to Google</html>';
    const blocked = await (await admin()).post('/api/admin/backup/run');
    assert.equal(blocked.status, 502);
    assert.match(blocked.body.error, /Anyone/);
  } finally {
    fake.close();
  }
  assert.ok(db.listAuditLog({}).some((e) => e.action === 'backup.download'));
});
