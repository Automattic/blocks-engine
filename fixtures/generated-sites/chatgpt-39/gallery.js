const slides = [...document.querySelectorAll('.backdrops img')];
const photos = [...document.querySelectorAll('.art')];
const dialog = document.querySelector('dialog');
const enlarged = document.querySelector('#enlarged');
let slide = 0, work = 0;
const index = i => (i + slides.length) % slides.length;
const number = i => String(i + 1).padStart(2, '0');

function displaySlide(i) {
  slide = index(i);
  slides.forEach((photo, n) => photo.classList.toggle('active', slide === n));
  document.querySelector('#current').textContent = number(slide);
  document.querySelector('.track').style.setProperty('--progress', (slide + 1) / slides.length);
  document.querySelector('#announcement').textContent =
    'Image ' + (slide + 1) + ' of ' + slides.length + '. ' + photos[slide].querySelector('img').alt;
}
function displayWork(i) {
  work = index(i);
  const image = photos[work].querySelector('img');
  const label = photos[work].nextElementSibling;
  enlarged.src = image.src;
  enlarged.alt = image.alt;
  document.querySelector('#caption').textContent = number(work) + ' / ' + number(slides.length - 1)
    + '   ' + label.firstElementChild.textContent + ', ' + label.lastChild.textContent;
  if (!dialog.open) dialog.showModal();
}
function change(direction) {
  if (dialog.open) displayWork(work + direction);
  else displaySlide(slide + direction);
}
photos.forEach((button, i) => button.onclick = () => displayWork(i));
document.querySelector('.view-all').onclick = () => displayWork(0);
document.querySelector('.close').onclick = () => dialog.close();
document.querySelectorAll('.previous').forEach(button => button.onclick = () => change(-1));
document.querySelectorAll('.next').forEach(button => button.onclick = () => change(1));
document.addEventListener('keydown', e => {
  if (e.altKey || e.metaKey || e.ctrlKey) return;
  if (!dialog.open && document.querySelector('.hero').getBoundingClientRect().bottom < window.innerHeight / 2) return;
  if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
    e.preventDefault();
    change(e.key === 'ArrowRight' ? 1 : -1);
  }
});
for (const area of [document.querySelector('.hero'), dialog]) {
  let start;
  area.addEventListener('touchstart', e => {start = e.touches.length === 1 ? e.touches[0] : null}, {passive:true});
  area.addEventListener('touchend', e => {
    if (!start || e.touches.length) return;
    const dx = e.changedTouches[0].clientX - start.clientX;
    const dy = e.changedTouches[0].clientY - start.clientY;
    if (Math.abs(dx) > Math.max(55, Math.abs(dy) * 1.5)) change(dx < 0 ? 1 : -1);
    start = null;
  }, {passive:true});
}
displaySlide(0);
