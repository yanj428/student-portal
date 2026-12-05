<!DOCTYPE html>
<html lang="en">
<head>
<?= $include('partials/head-links', ['pageTitle' => 'Announcements', 'pageCss' => 'announcements.css']) ?>
</head>
<body>
  <div class="app">
<?= $include('partials/sidebar', ['activePage' => 'announcements']) ?>
    <main class="main">
<?= $include('partials/topbar') ?>


      <section class="page-header">
        <h1>Announcements</h1>
      </section>

      <section class="slide-card">
        <div class="slide-card-head">
          <h2>This Week's Slide</h2>
          <span class="week-label" id="week-label" hidden></span>
        </div>
        <div class="slide-link-wrap" id="slide-link-wrap" hidden>
          <p class="slide-link-text">This week's announcements are shared as a Canva slide.</p>
          <a class="slide-link-btn" id="slide-link" href="#" target="_blank" rel="noopener noreferrer">Open this week's slide</a>
        </div>
        <div class="slide-embed" id="slide-embed" hidden>
          <div class="slide-embed-frame">
            <iframe id="slide-embed-frame" title="This week's slide" loading="lazy" allowfullscreen allow="fullscreen"></iframe>
          </div>
          <a class="slide-embed-open" id="slide-embed-open" href="#" target="_blank" rel="noopener noreferrer">Open the slide in a new tab</a>
        </div>
        <p class="slide-empty" id="slide-empty">No slide has been shared yet this week. Check back soon.</p>
      </section>

      <section class="archive-section">
        <h2 class="archive-heading">Archived Slides</h2>
        <div class="archive-list" id="archive-list">
          <p class="archive-empty" id="archive-empty">No older slides yet.</p>
        </div>
      </section>
    </main>
  </div>

  <script src="common.js"></script>
  <script src="announcements.js"></script>
</body>
</html>
