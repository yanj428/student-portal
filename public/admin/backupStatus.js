// The Overview's "Last backup to Google Drive" card, and a warning in "Needs
// your attention" when backups are not set up or have stopped working. The
// Google script on the Student Council account reports every run
// (server/routes/backup.js, docs/google-drive-backup.md).
import { getJSON, sendJSON } from './api.js';
import { attentionChanged } from './overview.js';

// The script runs every 15 minutes; this long without a good run means it stopped.
const STALE_HOURS = 6;

function ago(iso) {
  const minutes = Math.round((Date.now() - new Date(iso).getTime()) / 60000);
  if (minutes < 1) return 'just now';
  if (minutes < 60) return `${minutes} min ago`;
  const hours = Math.round(minutes / 60);
  if (hours < 48) return `${hours} hour${hours === 1 ? '' : 's'} ago`;
  return `${Math.round(hours / 24)} days ago`;
}

function showLink(id, url) {
  const link = document.getElementById(id);
  link.hidden = !url;
  if (url) link.href = url;
  return !!url;
}

export async function loadBackupStatus() {
  const status = await getJSON('/api/admin/backup-status');
  if (!status) return;
  const value = document.getElementById('stat-backup');
  const card = document.getElementById('attention-backup');
  const title = document.getElementById('attention-backup-title');
  const detail = document.getElementById('attention-backup-detail');

  let problem = null;
  if (!status.configured) {
    problem = ['Backups to Google Drive are not set up', 'on this server yet (see docs/google-drive-backup.md).'];
  } else if (!status.lastSuccessAt) {
    problem = status.lastError
      ? ['The backup to Google Drive is failing:', status.lastError]
      : ['No backup to Google Drive yet.', 'Finish the setup on the Student Council Google account.'];
  } else if (status.lastError && status.lastErrorAt > status.lastSuccessAt) {
    problem = ['The last backup to Google Drive failed:', status.lastError];
  } else if (Date.now() - new Date(status.lastSuccessAt).getTime() > STALE_HOURS * 3600000) {
    problem = ['Backups to Google Drive have stopped.', `The last one was ${ago(status.lastSuccessAt)}.`];
  }

  value.textContent = status.lastSuccessAt ? ago(status.lastSuccessAt) : 'Never';
  value.classList.toggle('warn', !!problem);
  if (status.lastSavedAt) value.title = `Newest database copy: ${status.lastSavedFile} (${ago(status.lastSavedAt)})`;
  if (status.filesLeft) value.textContent += ` (${status.filesLeft} files still copying)`;
  const folder = showLink('stat-backup-folder', status.folderUrl);
  const sheet = showLink('stat-backup-sheet', status.sheetUrl);
  document.getElementById('stat-backup-links').hidden = !folder && !sheet;

  card.hidden = !problem;
  if (problem) [title.textContent, detail.textContent] = problem;
  attentionChanged();

  const runBtn = document.getElementById('backup-run-now');
  const download = document.getElementById('backup-download');
  runBtn.hidden = !status.canRunNow;
  download.hidden = !(status.configured && status.canDownload);
  document.getElementById('stat-backup-actions').hidden = runBtn.hidden && download.hidden;
}

function note(text, warn) {
  const el = document.getElementById('backup-action-note');
  el.textContent = text;
  el.classList.toggle('warn', !!warn);
  el.hidden = !text;
}

// Asks the Google script to back up straight away. It can take a minute or two.
document.getElementById('backup-run-now').addEventListener('click', async (e) => {
  const btn = e.currentTarget;
  btn.disabled = true;
  btn.textContent = 'Backing up…';
  note('This can take a minute or two. You can keep working.');
  try {
    const { ok, data } = await sendJSON('/api/admin/backup/run', 'POST', {});
    note(ok ? `Done: saved ${data.savedFile || 'a new copy'} to Google Drive.` : data.error || 'The backup did not finish.', !ok);
  } catch {
    note('Could not reach the server. Please try again.', true);
  } finally {
    btn.disabled = false;
    btn.textContent = 'Back up to Drive now';
    loadBackupStatus();
  }
});

document.getElementById('backup-download').addEventListener('click', () => {
  note('Downloading a locked copy. Only BACKUP_ENCRYPTION_KEY can open it (see the backup guide).');
});
