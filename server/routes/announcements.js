const express = require('express');
const crypto = require('crypto');

const db = require('../db');
const { requireAdmin, requireActiveStudent } = require('../middleware/auth');
const { csHoursLimiter } = require('../middleware/rateLimit');
const { validateOptionalUrl, normalizeUrl } = require('../utils/validateUrl');
const { deleteRoute } = require('../utils/routeHelpers');
const { ledClubs } = require('../utils/clubLeaders');
const { schoolToday } = require('../utils/csHours');
const { STUCO_HOST } = require('../utils/serviceEvents');
const { fullName } = require('../utils/studentName');
const { announcementImageUpload, ANNOUNCEMENT_IMAGE_SUBDIR, removeUpload, discardUpload } = require('../uploads');

// Announcement posts: a title, a message, and an optional picture and link.
// The Student Council posts them from the admin panel; club leaders post their
// own club's from the My Club page (fundraisers, sales, meetings, reminders),
// with a colour, a date and place, and a price. They sit on the Announcements
// page next to the weekly slide, the newest show on the home page, and each
// club's show in its box on the Clubs page. Pinned posts (StuCo pins) stay on
// top. A club post with a "show until" date, or an event day, stops showing to
// students after that day; its club still sees it.
const router = express.Router();

const LIMITS = { title: 120, body: 3000, linkLabel: 40, eventTime: 60, location: 120, price: 40, customLabel: 24 };
const KINDS = ['news', 'fundraiser', 'sale', 'meeting', 'reminder', 'event', 'custom'];
// A "custom" post has the leader's own label and one of these icons.
// Names of the line icons in public/post-card.js a custom post may use.
const CUSTOM_ICONS = ['sparkle', 'tree', 'palette', 'trophy', 'book', 'ball', 'music', 'cookie', 'ballot', 'bulb', 'leaf', 'heart'];
// Posts saved when these were emoji.
const OLD_EMOJI_ICONS = { '✨': 'sparkle', '🎄': 'tree', '🎨': 'palette', '🏆': 'trophy', '📚': 'book', '⚽': 'ball', '🎵': 'music', '🍪': 'cookie', '🗳️': 'ballot', '💡': 'bulb', '🌱': 'leaf', '❤️': 'heart' };
const iconName = (icon) => (CUSTOM_ICONS.includes(icon) ? icon : OLD_EMOJI_ICONS[icon] || CUSTOM_ICONS[0]);
const THEMES = ['auto', 'rose', 'orange', 'gold', 'green', 'teal', 'blue', 'purple', 'custom'];
// A "custom" colour is the leader's own pick, as #rrggbb.
const HEX_COLOUR = /^#[0-9a-f]{6}$/i;
const DAY = /^\d{4}-\d{2}-\d{2}$/;
const FIELD_NAMES = { title: 'title', body: 'message', linkLabel: 'button text', eventTime: 'time', location: 'place', price: 'price', customLabel: 'label' };

// The last day a post shows to students: its "show until" day, else its event
// day, else forever ('').
const lastDay = (a) => a.showUntil || a.eventDay || '';
const isEnded = (a, today = schoolToday()) => !!lastDay(a) && lastDay(a) < today;

function hostOf(a, clubs) {
  if (!a.clubId) return { type: 'stuco', clubId: '', name: STUCO_HOST.name, logoUrl: STUCO_HOST.logoUrl };
  const club = clubs.get(a.clubId);
  return { type: 'club', clubId: a.clubId, name: club ? club.name : a.clubName || 'A club', logoUrl: club ? club.logoUrl || '' : '' };
}

