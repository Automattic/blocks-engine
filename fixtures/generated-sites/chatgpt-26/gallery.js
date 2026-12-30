const menu = document.querySelector('.menu');
const nav = document.querySelector('nav');
function setMenu(open) {
  menu.setAttribute('aria-expanded', String(open));
  menu.setAttribute('aria-label', open ? 'Close menu' : 'Open menu');
}
menu.addEventListener('click', () => setMenu(menu.getAttribute('aria-expanded') !== 'true'));
document.addEventListener('click', e => {
  if (!menu.contains(e.target)) setMenu(false);
});
document.addEventListener('keydown', e => {
  if (e.key === 'Escape' && menu.getAttribute('aria-expanded') === 'true') {
    setMenu(false);
    menu.focus();
  }
});
nav.addEventListener('focusout', e => {
  if (!nav.contains(e.relatedTarget) && e.relatedTarget !== menu) setMenu(false);
});

const filters = Array.from(document.querySelectorAll('.filters button'));
const cards = Array.from(document.querySelectorAll('.gallery article'));
const modal = document.querySelector('dialog');
const photo = modal.querySelector('img');
let visible = cards.slice();
let selected = 0;

filters.forEach(filter => filter.addEventListener('click', () => {
  filters.forEach(btn => btn.setAttribute('aria-pressed', String(btn === filter)));
  const era = filter.textContent;
  cards.forEach(card => card.hidden = era !== 'All' && card.dataset.era !== era);
  visible = cards.filter(card => !card.hidden);
  document.querySelector('sup').textContent = '(' + visible.length + ')';
}));

function showRadio(index) {
  selected = (index + visible.length) % visible.length;
  const card = visible[selected];
  const source = card.querySelector('img');
  photo.src = source.src;
  photo.alt = source.alt;
  modal.querySelector('#title').textContent = card.querySelector('h3').textContent;
  modal.querySelector('#decade').textContent = card.dataset.era;
  modal.querySelector('#count').textContent = (selected + 1) + ' / ' + visible.length;
  modal.querySelector('#description').textContent = card.querySelector('p').textContent;
  modal.scrollTop = 0;
}
cards.forEach(card => card.querySelector('a').addEventListener('click', e => {
  if (e.ctrlKey || e.metaKey || e.shiftKey || !modal.showModal) return;
  e.preventDefault();
  showRadio(visible.indexOf(card));
  modal.showModal();
}));
modal.querySelector('.close').addEventListener('click', () => modal.close());
modal.addEventListener('click', e => { if (e.target === modal) modal.close(); });
modal.querySelector('#next').addEventListener('click', () => showRadio(selected + 1));
modal.querySelector('#prev').addEventListener('click', () => showRadio(selected - 1));
modal.addEventListener('keydown', e => {
  if (e.key === 'ArrowRight') showRadio(selected + 1);
  if (e.key === 'ArrowLeft') showRadio(selected - 1);
});
let touch;
photo.addEventListener('touchstart', e => { touch = e.touches[0]; }, {passive:true});
photo.addEventListener('touchend', e => {
  if (!touch || e.touches.length) return;
  const dx = e.changedTouches[0].clientX - touch.clientX;
  const dy = e.changedTouches[0].clientY - touch.clientY;
  if (Math.abs(dx) > 50 && Math.abs(dx) > 1.5 * Math.abs(dy)) showRadio(selected + (dx < 0 ? 1 : -1));
  touch = null;
}, {passive:true});
