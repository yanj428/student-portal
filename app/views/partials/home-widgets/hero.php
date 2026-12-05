<section class="home-hero">
        <div class="home-hero-text">
<?php if ($options['showDate']): ?>
          <span class="home-hero-date" id="today-date"></span>
<?php endif ?>
          <h1 id="welcome-heading">Welcome back, <?= e($student['firstName']) ?>!</h1>
<?php if ($options['showButtons'] && $options['buttons']): ?>
          <div class="home-hero-actions" data-sortable="hero">
<?php foreach ($options['buttons'] as $i => $id):
    $b = $id === 'slide' ? ['href' => '/announcements', 'title' => "This week's slide", 'icon' => NavItems::ITEMS['announcements']['icon']] : (NavItems::ITEMS[$id] ?? null);
    if (!$b) continue; ?>
            <a class="home-pill <?= $i === 0 ? 'home-pill-light' : 'home-pill-outline' ?>" href="<?= e($b['href']) ?>"<?php if ($id === 'slide'): ?> id="hero-slide-link"<?php endif ?> data-item-id="<?= e($id) ?>"><?= $b['icon'] ?> <?= e($b['title']) ?></a>
<?php endforeach ?>
          </div>
<?php endif ?>
        </div>
<?php if ($options['showCrest']): ?>        <div class="home-hero-crest">
          <img src="assets/kpis-logo.png" alt="KPIS International School crest" />
        </div>
<?php endif ?>
      </section>
