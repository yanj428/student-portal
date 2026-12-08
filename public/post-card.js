// One announcement post as students see it: a coloured band with who posted
// it and what kind of post it is, an optional picture, the message, the
// date / place / price, and a button. Used on the Announcements page, in a
// club's box on the Clubs page, and in the live preview on My Club.
// Needs escapeHtml from common.js.

const POST_KINDS = {
  news: { label: 'News', icon: '📣', theme: 'blue' },
  fundraiser: { label: 'Fundraiser', icon: '💝', theme: 'rose' },
  sale: { label: 'Sale', icon: '🛍️', theme: 'orange' },
  meeting: { label: 'Meeting', icon: '👥', theme: 'teal' },
  reminder: { label: 'Reminder', icon: '⏰', theme: 'gold' },
  event: { label: 'Event', icon: '🎉', theme: 'purple' },
  custom: { label: 'Custom', icon: '✨', theme: 'green' },
  // Not a post kind anyone picks: community service events shown as posts.
  outreach: { label: 'Community service', icon: '🤝', theme: 'green' },
};

// The icons a "custom" post may use (the server checks the same list).
const POST_CUSTOM_ICONS = ['✨', '🎄', '🎨', '🏆', '📚', '⚽', '🎵', '🍪', '🗳️', '💡', '🌱', '❤️'];

// A post's label and icon: its kind's, or its own for a custom post.
function postKindOf(post) {
  const kind = POST_KINDS[post.kind] || POST_KINDS.news;
  if (post.kind !== 'custom') return kind;
  return { ...kind, label: post.customLabel || 'Custom', icon: post.customIcon || kind.icon };
}

const POST_THEMES = ['rose', 'orange', 'gold', 'green', 'teal', 'blue', 'purple'];

const POST_HEX = /^#[0-9a-f]{6}$/i;

// The colour a post is drawn in. Community service events are always the
// school's red. Club posts are coloured: their own pick (one of the colours,
// or 'custom' with its own #rrggbb), else their kind's. Student Council posts
// are plain, in the site's own look.
function postTheme(post) {
  if (post.kind === 'outreach') return 'school';
  if (!post.host || post.host.type !== 'club') return 'plain';
  if (post.theme === 'custom' && POST_HEX.test(post.themeColor || '')) return 'custom';
  if (POST_THEMES.includes(post.theme)) return post.theme;
  return (POST_KINDS[post.kind] || POST_KINDS.news).theme;
}

// The attribute that carries a custom colour; applyPostColours turns it into
// CSS variables (the site's security policy blocks inline style attributes,
// but setting styles from a script is allowed).
function postColourAttr(post) {
  return postTheme(post) === 'custom' ? ` data-post-color="${escapeHtml(post.themeColor)}"` : '';
}

// Text on the custom colour: dark on a light colour, white otherwise.
function postTextOn(hex) {
  const [r, g, b] = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16) / 255);
  const lin = (c) => (c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4);
  const luminance = 0.2126 * lin(r) + 0.7152 * lin(g) + 0.0722 * lin(b);
  return luminance > 0.45 ? '#1F1F1F' : '#FFFFFF';
}

function applyPostColours(root = document) {
  root.querySelectorAll('[data-post-color]').forEach((el) => {
    const hex = el.dataset.postColor;
    if (!POST_HEX.test(hex)) return;
    el.style.setProperty('--post-a', hex);
    el.style.setProperty('--post-on', postTextOn(hex));
  });
}

// Cards are drawn with innerHTML all over the site, so colour every one as it
// appears instead of asking each page to remember to.
new MutationObserver(() => applyPostColours()).observe(document.documentElement, { childList: true, subtree: true });

// "Sat 20 Dec" (with the year when it is not this year).
function postDay(day) {
  if (!day) return '';
  const date = new Date(`${day}T00:00:00`);
  const options = { weekday: 'short', day: 'numeric', month: 'short' };
  if (date.getFullYear() !== new Date().getFullYear()) options.year = 'numeric';
  return date.toLocaleDateString('en-GB', options);
}

function postInitials(name) {
  return String(name || '?').split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0]).join('').toUpperCase();
}

