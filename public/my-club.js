// My Club: a club leader writes the open club's posts (news, fundraisers,
// sales, meetings, reminders, events) with a live preview of how students
// will see them, and edits or removes them. The "Community service events"
// tab is club-events.js.

const mcHero = document.querySelector('.mc-hero');
const MC_CLUB = {
  id: mcHero.dataset.clubId,
  name: mcHero.dataset.clubName,
  logoUrl: mcHero.dataset.clubLogo,
};

const mc = {
  form: document.getElementById('mc-form'),
  formTitle: document.getElementById('mc-form-title'),
  kinds: document.getElementById('mc-kinds'),
  custom: document.getElementById('mc-custom'),
  customLabel: document.getElementById('mc-custom-label'),
  icons: document.getElementById('mc-icons'),
  themes: document.getElementById('mc-themes'),
  color: document.getElementById('mc-color'),
  title: document.getElementById('mc-title'),
  body: document.getElementById('mc-body'),
  day: document.getElementById('mc-day'),
  time: document.getElementById('mc-time'),
  location: document.getElementById('mc-location'),
  price: document.getElementById('mc-price'),
  link: document.getElementById('mc-link'),
  linkLabel: document.getElementById('mc-link-label'),
  until: document.getElementById('mc-until'),
  detailsBox: document.getElementById('mc-details-box'),
  linkBox: document.getElementById('mc-link-box'),
  pictureInput: document.getElementById('mc-picture-input'),
  pictureLabel: document.getElementById('mc-picture-label'),
  pictureRemove: document.getElementById('mc-picture-remove'),
  error: document.getElementById('mc-error'),
  cancel: document.getElementById('mc-cancel'),
  submit: document.getElementById('mc-submit'),
  preview: document.getElementById('mc-preview'),
  list: document.getElementById('mc-list'),
  empty: document.getElementById('mc-empty'),
};

// Placeholder ideas for each kind, so the form suggests what to write.
const MC_EXAMPLES = {
  news: ['e.g. We won the regional debate!', 'Share what your club has been up to.'],
  fundraiser: ['e.g. Christmas bake sale for the animal shelter', 'What are you raising money for, and how can people help?'],
  sale: ['e.g. Club hoodies on sale this week', 'What are you selling, and how do people buy?'],
  meeting: ['e.g. First meeting of term: everyone welcome', 'What will you do at the meeting? Who should come?'],
  reminder: ['e.g. Reminder: permission slips due Friday', 'What do members need to remember?'],
  event: ['e.g. Movie night in the auditorium', 'What is happening, and why should people come?'],
  custom: ['e.g. Robotics team tryouts', 'Tell people what this is about.'],
};

let mcPosts = [];
let mcEditingId = null;
// The picture: one already saved on the post being edited, and/or a new file.
let mcSavedImage = '';
let mcNewImage = null; // { file, preview }
let mcRemoveImage = false;

function kindValue() {
  return mc.kinds.querySelector('input:checked')?.value || 'news';
}
function iconValue() {
  return mc.icons.querySelector('input:checked')?.value || POST_CUSTOM_ICONS[0];
}
function themeValue() {
  return mc.themes.querySelector('input:checked')?.value || 'auto';
}

function renderPickers() {
  mc.kinds.innerHTML = Object.entries(POST_KINDS)
    .filter(([key]) => key !== 'outreach') // events go in the Community service events tab
    .map(([key, k], i) => `
      <label class="mc-kind post-theme-${k.theme}">
        <input type="radio" name="mc-kind" value="${key}"${i === 0 ? ' checked' : ''} />
        <span><span class="mc-kind-icon">${postIcon(k.icon)}</span>${escapeHtml(k.label)}</span>
      </label>`)
    .join('');
  mc.icons.innerHTML = POST_CUSTOM_ICONS
    .map((icon, i) => `<label class="mc-icon"><input type="radio" name="mc-icon" value="${icon}" aria-label="${icon}"${i === 0 ? ' checked' : ''} /><span>${postIcon(icon)}</span></label>`)
    .join('');
  mc.themes.innerHTML = [
    `<label class="mc-theme mc-theme-auto" title="Match the kind of post"><input type="radio" name="mc-theme" value="auto" checked /><span>Auto</span></label>`,
    ...POST_THEMES.map((t) => `<label class="mc-theme post-theme-${t}" title="${t}"><input type="radio" name="mc-theme" value="${t}" aria-label="${t}" /><span></span></label>`),
    `<label class="mc-theme mc-theme-custom" title="Pick any colour"><input type="radio" name="mc-theme" value="custom" /><span>${postIcon('palette')} Custom</span></label>`,
  ].join('');
}

