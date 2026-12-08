// Club posts (its own page in the admin panel): what club leaders posted from
// My Club on the student site. StuCo can read them all, ended ones too, and
// remove one that should not be up. See server/routes/announcements.js.
import { escapeHtml, getJSON, confirmDelete, renderRows, TRASH_ICON } from './api.js';

const KIND_LABELS = { news: 'News', fundraiser: 'Fundraiser', sale: 'Sale', meeting: 'Meeting', reminder: 'Reminder', event: 'Event' };
const dateText = (iso) => new Date(iso).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });

export async function loadClubPosts() {
  const data = await getJSON('/api/admin/announcements');
  if (!data) return;
  const posts = data.announcements.filter((a) => a.host.type === 'club');
  renderRows(document.getElementById('club-post-list'), document.getElementById('club-post-empty'), posts, (div, item) => {
    const kind = item.kind === 'custom' ? item.customLabel : KIND_LABELS[item.kind] || 'News';
    div.innerHTML = `
      <div class="simple-item-head">
        <div class="ann-row">
          ${item.imageUrl ? `<a href="${escapeHtml(item.imageUrl)}" target="_blank" rel="noopener"><img class="ann-thumb" src="${escapeHtml(item.imageUrl)}" alt="" /></a>` : ''}
          <div class="ann-info">
            <span class="simple-item-title">${escapeHtml(item.title)}</span>
            <div class="ann-meta">
              <span class="ann-club">${escapeHtml(item.host.name)} &middot; ${escapeHtml(kind)}</span>
              ${item.ended ? '<span class="ann-ended">Ended</span>' : ''}
              <span>Posted ${escapeHtml(dateText(item.createdAt))}${item.postedByName ? ` by ${escapeHtml(item.postedByName)}` : ''}</span>
              ${item.linkUrl ? `<a href="${escapeHtml(item.linkUrl)}" target="_blank" rel="noopener noreferrer">${escapeHtml(item.linkLabel || 'Link')} &#8599;</a>` : ''}
            </div>
            <p class="ann-body">${escapeHtml(item.body)}</p>
          </div>
        </div>
        <div class="simple-item-actions"><button type="button" class="delete-btn" aria-label="Remove" data-remove>${TRASH_ICON}</button></div>
      </div>`;
    div.querySelector('[data-remove]').addEventListener('click', () => {
      confirmDelete(`/api/admin/announcements/${encodeURIComponent(item.id)}`, `Remove "${item.title}" from ${item.host.name}? Students will no longer see it.`, loadClubPosts);
    });
  });
}
