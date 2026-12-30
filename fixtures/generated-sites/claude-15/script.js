// The site works without this file: the menu stays open and every object is shown.
document.documentElement.classList.add('js');
const btn = document.querySelector('.menu-btn'), nav = document.querySelector('.site-nav');
btn.addEventListener('click', () => {
  btn.setAttribute('aria-expanded', nav.classList.toggle('open'));
});
const filters = document.querySelector('.filters');
if (filters) {
  filters.hidden = false;
  const items = [...document.querySelectorAll('.objects article')], count = document.querySelector('#count');
  const show = kind => {
    let n = 0;
    items.forEach(i => { i.hidden = kind !== 'all' && i.dataset.kind !== kind; if (!i.hidden) n++; });
    filters.querySelectorAll('button').forEach(b => b.setAttribute('aria-pressed', b.dataset.show === kind));
    count.textContent = `Showing ${n} of ${items.length} objects`;
  };
  filters.addEventListener('click', e => { if (e.target.dataset.show) show(e.target.dataset.show); });
}