function currentPost() {
  const existing = mcPosts.find((p) => p.id === mcEditingId);
  return {
    kind: kindValue(),
    customLabel: mc.customLabel.value.trim(),
    customIcon: iconValue(),
    theme: themeValue(),
    themeColor: mc.color.value,
    title: mc.title.value.trim(),
    body: mc.body.value.trim(),
    eventDay: mc.day.value,
    eventTime: mc.time.value.trim(),
    location: mc.location.value.trim(),
    price: mc.price.value.trim(),
    linkUrl: mc.link.value.trim() ? (/^[a-z][a-z0-9+.-]*:/i.test(mc.link.value.trim()) ? mc.link.value.trim() : `https://${mc.link.value.trim()}`) : '',
    linkLabel: mc.linkLabel.value.trim(),
    host: { type: 'club', clubId: MC_CLUB.id, name: MC_CLUB.name, logoUrl: MC_CLUB.logoUrl },
    postedByName: existing ? existing.postedByName : '',
    createdAt: existing ? existing.createdAt : '',
  };
}

function pictureNow() {
  if (mcNewImage) return mcNewImage.preview;
  return mcRemoveImage ? '' : mcSavedImage;
}

function renderPreview() {
  mc.custom.hidden = kindValue() !== 'custom';
  mc.color.hidden = themeValue() !== 'custom';
  const [titleHint, bodyHint] = MC_EXAMPLES[kindValue()] || MC_EXAMPLES.news;
  mc.title.placeholder = titleHint;
  mc.body.placeholder = bodyHint;
  mc.preview.innerHTML = postCardHtml(currentPost(), { imageUrl: pictureNow() });
  const hasPicture = !!pictureNow();
  mc.pictureLabel.textContent = hasPicture ? 'Change picture' : 'Add a picture';
  mc.pictureRemove.hidden = !hasPicture;
}

// Picking a colour in the picker also chooses "Custom".
mc.color.addEventListener('input', () => {
  mc.themes.querySelector('input[value="custom"]').checked = true;
});
mc.form.addEventListener('input', renderPreview);
mc.form.addEventListener('change', renderPreview);

mc.pictureInput.addEventListener('change', async () => {
  const file = mc.pictureInput.files[0];
  mc.pictureInput.value = '';
  if (!file) return;
  mcNewImage = { file, preview: await previewOf(file) };
  renderPreview();
});

mc.pictureRemove.addEventListener('click', () => {
  mcNewImage = null;
  if (mcSavedImage) mcRemoveImage = true;
  renderPreview();
});

function showMcError(message) {
  mc.error.textContent = message;
  mc.error.hidden = !message;
}

function resetMcForm() {
  mcEditingId = null;
  mc.form.reset();
  mcSavedImage = '';
  mcNewImage = null;
  mcRemoveImage = false;
  mc.detailsBox.open = false;
  mc.linkBox.open = false;
  mc.formTitle.innerHTML = '<span>+</span>New post';
  mc.submit.textContent = 'Post it';
  mc.cancel.hidden = true;
  showMcError('');
  renderPreview();
}
mc.cancel.addEventListener('click', resetMcForm);

