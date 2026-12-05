<?php if ($photos || $files || $links): ?>
<h2><?= e($title) ?></h2>
<?php if ($photos): ?><div class="photos"><?php foreach ($photos as $f): ?><img src="<?= e($f['url']) ?>" alt="<?= e($f['name']) ?>" /><?php endforeach ?></div><?php endif ?>
<?php if ($files || $links): ?><ul class="refs"><?php foreach ($files as $f): ?><li><?= e($f['name']) ?> (file on the portal)</li><?php endforeach; foreach ($links as $l): ?><li><?= e($l) ?></li><?php endforeach ?></ul><?php endif ?>
<?php endif ?>
