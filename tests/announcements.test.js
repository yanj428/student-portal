const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const path = require('path');

const { initTestEnv } = require('./helpers/setup');
const dataDir = initTestEnv();

const request = require('supertest');
const app = require('../server/server');
const db = require('../server/db');

test.after(() => {
  db.close();
  fs.rmSync(dataDir, { recursive: true, force: true });
});

const PNG = Buffer.concat([Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]), Buffer.alloc(64)]);

let adminAgent;
async function admin() {
  if (!adminAgent) {
    adminAgent = request.agent(app);
    await adminAgent.post('/api/admin/login').send({ password: 'test-admin-pw' });
  }
  return adminAgent;
}

async function student() {
  const created = await (await admin()).post('/api/admin/students').send({ firstName: 'Ann', lastName: 'Reader', email: 'ann.reader@kpis.ac.th', grade: 'Grade 8' });
  const agent = request.agent(app);
  await agent.post('/api/login').send({ email: 'ann.reader@kpis.ac.th', password: created.body.password });
  await agent.post('/api/change-password').send({ currentPassword: created.body.password, newPassword: 'activepassword1' });
  return agent;
}

const post = async (fields, image) => {
  let req = (await admin()).post('/api/admin/announcements');
  for (const [k, v] of Object.entries(fields)) req = req.field(k, v);
  if (image) req = req.attach('image', image, 'poster.png');
  return req;
};

test('the Student Council posts announcements that students read, pinned first', async () => {
  const first = await post({ title: 'Spirit Week', body: 'Wear red on Monday.\nBlue on Tuesday.' }, PNG);
  assert.equal(first.status, 201, first.text);
  assert.match(first.body.announcement.imageUrl, /^\/uploads\/announcements\/.+\.png$/);
  assert.ok(fs.existsSync(path.join(dataDir, 'uploads', 'announcements', path.basename(first.body.announcement.imageUrl))));

  const pinned = await post({ title: 'Assembly moved', body: 'Now on Friday.', pinned: 'true', linkUrl: 'forms.gle/abc', linkLabel: 'Sign up' });
  assert.equal(pinned.status, 201, pinned.text);
  assert.equal(pinned.body.announcement.linkUrl, 'https://forms.gle/abc');
  const latest = await post({ title: 'Bake sale', body: 'Friday lunch.' });

  const agent = await student();
  const list = (await agent.get('/api/announcements')).body.announcements;
  assert.deepEqual(list.map((a) => a.title), ['Assembly moved', 'Bake sale', 'Spirit Week']);
  assert.equal(list[2].body, 'Wear red on Monday.\nBlue on Tuesday.');

  assert.equal((await request(app).get('/api/announcements')).status, 401);
  assert.equal((await agent.post('/api/admin/announcements').field('title', 'x').field('body', 'y')).status, 401);
  assert.equal(latest.status, 201);
});

test('bad announcements are refused and leave no picture behind', async () => {
  const before = fs.readdirSync(path.join(dataDir, 'uploads', 'announcements')).length;
  assert.equal((await post({ title: '', body: 'x' }, PNG)).status, 400);
  assert.equal((await post({ title: 'x', body: '' })).status, 400);
  assert.equal((await post({ title: 'x'.repeat(121), body: 'x' })).status, 400);
  assert.equal((await post({ title: 'x', body: 'x', linkUrl: 'javascript:alert(1)' })).status, 400);
  assert.equal((await post({ title: 'x', body: 'x' }, Buffer.from('<html>'))).status, 400);
  assert.equal(fs.readdirSync(path.join(dataDir, 'uploads', 'announcements')).length, before);
});

test('editing and removing an announcement tidies up its picture', async () => {
  const created = (await post({ title: 'Old title', body: 'Body' }, PNG)).body.announcement;
  const file = path.join(dataDir, 'uploads', 'announcements', path.basename(created.imageUrl));

  const edited = await (await admin()).put(`/api/admin/announcements/${created.id}`).field('title', 'New title').field('body', 'Body').field('pinned', 'true').field('removeImage', 'true');
  assert.equal(edited.status, 200, edited.text);
  assert.equal(edited.body.announcement.title, 'New title');
  assert.equal(edited.body.announcement.imageUrl, '');
  assert.equal(edited.body.announcement.pinned, true);
  await new Promise((r) => setTimeout(r, 50));
  assert.equal(fs.existsSync(file), false);

  assert.equal((await (await admin()).delete(`/api/admin/announcements/${created.id}`)).status, 200);
  assert.equal((await (await admin()).delete(`/api/admin/announcements/${created.id}`)).status, 404);
  const log = db.listAuditLog({}).map((e) => e.action);
  assert.ok(log.includes('announcement.create') && log.includes('announcement.update') && log.includes('announcement.delete'));
});