function publicAnnouncement(a, clubs = clubMap(), today = schoolToday()) {
  return {
    id: a.id,
    title: a.title,
    body: a.body,
    imageUrl: a.imageUrl || '',
    linkUrl: a.linkUrl || '',
    linkLabel: a.linkLabel || '',
    pinned: !!a.pinned,
    kind: a.kind || 'news',
    customLabel: a.kind === 'custom' ? a.customLabel || '' : '',
    customIcon: a.kind === 'custom' ? iconName(a.customIcon) : '',
    theme: a.theme || 'auto',
    themeColor: a.theme === 'custom' ? a.themeColor || '' : '',
    eventDay: a.eventDay || '',
    eventTime: a.eventTime || '',
    location: a.location || '',
    price: a.price || '',
    showUntil: a.showUntil || '',
    ended: isEnded(a, today),
    host: hostOf(a, clubs),
    postedByName: a.postedByName || '',
    createdAt: a.createdAt,
    updatedAt: a.updatedAt || a.createdAt,
  };
}

const clubMap = () => new Map(db.readClubs().map((c) => [c.id, c]));

// Pinned first, then newest first.
function sorted(items) {
  return [...items].sort((a, b) => (b.pinned ? 1 : 0) - (a.pinned ? 1 : 0) || b.createdAt.localeCompare(a.createdAt));
}

// What students see: every post that has not ended, or one club's posts.
function listAnnouncements({ clubId = '' } = {}) {
  const clubs = clubMap();
  const today = schoolToday();
  return sorted(db.readAnnouncements())
    // A deleted club's posts go with it.
    .filter((a) => !isEnded(a, today) && (!a.clubId || clubs.has(a.clubId)) && (!clubId || a.clubId === clubId))
    .map((a) => publicAnnouncement(a, clubs, today));
}

router.get('/api/announcements', requireActiveStudent, (req, res) => {
  const clubId = typeof req.query.club === 'string' ? req.query.club : '';
  res.json({ announcements: listAnnouncements({ clubId }) });
});

// Admins see everything, ended club posts included, so they can tidy up.
router.get('/api/admin/announcements', requireAdmin, (req, res) => {
  const clubs = clubMap();
  const today = schoolToday();
  res.json({ announcements: sorted(db.readAnnouncements()).map((a) => publicAnnouncement(a, clubs, today)) });
});

// Returns { fields } or { error }. The form is sent as multipart (for the
// picture), so every value arrives as a string. `forClub` adds what a club
// post has on top: its kind, colour, date, place, price and last day.
function readFields(body, { forClub = false } = {}) {
  const b = body || {};
  const text = (key) => (typeof b[key] === 'string' ? b[key].trim() : '');
  const fields = { title: text('title'), body: text('body'), linkUrl: text('linkUrl'), linkLabel: text('linkLabel') };
  if (forClub) {
    Object.assign(fields, {
      kind: text('kind') || 'news',
      customLabel: text('customLabel'),
      customIcon: text('customIcon'),
      theme: text('theme') || 'auto',
      themeColor: text('themeColor').toLowerCase(),
      eventDay: text('eventDay'),
      eventTime: text('eventTime'),
      location: text('location'),
      price: text('price'),
      showUntil: text('showUntil'),
    });
  } else {
    fields.pinned = b.pinned === 'true';
  }
  if (!fields.title) return { error: 'Please give the post a title.' };
  if (!fields.body) return { error: 'Please write the message.' };
  for (const key of Object.keys(LIMITS)) {
    if (fields[key] !== undefined && fields[key].length > LIMITS[key]) return { error: `The ${FIELD_NAMES[key]} must be ${LIMITS[key]} characters or fewer.` };
  }
  if (forClub) {
    if (!KINDS.includes(fields.kind)) return { error: 'Please pick what kind of post this is.' };
    if (fields.kind === 'custom') {
      if (!fields.customLabel) return { error: 'Please type a label for your custom post, e.g. "Tryouts".' };
      if (!fields.customIcon) fields.customIcon = CUSTOM_ICONS[0];
      if (!CUSTOM_ICONS.includes(fields.customIcon)) return { error: 'Please pick one of the icons.' };
    } else {
      fields.customLabel = '';
      fields.customIcon = '';
    }
    if (!THEMES.includes(fields.theme)) return { error: 'Please pick one of the colours.' };
    if (fields.theme === 'custom') {
      if (!HEX_COLOUR.test(fields.themeColor)) return { error: 'Please pick your colour from the colour picker.' };
    } else {
      fields.themeColor = '';
    }
    for (const key of ['eventDay', 'showUntil']) {
      if (fields[key] && (!DAY.test(fields[key]) || Number.isNaN(Date.parse(`${fields[key]}T00:00:00Z`)))) return { error: 'Please pick the date from the calendar.' };
    }
    if (fields.eventDay && fields.showUntil && fields.showUntil < fields.eventDay) return { error: '"Show until" cannot be before the day itself.' };
  }
  if (fields.linkUrl) {
    // "forms.gle/abc" pasted without https:// still works.
    if (!/^[a-z][a-z0-9+.-]*:/i.test(fields.linkUrl)) fields.linkUrl = `https://${fields.linkUrl}`;
    const error = validateOptionalUrl(fields.linkUrl, { fieldName: 'Link', allowHttp: true });
    if (error) return { error };
    fields.linkUrl = normalizeUrl(fields.linkUrl);
  } else {
    fields.linkLabel = '';
  }
  return { fields };
}

