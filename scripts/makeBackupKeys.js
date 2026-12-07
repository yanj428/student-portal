// Prints a new pair of keys for the Google Drive backup. Run once, then:
//   - put both on the server:  flyctl secrets set BACKUP_API_KEY=... BACKUP_ENCRYPTION_KEY=...
//   - BACKUP_API_KEY also goes in the Google script's settings (Script properties)
//   - keep BACKUP_ENCRYPTION_KEY in the school's password manager: without it
//     no backup can be opened.
const crypto = require('crypto');

console.log(`BACKUP_API_KEY=${crypto.randomBytes(32).toString('base64url')}`);
console.log(`BACKUP_ENCRYPTION_KEY=${crypto.randomBytes(32).toString('hex')}`);
