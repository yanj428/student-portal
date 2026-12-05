<?php
// Regenerates server/seed/content.json by hand. Normally unnecessary: during
// a local development run the site keeps it in step after every content
// change (see app/SeedWriter.php).
//
//   php scripts/php/seed-export.php

require dirname(__DIR__, 2) . '/app/bootstrap.php';

SeedWriter::writeNow();
echo "Updated server/seed/content.json and server/seed/assets/.\n";