// Runs the picture upload, then `handler(req, res, fields)`; any error removes
// the picture that was just saved.
function withForm(handler, options) {
  return (req, res) => {
    announcementImageUpload.single('image')(req, res, (err) => {
      if (err) return res.status(400).json({ error: err.message || 'Could not upload the picture.' });
      const { fields, error } = readFields(req.body, options);
      if (error) {
        discardUpload(req);
        return res.status(400).json({ error });
      }
      handler(req, res, fields);
    });
  };
}

const imageUrlOf = (file) => `/uploads/${ANNOUNCEMENT_IMAGE_SUBDIR}/${file.filename}`;

// Saves an edit to `item`: the new fields, and a new or removed picture.
function applyEdit(req, items, item, fields) {
  const previousImage = item.imageUrl || '';
  Object.assign(item, fields, { updatedAt: new Date().toISOString() });
  if (req.file) item.imageUrl = imageUrlOf(req.file);
  else if (req.body.removeImage === 'true') item.imageUrl = '';
  db.writeAnnouncements(items);
  if ((item.imageUrl || '') !== previousImage) removeUpload(previousImage, ANNOUNCEMENT_IMAGE_SUBDIR);
}

// --- The Student Council (admin panel) ---------------------------------------

router.post('/api/admin/announcements', requireAdmin, withForm((req, res, fields) => {
  const now = new Date().toISOString();
  const item = {
    id: crypto.randomUUID(),
    ...fields,
    imageUrl: req.file ? imageUrlOf(req.file) : '',
    postedBy: req.session.adminUsername,
    createdAt: now,
    updatedAt: now,
  };
  db.writeAnnouncements([...db.readAnnouncements(), item]);
  db.logAuditEvent(req.session.adminUsername, 'announcement.create', { id: item.id, title: item.title });
  res.status(201).json({ announcement: publicAnnouncement(item) });
}));

router.put('/api/admin/announcements/:id', requireAdmin, withForm((req, res, fields) => {
  const items = db.readAnnouncements();
  const item = items.find((a) => a.id === req.params.id);
  if (!item) {
    discardUpload(req);
    return res.status(404).json({ error: 'Announcement not found.' });
  }
  applyEdit(req, items, item, fields);
  db.logAuditEvent(req.session.adminUsername, 'announcement.update', { id: item.id, title: item.title });
  res.json({ announcement: publicAnnouncement(item) });
}));