// A community service event (/api/cs-events) as a post, so the outreach
// events StuCo and the clubs put up show in "Latest posts" too.
function outreachAsPost(event) {
  return {
    id: `cs-${event.id}`,
    kind: 'outreach',
    title: event.title,
    body: event.description,
    imageUrl: event.images.length ? event.images[0].url : '',
    eventDay: event.eventDay,
    eventTime: event.eventTime,
    location: event.location,
    linkUrl: '/community-service#events',
    linkLabel: event.closedReason ? 'See details' : 'Sign up',
    sameTab: true,
    pinned: false,
    host: event.host === 'club'
      ? { type: 'club', clubId: event.clubId, name: event.club, logoUrl: event.clubLogoUrl }
      : { type: 'stuco', name: 'Student Council', logoUrl: '/assets/kpis-logo.png' },
    createdAt: event.createdAt,
  };
}

// Where a post came from, for the filter buttons.
function postSource(post) {
  return post.kind === 'outreach' ? 'outreach' : post.host.type;
}

// "Latest posts": Student Council announcements, club posts and community
// service events, pinned first, then newest first. Null if it could not load.
async function loadLatestPosts() {
  const [news, events] = await Promise.all([fetchJson('/api/announcements'), fetchJson('/api/cs-events')]);
  if (!news && !events) return null;
  const posts = [...(news ? news.announcements : []), ...(events ? events.events.map(outreachAsPost) : [])];
  return posts.sort((a, b) => (b.pinned ? 1 : 0) - (a.pinned ? 1 : 0) || String(b.createdAt).localeCompare(String(a.createdAt)));
}

// `post` is what /api/announcements returns (or outreachAsPost makes). Options:
//   id: the element id (for #post- links); actions: extra HTML at the bottom
//   (My Club's Edit / Delete); imageUrl: a picture to show instead (a preview
//   of one not uploaded yet).
function postCardHtml(post, { id = '', actions = '', imageUrl } = {}) {
  const kind = postKindOf(post);
  const host = post.host || { type: 'stuco', name: 'Student Council', logoUrl: '/assets/kpis-logo.png' };
  const picture = imageUrl !== undefined ? imageUrl : post.imageUrl;
  const logo = host.logoUrl
    ? `<img class="post-host-logo" src="${escapeHtml(host.logoUrl)}" alt="" />`
    : `<span class="post-host-logo post-host-initials" aria-hidden="true">${escapeHtml(postInitials(host.name))}</span>`;
  const details = [
    post.eventDay || post.eventTime ? `<span class="post-chip"><span aria-hidden="true">📅</span>${escapeHtml([postDay(post.eventDay), post.eventTime].filter(Boolean).join(' · '))}</span>` : '',
    post.location ? `<span class="post-chip"><span aria-hidden="true">📍</span>${escapeHtml(post.location)}</span>` : '',
    post.price ? `<span class="post-chip post-chip-price"><span aria-hidden="true">🏷️</span>${escapeHtml(post.price)}</span>` : '',
  ].join('');
  const posted = post.createdAt ? new Date(post.createdAt).toLocaleDateString('en-GB', { day: 'numeric', month: 'short' }) : 'Just now';
  const by = post.postedByName ? ` by ${escapeHtml(post.postedByName)}` : '';
  return `
    <article class="post-card post-theme-${postTheme(post)}${post.pinned ? ' is-pinned' : ''}"${postColourAttr(post)}${id ? ` id="${escapeHtml(id)}"` : ''}>
      <header class="post-band">
        ${logo}
        <span class="post-host">
          <strong>${escapeHtml(host.name)}</strong>
          <small>${post.kind === 'outreach' ? 'Outreach event' : host.type === 'club' ? 'Club post' : 'Official post'}${post.pinned ? ' · 📌 Pinned' : ''}</small>
        </span>
        <span class="post-kind"><span aria-hidden="true">${kind.icon}</span>${escapeHtml(kind.label)}</span>
      </header>
      ${picture ? `<a class="post-image" href="${escapeHtml(picture)}" target="_blank" rel="noopener"><img src="${escapeHtml(picture)}" alt="" loading="lazy" /></a>` : ''}
      <div class="post-content">
        <h3>${escapeHtml(post.title || 'Your title')}</h3>
        <p class="post-body">${escapeHtml(post.body || 'Your message will show here.')}</p>
        ${details ? `<div class="post-chips">${details}</div>` : ''}
        ${post.linkUrl ? `<a class="post-button" href="${escapeHtml(post.linkUrl)}"${post.sameTab ? '' : ' target="_blank" rel="noopener noreferrer"'}>${escapeHtml(post.linkLabel || 'Open link')} <span aria-hidden="true">&rarr;</span></a>` : ''}
        <p class="post-footer">Posted ${escapeHtml(posted)}${by}</p>
        ${actions}
      </div>
    </article>`;
}
