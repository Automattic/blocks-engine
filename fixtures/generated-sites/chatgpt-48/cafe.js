const nav = document.querySelector('nav');
const toggle = document.querySelector('.toggle');
toggle.hidden = false;
function menu(open) {
  nav.classList.toggle('open', open);
  if (open) nav.querySelector('a').focus();
  toggle.setAttribute('aria-expanded', String(open));
  toggle.setAttribute('aria-label', open ? 'Menü schließen' : 'Menü öffnen');
}
toggle.addEventListener('click', () => menu(!nav.classList.contains('open')));
document.addEventListener('click', event => {
  if (!toggle.contains(event.target)) menu(false);
});
document.addEventListener('keydown', event => {
  if (event.key === 'Escape' && nav.classList.contains('open')) {
    menu(false);
    toggle.focus();
  }
});
const tabs = [...document.querySelectorAll('[role=tab]')];
function showCategory(active) {
  tabs.forEach((tab, index) => {
    const panel = document.getElementById(tab.getAttribute('aria-controls'));
    const selected = active === index;
    tab.setAttribute('aria-selected', String(selected));
    tab.tabIndex = selected ? 0 : -1;
    panel.hidden = !selected;
    panel.setAttribute('role', 'tabpanel');
    panel.setAttribute('aria-labelledby', tab.id);
    panel.tabIndex = 0;
  });
}
tabs.forEach((tab, index) => {
  tab.addEventListener('click', () => showCategory(index));
  tab.addEventListener('keydown', event => {
    const keys = {ArrowRight:index+1, ArrowLeft:index-1, Home:0, End:tabs.length-1};
    if (!Object.hasOwn(keys, event.key)) return;
    event.preventDefault();
    const next = (keys[event.key] + tabs.length) % tabs.length;
    showCategory(next);
    tabs[next].focus();
  });
});
showCategory(0);
document.querySelector('.tabs').hidden = false;

const photos = [...document.querySelectorAll('.photos img')];
const controls = document.querySelector('.controls');
let current = 0;
function changePhoto(step) {
  current = (current + step + photos.length) % photos.length;
  photos.forEach((photo, index) => photo.hidden = index !== current);
  controls.querySelector('b').textContent = String(current+1).padStart(2,'0');
}
controls.querySelectorAll('button').forEach((button, i) => {
  button.addEventListener('click', () => changePhoto(i ? 1 : -1));
});
controls.hidden = false;
let start;
const gallery = document.querySelector('.photos');
gallery.addEventListener('touchstart', event => start = event.touches[0], {passive:true});
gallery.addEventListener('touchend', event => {
  if (!start) return;
  const end = event.changedTouches[0];
  const dx = start.clientX - end.clientX;
  if (Math.abs(dx) > Math.max(45, Math.abs(start.clientY - end.clientY))) changePhoto(Math.sign(dx));
  start = null;
});
