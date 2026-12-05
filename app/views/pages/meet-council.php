<!DOCTYPE html>
<html lang="en">
<head>
<?= $include('partials/head-links', ['pageTitle' => 'Meet Your Council', 'pageCss' => 'meet-council.css']) ?>
</head>
<body>
  <div class="app">
<?= $include('partials/sidebar', ['activePage' => 'meet-council']) ?>
    <main class="main">
<?= $include('partials/topbar') ?>


      <section class="page-header">
        <h1>Meet Your Council</h1>
      </section>

      <section class="council-page-section">
        <p class="council-page-empty" id="council-page-empty" hidden>Council members haven't been added yet. Check back soon.</p>
        <div class="council-tree" id="council-tree"></div>
      </section>

    </main>
  </div>

  <script src="common.js"></script>
  <script src="meet-council.js"></script>
</body>
</html>
