// One announcement post as students see it: a coloured band with who posted
// it and what kind of post it is, an optional picture, the message, the
// date / place / price, and a button. Used on the Announcements page, in a
// club's box on the Clubs page, and in the live preview on My Club.
// Needs escapeHtml from common.js.

// Line icons in the same style as the sidebar's (24px grid, 1.8 stroke, the
// text colour), drawn here instead of emoji. postIcon(name) gives the <svg>.
const POST_ICON_PATHS = {
  megaphone: '<path d="M3 10V14C3 14.6 3.4 15 4 15H6.5L13 19V5L6.5 9H4C3.4 9 3 9.4 3 10Z"/><path d="M17.5 9.5C18.5 10.6 18.5 13.4 17.5 14.5"/><path d="M20 7C22 9.5 22 14.5 20 17"/>',
  coins: '<ellipse cx="12" cy="6.5" rx="7" ry="2.5"/><path d="M5 6.5V11.5C5 12.9 8.1 14 12 14C15.9 14 19 12.9 19 11.5V6.5"/><path d="M5 11.5V16.5C5 17.9 8.1 19 12 19C15.9 19 19 17.9 19 16.5V11.5"/>',
  bag: '<path d="M5 8H19L18 20H6L5 8Z"/><path d="M9 10V6.5C9 4.6 10.3 3 12 3C13.7 3 15 4.6 15 6.5V10"/>',
  people: '<circle cx="8.5" cy="8" r="3"/><circle cx="17" cy="9.5" r="2.3"/><path d="M3 20C3 16.7 5.5 14 8.5 14C11.5 14 14 16.7 14 20"/><path d="M15.5 14.2C18.6 13.9 21 16.4 21 19.5"/>',
  clock: '<circle cx="12" cy="13" r="8"/><path d="M12 9V13L14.5 15.5"/><path d="M5 4L3 6M19 4L21 6"/>',
  ticket: '<path d="M4 7C4 6.4 4.4 6 5 6H19C19.6 6 20 6.4 20 7V9.5C18.6 9.5 18 10.6 18 12C18 13.4 18.6 14.5 20 14.5V17C20 17.6 19.6 18 19 18H5C4.4 18 4 17.6 4 17V14.5C5.4 14.5 6 13.4 6 12C6 10.6 5.4 9.5 4 9.5V7Z"/><path d="M14.5 6V8M14.5 11V13M14.5 16V18"/>',
  handHeart: '<path d="M12 11.5C12 11.5 7.5 9 7.5 6C7.5 4.6 8.6 3.5 10 3.5C10.8 3.5 11.5 3.9 12 4.5C12.5 3.9 13.2 3.5 14 3.5C15.4 3.5 16.5 4.6 16.5 6C16.5 9 12 11.5 12 11.5Z"/><path d="M3 15.5L6 14C7 13.5 8 13.5 9 14L11 15H14C14.8 15 15.5 15.7 15.5 16.5C15.5 17.3 14.8 18 14 18H10"/><path d="M15.5 16.5L19 14.5C19.8 14.1 20.7 14.5 21 15.3C21.2 15.9 20.9 16.6 20.4 16.9L14.5 20.5C13.8 20.9 13 21 12.2 20.8L3 18.5"/>',
  sparkle: '<path d="M12 3L13.9 10.1L21 12L13.9 13.9L12 21L10.1 13.9L3 12L10.1 10.1L12 3Z"/>',
  tree: '<path d="M12 3L6 11H9L5 17H19L15 11H18L12 3Z"/><path d="M12 17V21"/>',
  palette: '<path d="M12 3C7 3 3 6.8 3 11.5C3 15.6 6.2 19 10 19C11.1 19 11.5 18.3 11.5 17.6C11.5 16.5 12.3 15.8 13.3 15.8H15.5C18.5 15.8 21 13.6 21 10.7C21 6.4 17 3 12 3Z"/><circle cx="7.5" cy="10.5" r="1.2"/><circle cx="11" cy="7.2" r="1.2"/><circle cx="15.5" cy="8.3" r="1.2"/>',
  trophy: '<path d="M8 4H16V9C16 11.2 14.2 13 12 13C9.8 13 8 11.2 8 9V4Z"/><path d="M8 6H5C5 8.5 6.3 10 8.3 10.3M16 6H19C19 8.5 17.7 10 15.7 10.3"/><path d="M12 13V17M9 20H15M10 17H14"/>',
  book: '<path d="M4 5C4 4.4 4.4 4 5 4H10C11.1 4 12 4.9 12 6V20C12 19.2 11.3 18.5 10.5 18.5H5C4.4 18.5 4 18.1 4 17.5V5Z"/><path d="M20 5C20 4.4 19.6 4 19 4H14C12.9 4 12 4.9 12 6V20C12 19.2 12.7 18.5 13.5 18.5H19C19.6 18.5 20 18.1 20 17.5V5Z"/>',
  ball: '<circle cx="12" cy="12" r="9"/><path d="M12 7.5L15.5 10L14.2 14H9.8L8.5 10L12 7.5Z"/><path d="M12 3V7.5M15.5 10L20.5 9M14.2 14L17 18.5M9.8 14L7 18.5M8.5 10L3.5 9"/>',
  music: '<path d="M9 18V6L19 4V16"/><circle cx="6.5" cy="18" r="2.5"/><circle cx="16.5" cy="16" r="2.5"/>',
  cookie: '<path d="M20.5 12.5C20.2 17 16.5 20.5 12 20.5C7.3 20.5 3.5 16.7 3.5 12C3.5 7.5 7 3.8 11.5 3.5C11.3 5.8 13 7.8 15.3 7.8C15.3 10 17.2 12 19.4 11.9C19.8 12.2 20.1 12.4 20.5 12.5Z"/><circle cx="8.5" cy="10" r="0.9" fill="currentColor" stroke="none"/><circle cx="9" cy="15.5" r="0.9" fill="currentColor" stroke="none"/><circle cx="13.5" cy="14" r="0.9" fill="currentColor" stroke="none"/>',
  ballot: '<path d="M4 13H20V20H4V13Z"/><path d="M8 13V4H16V13"/><path d="M10.2 8.6L11.6 10L14 7.6"/>',
  bulb: '<path d="M9.5 18H14.5M10.5 21H13.5"/><path d="M12 3C8.7 3 6 5.6 6 8.9C6 11 7.1 12.6 8.4 13.7C9 14.2 9.3 14.9 9.3 15.6V16H14.7V15.6C14.7 14.9 15 14.2 15.6 13.7C16.9 12.6 18 11 18 8.9C18 5.6 15.3 3 12 3Z"/>',
  leaf: '<path d="M20 4C11 4 5 9 5 15.5C5 17.5 6.5 19 8.5 19C15 19 20 13 20 4Z"/><path d="M4 20L12.5 11.5"/>',
  heart: '<path d="M12 21C12 21 4 15.5 4 9.8C4 7.1 6.1 5 8.7 5C10 5 11.2 5.6 12 6.6C12.8 5.6 14 5 15.3 5C17.9 5 20 7.1 20 9.8C20 15.5 12 21 12 21Z"/>',
  calendar: '<rect x="3" y="4" width="18" height="17" rx="2"/><path d="M3 9H21"/><path d="M8 2V5M16 2V5"/>',
  mapPin: '<path d="M12 21C12 21 5 14.9 5 9.5C5 5.9 8.1 3 12 3C15.9 3 19 5.9 19 9.5C19 14.9 12 21 12 21Z"/><circle cx="12" cy="9.5" r="2.5"/>',
  tag: '<path d="M3.5 12.1V4.5C3.5 3.9 3.9 3.5 4.5 3.5H12.1C12.4 3.5 12.6 3.6 12.8 3.8L20.2 11.2C20.6 11.6 20.6 12.2 20.2 12.6L12.6 20.2C12.2 20.6 11.6 20.6 11.2 20.2L3.8 12.8C3.6 12.6 3.5 12.4 3.5 12.1Z"/><circle cx="8" cy="8" r="1.5"/>',
  pin: '<path d="M9 3H15L14 9L17 12V14H7V12L10 9L9 3Z"/><path d="M12 14V21"/>',
};

