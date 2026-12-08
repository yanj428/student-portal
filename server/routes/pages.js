const express = require('express');
const db = require('../db');
const { requireStudentPage } = require('../middleware/pageAuth');
const { WIDGETS, JUMP_TILES, resolveLayout } = require('../utils/homeLayout');
const { NAV_ITEMS } = require('../utils/navItems');
const { logsServiceHours, schoolToday } = require('../utils/csHours');
const { listAnnouncements } = require('./announcements');
const { ledClubs } = require('../utils/clubLeaders');

const router = express.Router();

const PAGES = [
  { paths: ['/'], view: 'pages/home' },
  { paths: ['/announcements'], view: 'pages/announcements' },
  { paths: ['/upcoming-events'], view: 'pages/upcoming-events' },
  { paths: ['/community-service'], view: 'pages/community-service' },
  { paths: ['/lunch-schedule'], view: 'pages/lunch-schedule' },
  { paths: ['/student-voice'], view: 'pages/student-voice' },
  { paths: ['/school-calendar'], view: 'pages/school-calendar' },
  { paths: ['/clubs'], view: 'pages/clubs' },
  { paths: ['/quick-links'], view: 'pages/quick-links' },
  { paths: ['/meet-council'], view: 'pages/meet-council' },
];

for (const { paths, view } of PAGES) {
  router.get(paths, requireStudentPage, (req, res) => {
    let extra = {};
    if (view === 'pages/home') extra = { homeWidgets: WIDGETS, jumpTiles: JUMP_TILES, navItems: NAV_ITEMS, homeLayout: resolveLayout(db.getHomeLayout(res.locals.student.id)), logsHours: logsServiceHours(res.locals.student.grade) };
    if (view === 'pages/community-service') extra = { logsHours: logsServiceHours(res.locals.student.grade) };
    res.render(view, { student: res.locals.student, ...extra });
  });
}

// The community service project report form (new, or ?id= to fix one).
router.get('/service-report', requireStudentPage, (req, res) => {
  if (!logsServiceHours(res.locals.student.grade)) return res.redirect('/community-service');
  res.render('pages/service-report', { student: res.locals.student });
});

// My Club: club leaders post their club's news (fundraisers, sales, meetings,
// reminders) and its community service events. A leader of several clubs
// first picks one; ?club= opens it. (The page used to be /club-events.)
router.get('/my-club', requireStudentPage, (req, res) => {
  // The full club records (the page's ledClubs has only ids and names).
  const led = ledClubs(res.locals.student.id).sort((a, b) => a.name.localeCompare(b.name));
  if (!led.length) return res.redirect('/community-service');
  const wanted = typeof req.query.club === 'string' ? req.query.club : '';
  const club = led.length === 1 ? led[0] : led.find((c) => c.id === wanted);
  if (wanted && !club) return res.redirect('/my-club');
  res.render('pages/my-club', {
    student: res.locals.student,
    ledClubs: led,
    club: club ? { id: club.id, name: club.name, logoUrl: club.logoUrl || '', type: clubTypeLabel(club) } : null,
    clubSummaries: club ? [] : clubSummaries(led),
  });
});
router.get('/club-events', (req, res) => res.redirect(301, '/my-club'));

const clubTypeLabel = (club) => (club.type === 'community-service' ? 'Community service club' : 'After-school club');

// For the club picker: how many posts are showing and events coming up.
function clubSummaries(clubs) {
  const today = schoolToday();
  const events = db.readCsEvents();
  return clubs.map((c) => ({
    id: c.id,
    name: c.name,
    logoUrl: c.logoUrl || '',
    type: clubTypeLabel(c),
    posts: listAnnouncements({ clubId: c.id }).length,
    events: events.filter((e) => e.clubId === c.id && e.eventDay && e.eventDay >= today).length,
  }));
}

// Only the community service coordinator has this page; anyone else who
// follows a link to it lands on the ordinary Community Service page.
router.get('/service-hours', requireStudentPage, (req, res) => {
  if (!res.locals.student.csCoordinator) return res.redirect('/community-service');
  res.render('pages/service-hours', { student: res.locals.student });
});

module.exports = router;
