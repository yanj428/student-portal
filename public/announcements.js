async function loadWeeklySlide() {
  const data = await fetchJson('/api/content');
  if (!data) return;

  // The slide is either a link (a button that opens it) or an embed (shown on the page).
  const slide = data.content.weeklySlide || {};
  if (slide.canvaEmbedUrl) document.getElementById('slide-link').href = slide.canvaEmbedUrl;
  document.getElementById('slide-link-wrap').hidden = !slide.canvaEmbedUrl;

  const embedFrame = document.getElementById('slide-embed-frame');
  document.getElementById('slide-embed').hidden = !slide.embedUrl;
  if (slide.embedUrl) {
    // The page re-checks every minute; only reload the frame when the slide changed.
    if (embedFrame.getAttribute('src') !== slide.embedUrl) embedFrame.setAttribute('src', slide.embedUrl);
    document.getElementById('slide-embed-open').href = slide.embedUrl.replace(/[?&]embed(=[^&]*)?$/, '');
  } else if (embedFrame.getAttribute('src')) {
    embedFrame.removeAttribute('src');
  }
  document.getElementById('slide-empty').hidden = !!(slide.canvaEmbedUrl || slide.embedUrl);

  const weekLabelEl = document.getElementById('week-label');
  weekLabelEl.textContent = slide.weekLabel || '';
  weekLabelEl.hidden = !slide.weekLabel;
}

async function loadSlideArchive() {
  const data = await fetchJson('/api/slide-archive');
  if (!data) return;

  renderList(
    document.getElementById('archive-list'),
    document.getElementById('archive-empty'),
    data.slides,
    'div',
    'archive-item',
    (slide) => {
      const archived = new Date(slide.archivedAt).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
      return `
        <span class="archive-item-label">${escapeHtml(slide.weekLabel)}<span class="archive-item-date">Archived ${archived}</span></span>
        <a class="archive-view-link" href="${escapeHtml(slide.canvaEmbedUrl)}" target="_blank" rel="noopener">View slide</a>`;
    }
  );
}

// Posts from the Student Council and the clubs, and community service events,
// as cards (post-card.js), with All / Student Council / Clubs / Community
// service filter buttons.
let newsPosts = [];
let newsFilter = 'all';

function renderNews() {
  const list = document.getElementById('news-list');
  const empty = document.getElementById('news-empty');
  const shown = newsPosts.filter((a) => newsFilter === 'all' || postSource(a) === newsFilter);
  list.innerHTML = shown.map((a) => postCardHtml(a, { id: `post-${a.id}` })).join('');
  empty.hidden = shown.length > 0;
}

document.getElementById('news-filters').addEventListener('click', (e) => {
  const button = e.target.closest('[data-filter]');
  if (!button) return;
  newsFilter = button.dataset.filter;
  document.querySelectorAll('#news-filters [data-filter]').forEach((b) => b.setAttribute('aria-pressed', String(b === button)));
  renderNews();
});

async function loadNews() {
  const posts = await loadLatestPosts();
  if (!posts) return;
  newsPosts = posts;
  document.getElementById('news-section').hidden = newsPosts.length === 0;
  // The filters only help when posts come from more than one place; each
  // button shows only when there is something to show.
  const sources = new Set(newsPosts.map(postSource));
  document.querySelectorAll('#news-filters [data-filter]').forEach((b) => {
    b.hidden = b.dataset.filter !== 'all' && !sources.has(b.dataset.filter);
  });
  if (newsFilter !== 'all' && !sources.has(newsFilter)) {
    newsFilter = 'all';
    document.querySelectorAll('#news-filters [data-filter]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.filter === 'all')));
  }
  document.getElementById('news-filters').hidden = sources.size < 2;
  renderNews();
  // A home page link points at one post: bring it into view once.
  if (location.hash.startsWith('#post-') && !loadNews.scrolled) {
    const target = document.getElementById(location.hash.slice(1));
    if (target) {
      loadNews.scrolled = true;
      target.scrollIntoView({ block: 'start' });
      target.classList.add('is-highlighted');
    }
  }
}

function loadAnnouncementsPage() {
  loadWeeklySlide();
  loadNews();
  loadSlideArchive();
}

loadAnnouncementsPage();

// A tab left open while the admin changes the slide would otherwise keep
// showing the old one until a manual reload, so the page re-checks when it is
// switched back to or restored from the back button, and every minute while
// it is in view.
document.addEventListener('visibilitychange', () => {
  if (!document.hidden) loadAnnouncementsPage();
});
window.addEventListener('pageshow', (event) => {
  if (event.persisted) loadAnnouncementsPage();
});
setInterval(() => {
  if (!document.hidden) loadAnnouncementsPage();
}, 60 * 1000);
