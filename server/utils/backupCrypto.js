const crypto = require('crypto');
const zlib = require('zlib');

// A database copy sent to Google Drive is gzipped and then locked with
// AES-256-GCM, so the file on Drive is useless without BACKUP_ENCRYPTION_KEY
// (it holds password hashes and sign-in sessions as well as student work).
// Layout: "KPISBAK1" | 12-byte IV | 16-byte auth tag | ciphertext.
const MAGIC = Buffer.from('KPISBAK1');

function keyFrom(hex) {
  if (typeof hex !== 'string' || !/^[0-9a-fA-F]{64}$/.test(hex.trim())) return null;
  return Buffer.from(hex.trim(), 'hex');
}

function lock(plain, key) {
  const iv = crypto.randomBytes(12);
  const cipher = crypto.createCipheriv('aes-256-gcm', key, iv);
  const body = Buffer.concat([cipher.update(zlib.gzipSync(plain)), cipher.final()]);
  return Buffer.concat([MAGIC, iv, cipher.getAuthTag(), body]);
}

// Throws if the file is not a backup, or the key is wrong, or the file was changed.
function unlock(file, key) {
  if (file.length < 36 || !file.subarray(0, 8).equals(MAGIC)) throw new Error('This is not a KPIS portal backup file.');
  const decipher = crypto.createDecipheriv('aes-256-gcm', key, file.subarray(8, 20));
  decipher.setAuthTag(file.subarray(20, 36));
  let gz;
  try {
    gz = Buffer.concat([decipher.update(file.subarray(36)), decipher.final()]);
  } catch {
    throw new Error('Could not open the backup: the encryption key is wrong, or the file is damaged.');
  }
  return zlib.gunzipSync(gz);
}

module.exports = { keyFrom, lock, unlock };
