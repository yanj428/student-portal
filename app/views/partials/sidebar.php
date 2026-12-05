<?php $badges = $navBadges ?? ['replies' => 0, 'waiting' => 0]; ?>
    <!-- Sidebar -->
    <aside class="sidebar">
      <div class="brand">
        <div class="brand-icon">
          <img src="assets/kpis-logo.png" alt="KPIS International School crest" />
        </div>
        <div class="brand-text">
          <span class="brand-name">KPIS</span>
          <span class="brand-sub">International School</span>
        </div>
      </div>

      <nav class="nav">
        <a href="/" class="nav-item<?= $activePage === 'home' ? ' active' : '' ?>" data-page="home">
          <span class="nav-icon">
            <svg viewBox="0 0 24 24" fill="none"><path d="M3 11L12 4L21 11" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/><path d="M5 9.5V20C5 20.6 5.4 21 6 21H18C18.6 21 19 20.6 19 20V9.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/><path d="M9.5 21V14C9.5 13.4 9.9 13 10.5 13H13.5C14.1 13 14.5 13.4 14.5 14V21" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>
          </span>
          <span>Home</span>
        </a>
        <p class="nav-group">Today</p>
        <a href="/announcements" class="nav-item<?= $activePage === 'announcements' ? ' active' : '' ?>" data-page="announcements">
          <span class="nav-icon">
            <svg viewBox="0 0 24 24" fill="none"><path d="M3 10V14C3 14.6 3.4 15 4 15H6.5L13 19V5L6.5 9H4C3.4 9 3 9.4 3 10Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><path d="M17.5 9.5C18.5 10.6 18.5 13.4 17.5 14.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/><path d="M20 7C22 9.5 22 14.5 20 17" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
          </span>
          <span>Announcements</span>
        </a>
        <a href="/upcoming-events" class="nav-item<?= $activePage === 'upcoming-events' ? ' active' : '' ?>" data-page="upcoming-events">
          <span class="nav-icon">
            <svg viewBox="0 0 24 24" fill="none"><rect x="3" y="4" width="18" height="17" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M3 9H21" stroke="currentColor" stroke-width="1.8"/><path d="M8 2V5M16 2V5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/><path d="M9 15L11 17L15 13" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
          </span>
          <span>Upcoming Events</span>
        </a>
        <a href="/lunch-schedule" class="nav-item<?= $activePage === 'lunch-schedule' ? ' active' : '' ?>" data-page="lunch-schedule">
          <span class="nav-icon">
            <svg viewBox="0 0 24 24" fill="none"><path d="M6 3V11" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/><path d="M4 3V8C4 9.1 4.9 10 6 10C7.1 10 8 9.1 8 8V3" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/><path d="M6 11V21" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/><path d="M18 3C15.8 3 14 5.5 14 8.5C14 10.5 15 11 15.5 11.5C16 12 16 12.5 16 13V21" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
          </span>
          <span>Lunch Schedule</span>
        </a>
        <a href="/school-calendar" class="nav-item<?= $activePage === 'school-calendar' ? ' active' : '' ?>" data-page="school-calendar">
          <span class="nav-icon">
            <svg viewBox="0 0 24 24" fill="none"><rect x="3" y="4" width="18" height="17" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M3 9H21" stroke="currentColor" stroke-width="1.8"/><path d="M8 2V5M16 2V5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
          </span>
          <span>School Calendar</span>
        </a>
        <p class="nav-group">Get involved</p>
        <a href="/clubs" class="nav-item<?= $activePage === 'clubs' ? ' active' : '' ?>" data-page="clubs">
          <span class="nav-icon">
            <svg viewBox="0 0 24 24" fill="none"><path d="M12 3L14.5 8.5L20.5 9.2L16 13.2L17.3 19.2L12 16L6.7 19.2L8 13.2L3.5 9.2L9.5 8.5L12 3Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>
          </span>
          <span>Clubs</span>
        </a>
        <a href="/community-service" class="nav-item<?= $activePage === 'community-service' ? ' active' : '' ?>" data-page="community-service">
          <span class="nav-icon">
            <svg viewBox="0 0 24 24" fill="none"><path d="M12 21C12 21 4 15.5 4 9.8C4 7.1 6.1 5 8.7 5C10 5 11.2 5.6 12 6.6C12.8 5.6 14 5 15.3 5C17.9 5 20 7.1 20 9.8C20 15.5 12 21 12 21Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>
          </span>
          <span>Community Service</span>
