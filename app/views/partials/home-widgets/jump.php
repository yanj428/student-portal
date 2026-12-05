<section>
        <div class="home-section-head"><h2>Jump to</h2></div>
        <div class="home-tiles" data-sortable="jump">
<?php foreach ($options['tiles'] as $id): $tile = NavItems::ITEMS[$id] ?? null; if (!$tile) continue; ?>
          <a class="home-tile" href="<?= e($tile['href']) ?>" data-item-id="<?= e($id) ?>">
            <span class="home-tile-icon"><?= $tile['icon'] ?></span>
            <?= e($tile['title']) ?>

          </a>
<?php endforeach ?>
        </div>
      </section>
