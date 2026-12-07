// Opens a database copy from the Google Drive backup (a .kpisbak file) and
// turns it back into an ordinary portal.db, then checks it and prints what is
// inside, so you can see it is the right copy before putting it back.
//
//   node --env-file=.env scripts/restoreBackup.js "portal-2026-12-07-0915.kpisbak"
//   node --env-file=.env scripts/restoreBackup.js backup.kpisbak --out C:/somewhere/portal.db
//
// BACKUP_ENCRYPTION_KEY must be the key the server had when the copy was
// made. This never touches the running site: it only writes a new file.
// docs/google-drive-backup.md says how to put the restored copy back.
const fs = require('fs');
const path = require('path');
const Database = require('better-sqlite3');
const { keyFrom, unlock } = require('../server/utils/backupCrypto');

function restoreBackup(file, { key, out, force = false }) {
  const keyBytes = keyFrom(key);
  if (!keyBytes) throw new Error('BACKUP_ENCRYPTION_KEY is missing or is not 64 hex characters.');
  if (fs.existsSync(out) && !force) throw new Error(`${out} already exists. Choose another --out, or add --force to replace it.`);

  fs.writeFileSync(out, unlock(fs.readFileSync(file), keyBytes));
  const copy = new Database(out, { readonly: true });
  try {
    const check = copy.pragma('integrity_check', { simple: true });
    if (check !== 'ok') throw new Error(`The restored database failed its check: ${check}`);
    const count = (sql) => copy.prepare(sql).pluck().get();
    const collections = Object.fromEntries(
      copy.prepare('SELECT collection, COUNT(*) AS n FROM collection_items GROUP BY collection ORDER BY collection').all().map((r) => [r.collection, r.n]),
    );
    return { out, accounts: count('SELECT COUNT(*) FROM students'), admins: count('SELECT COUNT(*) FROM admins'), collections };
  } finally {
    copy.close();
  }
}

function main(argv) {
  const args = [...argv];
  const take = (flag) => {
    const i = args.indexOf(flag);
    if (i === -1) return undefined;
    const [, value] = args.splice(i, 2);
    return value;
  };
  const force = args.includes('--force');
  if (force) args.splice(args.indexOf('--force'), 1);
  const outArg = take('--out');
  const file = args[0];
  if (!file || args.length > 1) {
    console.error('Usage: node --env-file=.env scripts/restoreBackup.js <backup.kpisbak> [--out portal.db] [--force]');
    process.exit(1);
  }
  const out = path.resolve(outArg || file.replace(/\.kpisbak$/i, '') + '.db');
  try {
    const result = restoreBackup(file, { key: process.env.BACKUP_ENCRYPTION_KEY, out, force });
    console.log(`Restored and checked: ${result.out}`);
    console.log(`  ${result.accounts} accounts, ${result.admins} admins`);
    for (const [name, n] of Object.entries(result.collections)) console.log(`  ${name}: ${n}`);
  } catch (err) {
    console.error(err.message);
    process.exit(1);
  }
}

if (require.main === module) main(process.argv.slice(2));

module.exports = { restoreBackup };
