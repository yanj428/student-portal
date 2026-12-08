const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const path = require('path');

const { initTestEnv } = require('./helpers/setup');
const dataDir = initTestEnv();

const request = require('supertest');
const app = require('../server/server');
const db = require('../server/db');
const { schoolToday } = require('../server/utils/csHours');

test.after(() => {
  db.close();
  fs.rmSync(dataDir, { recursive: true, force: true });
});

const PNG = Buffer.concat([Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]), Buffer.alloc(64)]);
const uploads = () => fs.readdirSync(path.join(dataDir, 'uploads', 'announcements'));
const daysFromToday = (n) => new Date(Date.parse(`${schoolToday()}T00:00:00Z`) + n * 86400000).toISOString().slice(0, 10);

let adminAgent;
async function admin() {
  if (!adminAgent) {
    adminAgent = request.agent(app);
    await adminAgent.post('/api/admin/login').send({ password: 'test-admin-pw' });
  }
  return adminAgent;
}

async function signedIn(email, firstName) {
  const created = await (await admin()).post('/api/admin/students').send({ firstName, lastName: 'Tester', email, grade: 'Grade 10' });
  assert.equal(created.status, 201, created.text);
  const agent = request.agent(app);
  await agent.post('/api/login').send({ email, password: created.body.password });
  await agent.post('/api/change-password').send({ currentPassword: created.body.password, newPassword: 'activepassword1' });
  return agent;
}

db.writeClubs([
  { id: 'club-bake', type: 'after-school', name: 'Baking Club', logoUrl: '/uploads/club-logos/bake.png', createdAt: new Date().toISOString() },
  { id: 'club-paws', type: 'community-service', name: 'Paws Club', createdAt: new Date().toISOString() },
  { id: 'club-chess', type: 'after-school', name: 'Chess Club', createdAt: new Date().toISOString() },
]);

let both; // leads Baking and Paws
let coLeader; // leads Baking only
let reader; // leads nothing

test.before(async () => {
  both = await signedIn('both.lead@kpis.ac.th', 'Bo');
  coLeader = await signedIn('co.lead@kpis.ac.th', 'Cora');
  reader = await signedIn('just.reading@kpis.ac.th', 'Rae');
  for (const [email, clubId] of [['both.lead@kpis.ac.th', 'club-bake'], ['both.lead@kpis.ac.th', 'club-paws'], ['co.lead@kpis.ac.th', 'club-bake']]) {
    assert.equal((await (await admin()).post('/api/admin/club-leaders').send({ email, clubId })).status, 201);
  }
});

function clubPost(agent, fields, { image, method = 'post', id } = {}) {
  let req = agent[method](id ? `/api/my-club/posts/${id}` : '/api/my-club/posts');
  for (const [k, v] of Object.entries(fields)) req = req.field(k, v);
  if (image) req = req.attach('image', image, 'poster.png');
  return req;
}

const sale = (fields = {}) => ({
  clubId: 'club-bake', kind: 'sale', theme: 'green', title: 'Christmas cookie sale', body: 'Fresh cookies at lunch!',
  eventDay: daysFromToday(3), eventTime: '12:00 - 12:45', location: 'Canteen', price: '30 THB', linkUrl: 'forms.gle/cookies', linkLabel: 'Pre-order', ...fields,
});

test('a leader of two clubs picks one; a leader of one goes straight in', async () => {
  const picker = await both.get('/my-club');
  assert.equal(picker.status, 200);
  assert.doesNotMatch(picker.text, /data-club-id=/);
  assert.match(picker.text, /href="\/my-club\?club=club-bake"/);
  assert.match(picker.text, /href="\/my-club\?club=club-paws"/);
  assert.doesNotMatch(picker.text, /Chess Club/);

  assert.match((await both.get('/my-club?club=club-paws')).text, /data-club-id="club-paws"/);
  assert.equal((await both.get('/my-club?club=club-chess')).headers.location, '/my-club');
  assert.match((await coLeader.get('/my-club')).text, /data-club-id="club-bake"/);
  // A club they do not lead: they just get their own.
  assert.match((await coLeader.get('/my-club?club=club-paws')).text, /data-club-id="club-bake"/);
});

