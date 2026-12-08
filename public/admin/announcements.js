// The Student Council's own posts (Announcements page in the admin panel):
// post, edit, pin and remove them. Club leaders' posts are on the Club posts
// page (clubPosts.js). See server/routes/announcements.js.
import { escapeHtml, getJSON, ITEM_ACTIONS_HTML, renderRows } from './api.js';
import { crudPanel } from './crud.js';

const el = (id) => document.getElementById(`announcement-${id}`);
const titleInput = el('title');
const bodyInput = el('body');
const imageInput = el('image');
const removeImageRow = el('remove-image-row');
const removeImageInput = el('remove-image');
const linkUrlInput = el('link-url');
const linkLabelInput = el('link-label');
const pinnedInput = el('pinned');

const panel = crudPanel({
  form: el('form'),
  submitBtn: el('submit'),
  cancelBtn: el('cancel-edit'),
  errorEl: el('error'),
  endpoint: '/api/admin/announcements',
  addLabel: 'Post announcement',
  saveError: 'Could not save the announcement.',
  readPayload: () => {
    const form = new FormData();
    form.append('title', titleInput.value.trim());
    form.append('body', bodyInput.value.trim());
    form.append('linkUrl', linkUrlInput.value.trim());
    form.append('linkLabel', linkLabelInput.value.trim());
    form.append('pinned', pinnedInput.checked ? 'true' : 'false');
    if (imageInput.files[0]) form.append('image', imageInput.files[0]);
    if (removeImageInput.checked) form.append('removeImage', 'true');
    return form;
  },
  fill: (item) => {
    titleInput.value = item.title;
    bodyInput.value = item.body;
    linkUrlInput.value = item.linkUrl;
    linkLabelInput.value = item.linkLabel;
    pinnedInput.checked = item.pinned;
    imageInput.value = '';
    removeImageInput.checked = false;
    removeImageRow.hidden = !item.imageUrl;
  },
  onReset: () => {
    removeImageRow.hidden = true;
  },
  reload: () => loadAnnouncements(),
});

const dateText = (iso) => new Date(iso).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });

export async function loadAnnouncements() {
  const data = await getJSON('/api/admin/announcements');
  if (!data) return;
  renderRows(el('list'), el('empty-hint'), data.announcements.filter((a) => a.host.type === 'stuco'), (div, item) => {
    div.innerHTML = `
      <div class="simple-item-head">
        <div class="ann-row">
          ${item.imageUrl ? `<img class="ann-thumb" src="${escapeHtml(item.imageUrl)}" alt="" />` : ''}
          <div class="ann-info">
            <span class="simple-item-title">${escapeHtml(item.title)}</span>
            <div class="ann-meta">
              ${item.pinned ? '<span class="ann-pin">Pinned</span>' : ''}
              ${item.ended ? '<span class="ann-ended">Ended</span>' : ''}
              <span>Posted ${escapeHtml(dateText(item.createdAt))}${item.postedByName ? ` by ${escapeHtml(item.postedByName)}` : ''}</span>
              ${item.linkUrl ? `<a href="${escapeHtml(item.linkUrl)}" target="_blank" rel="noopener noreferrer">${escapeHtml(item.linkLabel || 'Link')} &#8599;</a>` : ''}
            </div>
            <p class="ann-body">${escapeHtml(item.body)}</p>
          </div>
        </div>
        ${ITEM_ACTIONS_HTML}
      </div>`;
    panel.bindRow(div, item, `Remove "${item.title}"? Students will no longer see it.`);
  });
}
