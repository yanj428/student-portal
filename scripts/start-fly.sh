#!/bin/sh
# Start command on Fly.io. The first time the app starts against an empty
# volume there is no database yet, so load the content seed (clubs, council,
# calendar, quick links and their images) before starting. Only on that first
# start: re-running the seed later could bring back content an admin deleted.
set -e

# Putting a backup back (docs/google-drive-backup.md): a checked copy uploaded
# as restore.db takes the database's place here, before the server opens it.
# The database it replaces is kept next to it, with its WAL, in case.
if [ -f "$DATA_DIR/restore.db" ]; then
  kept="portal.before-restore-$(date -u +%Y%m%d-%H%M%S).db"
  echo "Found restore.db: putting it in place. The old database is kept as $kept."
  for suffix in "" "-wal" "-shm"; do
    if [ -f "$DATA_DIR/portal.db$suffix" ]; then mv "$DATA_DIR/portal.db$suffix" "$DATA_DIR/$kept$suffix"; fi
  done
  mv "$DATA_DIR/restore.db" "$DATA_DIR/portal.db"
fi

if [ ! -f "$DATA_DIR/portal.db" ]; then
  echo "No database on the volume yet: loading the content seed."
  node scripts/seedImport.js
fi

exec node server/server.js