router.delete('/api/admin/announcements/:id', requireAdmin, (req, res, next) => {
  const item = db.readAnnouncements().find((a) => a.id === req.params.id);
  if (item) db.logAuditEvent(req.session.adminUsername, 'announcement.delete', { id: item.id, title: item.title, club: item.clubName || '' });
  next();
}, deleteRoute({
  read: db.readAnnouncements,
  write: db.writeAnnouncements,
  notFound: 'Announcement not found.',
  onRemoved: (a) => removeUpload(a.imageUrl, ANNOUNCEMENT_IMAGE_SUBDIR),
}));

// --- Club leaders (the My Club page) -----------------------------------------

function requireClubLeader(req, res, next) {
  requireActiveStudent(req, res, (err) => {
    if (err) return next(err);
    req.ledClubs = ledClubs(req.student.id);
    if (req.ledClubs.length === 0) return res.status(403).json({ error: 'Only club leaders can do this.' });
    next();
  });
}

const auditActor = (student) => `club leader ${student.email}`;

// Every post of the clubs this leader leads, ended ones too.
router.get('/api/my-club/posts', requireClubLeader, (req, res) => {
  const led = new Set(req.ledClubs.map((c) => c.id));
  const clubs = clubMap();
  const today = schoolToday();
  const posts = sorted(db.readAnnouncements().filter((a) => led.has(a.clubId))).map((a) => publicAnnouncement(a, clubs, today));
  res.json({ posts, today });
});

router.post('/api/my-club/posts', requireClubLeader, csHoursLimiter, withForm((req, res, fields) => {
  const club = req.ledClubs.find((c) => c.id === req.body.clubId);
  if (!club) {
    discardUpload(req);
    return res.status(403).json({ error: 'You can only post for a club you lead.' });
  }
  const now = new Date().toISOString();
  const item = {
    id: crypto.randomUUID(),
    ...fields,
    clubId: club.id,
    clubName: club.name,
    imageUrl: req.file ? imageUrlOf(req.file) : '',
    postedByStudentId: req.student.id,
    postedByName: fullName(req.student),
    createdAt: now,
    updatedAt: now,
  };
  db.writeAnnouncements([...db.readAnnouncements(), item]);
  db.logAuditEvent(auditActor(req.student), 'club_post.create', { id: item.id, title: item.title, club: club.name });
  res.status(201).json({ post: publicAnnouncement(item) });
}, { forClub: true }));

// A leader may change or remove any post of a club they lead (also one a
// co-leader wrote), but never a Student Council post.
function findLedPost(req) {
  const items = db.readAnnouncements();
  const item = items.find((a) => a.id === req.params.id && a.clubId && req.ledClubs.some((c) => c.id === a.clubId));
  return { items, item };
}

router.put('/api/my-club/posts/:id', requireClubLeader, csHoursLimiter, withForm((req, res, fields) => {
  const { items, item } = findLedPost(req);
  if (!item) {
    discardUpload(req);
    return res.status(404).json({ error: 'Post not found.' });
  }
  applyEdit(req, items, item, fields);
  db.logAuditEvent(auditActor(req.student), 'club_post.update', { id: item.id, title: item.title, club: item.clubName });
  res.json({ post: publicAnnouncement(item) });
}, { forClub: true }));

router.delete('/api/my-club/posts/:id', requireClubLeader, (req, res) => {
  const { items, item } = findLedPost(req);
  if (!item) return res.status(404).json({ error: 'Post not found.' });
  db.writeAnnouncements(items.filter((a) => a !== item));
  removeUpload(item.imageUrl, ANNOUNCEMENT_IMAGE_SUBDIR);
  db.logAuditEvent(auditActor(req.student), 'club_post.delete', { id: item.id, title: item.title, club: item.clubName });
  res.json({ ok: true });
});

module.exports = router;
module.exports.listAnnouncements = listAnnouncements;
module.exports.KINDS = KINDS;
module.exports.THEMES = THEMES;
module.exports.CUSTOM_ICONS = CUSTOM_ICONS;