test('only a club\'s leaders post for it, and bad posts are refused with no picture left behind', async () => {
  const before = uploads().length;
  assert.equal((await clubPost(reader, sale())).status, 403);
  assert.equal((await clubPost(coLeader, sale({ clubId: 'club-paws' }), { image: PNG })).status, 403);
  assert.equal((await clubPost(both, sale({ clubId: 'club-chess' }))).status, 403);
  for (const [label, bad] of [
    ['no title', sale({ title: ' ' })],
    ['no message', sale({ body: '' })],
    ['unknown kind', sale({ kind: 'party' })],
    ['unknown colour', sale({ theme: 'neon' })],
    ['bad date', sale({ eventDay: '20-12-2026' })],
    ['ends before the day', sale({ showUntil: daysFromToday(1) })],
    ['long price', sale({ price: 'x'.repeat(41) })],
    ['bad link', sale({ linkUrl: 'javascript:alert(1)' })],
  ]) {
    const res = await clubPost(both, bad, { image: PNG });
    assert.equal(res.status, 400, label);
  }
  assert.equal(uploads().length, before);
  assert.equal((await request(app).post('/api/my-club/posts').field('title', 'x')).status, 401);
});

test('a club post shows to students with its club, kind, colour and details', async () => {
  const created = await clubPost(both, sale(), { image: PNG });
  assert.equal(created.status, 201, created.text);
  const saved = created.body.post;
  assert.equal(saved.host.name, 'Baking Club');
  assert.equal(saved.host.logoUrl, '/uploads/club-logos/bake.png');
  assert.equal(saved.postedByName, 'Bo Tester');
  assert.equal(saved.linkUrl, 'https://forms.gle/cookies');
  assert.match(saved.imageUrl, /^\/uploads\/announcements\//);

  const all = (await reader.get('/api/announcements')).body.announcements;
  const seen = all.find((a) => a.id === saved.id);
  assert.ok(seen, 'students see the post');
  assert.equal(seen.kind, 'sale');
  assert.equal(seen.theme, 'green');
  assert.equal(seen.price, '30 THB');
  assert.equal(seen.location, 'Canteen');
  assert.equal(seen.host.type, 'club');

  const mine = (await reader.get('/api/announcements?club=club-bake')).body.announcements;
  assert.deepEqual(mine.map((a) => a.id), [saved.id]);
  assert.equal((await reader.get('/api/announcements?club=club-paws')).body.announcements.length, 0);

  // The leader's own list is per club they lead.
  const own = (await both.get('/api/my-club/posts')).body.posts;
  assert.ok(own.some((p) => p.id === saved.id));
  assert.equal((await reader.get('/api/my-club/posts')).status, 403);
});

test('a post stops showing to students after its last day, but its club still sees it', async () => {
  const old = (await clubPost(both, sale({ title: 'Last week\'s meeting', kind: 'meeting', eventDay: daysFromToday(-3), showUntil: daysFromToday(-1), price: '' }))).body.post;
  const lastDayToday = (await clubPost(both, sale({ title: 'Today only', eventDay: schoolToday(), showUntil: '' }))).body.post;
  const noDate = (await clubPost(both, sale({ title: 'Join us any time', kind: 'news', eventDay: '', showUntil: '' }))).body.post;

  const ids = (await reader.get('/api/announcements')).body.announcements.map((a) => a.id);
  assert.ok(!ids.includes(old.id), 'an ended post is hidden');
  assert.ok(ids.includes(lastDayToday.id), 'a post shows through its last day');
  assert.ok(ids.includes(noDate.id), 'a post with no date stays');

  const own = (await both.get('/api/my-club/posts')).body.posts.find((p) => p.id === old.id);
  assert.equal(own.ended, true);
  const forAdmin = (await (await admin()).get('/api/admin/announcements')).body.announcements.find((a) => a.id === old.id);
  assert.equal(forAdmin.ended, true);
});

test('any leader of the club edits or deletes its posts; nobody else can', async () => {
  const created = (await clubPost(both, sale({ title: 'Hoodie sale' }), { image: PNG })).body.post;
  const file = path.join(dataDir, 'uploads', 'announcements', path.basename(created.imageUrl));

  const edited = await clubPost(coLeader, sale({ title: 'Hoodie sale: last chance', theme: 'purple', removeImage: 'true' }), { method: 'put', id: created.id });
  assert.equal(edited.status, 200, edited.text);
  assert.equal(edited.body.post.title, 'Hoodie sale: last chance');
  assert.equal(edited.body.post.theme, 'purple');
  assert.equal(edited.body.post.imageUrl, '');
  assert.equal(edited.body.post.host.clubId, 'club-bake', 'the club cannot be changed');
  await new Promise((r) => setTimeout(r, 50));
  assert.equal(fs.existsSync(file), false);

  // A Paws Club post: the Baking-only co-leader cannot touch it.
  const paws = (await clubPost(both, sale({ clubId: 'club-paws', title: 'Dog walk' }))).body.post;
  assert.equal((await clubPost(coLeader, sale({ title: 'Mine now' }), { method: 'put', id: paws.id })).status, 404);
  assert.equal((await coLeader.delete(`/api/my-club/posts/${paws.id}`)).status, 404);

  // Nor can a leader change a Student Council post.
  const stuco = (await (await admin()).post('/api/admin/announcements').field('title', 'Assembly').field('body', 'Friday.')).body.announcement;
  assert.equal((await clubPost(both, sale(), { method: 'put', id: stuco.id })).status, 404);
  assert.equal((await both.delete(`/api/my-club/posts/${stuco.id}`)).status, 404);

  assert.equal((await coLeader.delete(`/api/my-club/posts/${created.id}`)).status, 200);
  assert.equal((await coLeader.delete(`/api/my-club/posts/${created.id}`)).status, 404);
  const actions = db.listAuditLog({}).map((e) => e.action);
  assert.ok(['club_post.create', 'club_post.update', 'club_post.delete'].every((a) => actions.includes(a)));
});

test('the Student Council can remove a club post, and a deleted club\'s posts disappear', async () => {
  const created = (await clubPost(both, sale({ clubId: 'club-paws', title: 'Too much' }))).body.post;
  assert.equal((await (await admin()).delete(`/api/admin/announcements/${created.id}`)).status, 200);
  assert.ok(!(await reader.get('/api/announcements')).body.announcements.some((a) => a.id === created.id));

  const paws = (await clubPost(both, sale({ clubId: 'club-paws', title: 'Still here?' }))).body.post;
  db.writeClubs(db.readClubs().filter((c) => c.id !== 'club-paws'));
  assert.ok(!(await reader.get('/api/announcements')).body.announcements.some((a) => a.id === paws.id));
});

test('a custom post carries the leader\'s own label and icon', async () => {
  for (const [label, bad] of [
    ['no label', sale({ kind: 'custom', customLabel: '' })],
    ['long label', sale({ kind: 'custom', customLabel: 'x'.repeat(25) })],
    ['unknown icon', sale({ kind: 'custom', customLabel: 'Tryouts', customIcon: 'bomb' })],
  ]) {
    assert.equal((await clubPost(both, bad)).status, 400, label);
  }
  const made = await clubPost(both, sale({ kind: 'custom', customLabel: 'Tryouts', customIcon: 'trophy', title: 'Robotics tryouts', price: '' }));
  assert.equal(made.status, 201, made.text);
  assert.equal(made.body.post.customLabel, 'Tryouts');
  assert.equal(made.body.post.customIcon, 'trophy');
  const seen = (await reader.get('/api/announcements')).body.announcements.find((a) => a.id === made.body.post.id);
  assert.equal(seen.kind, 'custom');
  assert.equal(seen.customLabel, 'Tryouts');

  // No icon picked: the first one. Another kind drops the custom label.
  assert.equal((await clubPost(both, sale({ kind: 'custom', customLabel: 'Workshop' }))).body.post.customIcon, 'sparkle');
  const plain = (await clubPost(both, sale({ kind: 'meeting', customLabel: 'Ignored' }))).body.post;
  assert.equal(plain.customLabel, '');
});

test('a post can have the leader\'s own colour', async () => {
  for (const bad of ['', 'red', '#12345', '#12345g', 'url(x)']) {
    assert.equal((await clubPost(both, sale({ theme: 'custom', themeColor: bad }))).status, 400, `colour "${bad}"`);
  }
  const made = await clubPost(both, sale({ theme: 'custom', themeColor: '#FF66AA' }));
  assert.equal(made.status, 201, made.text);
  assert.equal(made.body.post.theme, 'custom');
  assert.equal(made.body.post.themeColor, '#ff66aa');
  // Another colour forgets the custom one.
  const edited = await clubPost(both, sale({ theme: 'teal', themeColor: '#ff66aa' }), { method: 'put', id: made.body.post.id });
  assert.equal(edited.body.post.themeColor, '');
});
