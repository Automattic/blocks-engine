const menu = document.querySelector('.menu');
const nav = document.querySelector('nav');
function setMenu(open) {
  menu.setAttribute('aria-expanded', String(open));
  nav.classList.toggle('open', open);
}
menu.onclick = () => setMenu(!nav.classList.contains('open'));
nav.onclick = () => setMenu(false);
document.addEventListener('keydown', event => {
  if (event.key === 'Escape' && nav.classList.contains('open')) {
    setMenu(false);
    menu.focus();
  }
});
const photos = [...document.querySelectorAll('.stage img')];
let active = 0;
function slide(n) {
  active = (n + photos.length) % photos.length;
  photos.forEach((photo, i) => {
    photo.classList.toggle('current', i === active);
    photo.setAttribute('aria-hidden', String(i !== active));
  });
  const count = document.querySelector('.count span');
  count.textContent = String(active + 1).padStart(2,'0');
  count.setAttribute('aria-label', photos[active].alt);
  document.querySelector('.count i').style.setProperty('--value', (active+1)*100/photos.length + '%');
}
if (photos.length) {
  slide(0);
  document.querySelectorAll('.controls button').forEach((btn,i) => btn.onclick = () => slide(active + (i ? 1 : -1)));
}
const papers = [...document.querySelectorAll('.archive details')];
const query = document.getElementById('query');
const year = document.getElementById('year');
function filterPapers(){
  const words = query.value.toLowerCase().trim().split(/\s+/);
  papers.forEach(item => {
    const body = item.textContent.toLowerCase();
    item.hidden = (year.value !== '' && item.dataset.year !== year.value) || !words.every(word => body.includes(word));
  });
  document.getElementById('empty').hidden = papers.some(item => !item.hidden);
}
if (query) {
  query.oninput = year.onchange = filterPapers;
  filterPapers();
}
function locate(id) {
  const target = document.getElementById(id);
  if (!target) return;
  if (target.matches('.archive details')) {
    query.value = year.value = '';
    filterPapers();
    target.open = true;
  }
  target.scrollIntoView();
}
// Multi-page navigation
function jump(){locate(location.hash.slice(1))}
window.addEventListener('hashchange',jump);
window.addEventListener('load',jump);