function editPost(post) {
  mcEditingId = post.id;
  mc.form.reset();
  const kind = mc.kinds.querySelector(`input[value="${post.kind}"]`);
  if (kind) kind.checked = true;
  mc.customLabel.value = post.customLabel || '';
  const icon = [...mc.icons.querySelectorAll('input')].find((i) => i.value === post.customIcon);
  if (icon) icon.checked = true;
  const theme = mc.themes.querySelector(`input[value="${post.theme}"]`);
  if (theme) theme.checked = true;
  if (post.themeColor) mc.color.value = post.themeColor;
  mc.title.value = post.title;
  mc.body.value = post.body;
  mc.day.value = post.eventDay;
  mc.time.value = post.eventTime;
  mc.location.value = post.location;
  mc.price.value = post.price;
  mc.link.value = post.linkUrl;
  mc.linkLabel.value = post.linkLabel;
  mc.until.value = post.showUntil;
  mc.detailsBox.open = !!(post.eventDay || post.eventTime || post.location || post.price);
  mc.linkBox.open = !!post.linkUrl;
  mcSavedImage = post.imageUrl;
  mcNewImage = null;
  mcRemoveImage = false;
  mc.formTitle.innerHTML = '<span>&#9998;</span>Edit post';
  mc.submit.textContent = 'Save changes';
  mc.cancel.hidden = false;
  showMcError('');
  renderPreview();
  mc.form.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

function renderPosts() {
  mc.list.innerHTML = mcPosts
    .map((p) => postCardHtml(p, {
      actions: `
        <div class="mc-post-actions">
          <span class="mc-state ${p.ended ? 'is-ended' : 'is-live'}">${p.ended ? 'Ended: students no longer see it' : 'Showing to students'}</span>
          <button type="button" class="hrs-link" data-edit-post="${escapeHtml(p.id)}">Edit</button>
          <button type="button" class="hrs-link danger" data-remove-post="${escapeHtml(p.id)}">Delete</button>
        </div>`,
    }))
    .join('');
  mc.empty.hidden = mcPosts.length > 0;
}

mc.list.addEventListener('click', async (e) => {
  const editId = e.target.closest('[data-edit-post]')?.dataset.editPost;
  const removeId = e.target.closest('[data-remove-post]')?.dataset.removePost;
  if (editId) editPost(mcPosts.find((p) => p.id === editId));
  if (removeId) {
    const post = mcPosts.find((p) => p.id === removeId);
    if (!confirm(`Delete "${post.title}"? Students will no longer see it.`)) return;
    const { ok, data } = await sendHoursJson(`/api/my-club/posts/${encodeURIComponent(removeId)}`, 'DELETE');
    if (!ok) return alert(data.error || 'Could not delete the post.');
    if (mcEditingId === removeId) resetMcForm();
    loadPosts();
  }
});

mc.form.addEventListener('submit', async (e) => {
  e.preventDefault();
  showMcError('');
  if (!mc.title.value.trim() || !mc.body.value.trim()) return showMcError('Please write a title and a message.');
  if (kindValue() === 'custom' && !mc.customLabel.value.trim()) return showMcError('Please type a label for your custom post, e.g. "Tryouts".');
  const body = new FormData();
  body.append('clubId', MC_CLUB.id);
  body.append('kind', kindValue());
  body.append('theme', themeValue());
  if (themeValue() === 'custom') body.append('themeColor', mc.color.value);
  if (kindValue() === 'custom') {
    body.append('customLabel', mc.customLabel.value.trim());
    body.append('customIcon', iconValue());
  }
  for (const [key, el] of Object.entries({ title: mc.title, body: mc.body, eventDay: mc.day, eventTime: mc.time, location: mc.location, price: mc.price, linkUrl: mc.link, linkLabel: mc.linkLabel, showUntil: mc.until })) {
    body.append(key, el.value.trim());
  }
  if (mcNewImage) body.append('image', await shrinkPhoto(mcNewImage.file));
  else if (mcRemoveImage) body.append('removeImage', 'true');
  mc.submit.disabled = true;
  try {
    const url = mcEditingId ? `/api/my-club/posts/${encodeURIComponent(mcEditingId)}` : '/api/my-club/posts';
    const res = await fetch(url, { method: mcEditingId ? 'PUT' : 'POST', body });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) return showMcError(data.error || 'Could not save the post.');
    const savedId = (data.post || {}).id;
    resetMcForm();
    await loadPosts();
    const card = savedId && [...mc.list.querySelectorAll('[data-edit-post]')].find((b) => b.dataset.editPost === savedId);
    if (card) {
      const article = card.closest('.post-card');
      article.classList.add('is-highlighted');
      article.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
  } catch {
    showMcError('Could not reach the server. Please try again.');
  } finally {
    mc.submit.disabled = false;
  }
});

async function loadPosts() {
  const data = await fetchJson('/api/my-club/posts');
  if (!data) return;
  mcPosts = data.posts.filter((p) => p.host.clubId === MC_CLUB.id);
  renderPosts();
}

// --- Tabs: Posts / Community service events -----------------------------------

const mcTabs = [...document.querySelectorAll('.mc-tab')];
function showTab(name) {
  for (const tab of mcTabs) {
    const on = tab.dataset.tab === name;
    tab.setAttribute('aria-selected', String(on));
    document.getElementById(tab.getAttribute('aria-controls')).hidden = !on;
  }
}
mcTabs.forEach((tab) => tab.addEventListener('click', () => {
  showTab(tab.dataset.tab);
  history.replaceState(null, '', tab.dataset.tab === 'events' ? '#events' : location.pathname + location.search);
}));
if (location.hash === '#events') showTab('events');

renderPickers();
resetMcForm();
loadPosts();