<?php if ($badges['replies']): ?>          <span class="nav-badge" title="New replies from Ms. Gia"><?= e($badges['replies']) ?><span class="sr-only"> new</span></span>
<?php endif ?>        </a>
<?php if (!empty($ledClubs)): ?>
        <a href="/club-events" class="nav-item<?= $activePage === 'club-events' ? ' active' : '' ?>" data-page="club-events">
          <span class="nav-icon">
            <svg viewBox="0 0 24 24" fill="none"><rect x="3" y="4" width="18" height="17" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M3 9H21M8 2V5M16 2V5M12 12.5V17.5M9.5 15H14.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
          </span>
          <span>My Club Events</span>
        </a>
<?php endif ?>
<?php if ($student['csCoordinator']): ?>
        <a href="/service-hours" class="nav-item<?= $activePage === 'service-hours' ? ' active' : '' ?>" data-page="service-hours">
          <span class="nav-icon">
            <svg viewBox="0 0 24 24" fill="none"><rect x="4" y="3" width="16" height="18" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M9 11L11 13L15 9" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
          </span>
          <span>Service Hours</span>
          <span class="nav-badge" id="nav-hours-badge" title="Reports waiting for approval"<?= $badges['waiting'] ? '' : ' hidden' ?>><?= e($badges['waiting']) ?></span>
        </a>
<?php endif ?>
        <a href="/student-voice" class="nav-item<?= $activePage === 'student-voice' ? ' active' : '' ?>" data-page="student-voice">
          <span class="nav-icon">
            <svg viewBox="0 0 24 24" fill="none"><path d="M4 5C4 3.9 4.9 3 6 3H18C19.1 3 20 3.9 20 5V13C20 14.1 19.1 15 18 15H9L5 19V15H6C4.9 15 4 14.1 4 13V5Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>
          </span>
          <span>Student Voice</span>
        </a>
        <p class="nav-group">Resources</p>
        <a href="/quick-links" class="nav-item<?= $activePage === 'quick-links' ? ' active' : '' ?>" data-page="quick-links">
          <span class="nav-icon">
            <svg viewBox="0 0 24 24" fill="none"><path d="M9.5 14.5L14.5 9.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/><path d="M11 7.5L12.2 6.3C13.5 5 15.6 5 16.9 6.3C18.2 7.6 18.2 9.7 16.9 11L15.7 12.2" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/><path d="M13 16.5L11.8 17.7C10.5 19 8.4 19 7.1 17.7C5.8 16.4 5.8 14.3 7.1 13L8.3 11.8" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
          </span>
          <span>Quick Links</span>
        </a>
        <a href="/meet-council" class="nav-item<?= $activePage === 'meet-council' ? ' active' : '' ?>" data-page="meet-council">
          <span class="nav-icon">
            <svg viewBox="0 0 24 24" fill="none"><circle cx="8.5" cy="8" r="3" stroke="currentColor" stroke-width="1.8"/><circle cx="17" cy="9.5" r="2.3" stroke="currentColor" stroke-width="1.8"/><path d="M3 20C3 16.7 5.5 14 8.5 14C11.5 14 14 16.7 14 20" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/><path d="M14.5 14.3C17.2 14.6 19.3 16.9 19.3 19.7" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
          </span>
          <span>Meet Your Council</span>
        </a>
      </nav>

      <p class="sidebar-credit">Designed and maintained by the <strong>KPIS Student Council</strong></p>
    </aside>

<?= $include('partials/tabbar') ?>