function postIcon(name) {
  const paths = POST_ICON_PATHS[name] || POST_ICON_PATHS.sparkle;
  return `<svg class="post-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${paths}</svg>`;
}

const POST_KINDS = {
  news: { label: 'News', icon: 'megaphone', theme: 'blue' },
  fundraiser: { label: 'Fundraiser', icon: 'coins', theme: 'rose' },
  sale: { label: 'Sale', icon: 'bag', theme: 'orange' },
  meeting: { label: 'Meeting', icon: 'people', theme: 'teal' },
  reminder: { label: 'Reminder', icon: 'clock', theme: 'gold' },
  event: { label: 'Event', icon: 'ticket', theme: 'purple' },
  custom: { label: 'Custom', icon: 'sparkle', theme: 'green' },
  // Not a post kind anyone picks: community service events shown as posts.
  outreach: { label: 'Community service', icon: 'handHeart', theme: 'green' },
};

// The icons a "custom" post may use (the server checks the same list).
const POST_CUSTOM_ICONS = ['sparkle', 'tree', 'palette', 'trophy', 'book', 'ball', 'music', 'cookie', 'ballot', 'bulb', 'leaf', 'heart'];

// A post's label and icon name: its kind's, or its own for a custom post.
function postKindOf(post) {
  const kind = POST_KINDS[post.kind] || POST_KINDS.news;
  if (post.kind !== 'custom') return kind;
  return { ...kind, label: post.customLabel || 'Custom', icon: POST_ICON_PATHS[post.customIcon] ? post.customIcon : kind.icon };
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
    post.eventDay || post.eventTime ? `<span class="post-chip">${postIcon('calendar')}${escapeHtml([postDay(post.eventDay), post.eventTime].filter(Boolean).join(' · '))}</span>` : '',
    post.location ? `<span class="post-chip">${postIcon('mapPin')}${escapeHtml(post.location)}</span>` : '',
    post.price ? `<span class="post-chip post-chip-price">${postIcon('tag')}${escapeHtml(post.price)}</span>` : '',
  ].join('');
  const posted = post.createdAt ? new Date(post.createdAt).toLocaleDateString('en-GB', { day: 'numeric', month: 'short' }) : 'Just now';
  const by = post.postedByName ? ` by ${escapeHtml(post.postedByName)}` : '';
  return `
    <article class="post-card post-theme-${postTheme(post)}${post.pinned ? ' is-pinned' : ''}"${postColourAttr(post)}${id ? ` id="${escapeHtml(id)}"` : ''}>
      <header class="post-band">
        ${logo}
        <span class="post-host">
          <strong>${escapeHtml(host.name)}</strong>
          <small>${post.kind === 'outreach' ? 'Outreach event' : host.type === 'club' ? 'Club post' : 'Official post'}${post.pinned ? ' · Pinned' : ''}</small>
        </span>
        <span class="post-kind">${postIcon(kind.icon)}${escapeHtml(kind.label)}</span>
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
