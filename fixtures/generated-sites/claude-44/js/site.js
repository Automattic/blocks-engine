// Home page: show one colour's route on the wall.
const buttons = document.querySelectorAll('.holds button');
const note = document.querySelector('#route-note');
if (buttons.length && note) {
  const start = note.textContent;
  const show = (name) => {
    document.querySelectorAll('.wall .route').forEach((img) => {
      if (img.dataset.src) { img.src = img.dataset.src; delete img.dataset.src; }
      img.classList.toggle('on', img.dataset.route === name);
    });
    buttons.forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.route === name)));
  };
  buttons.forEach((b) => b.addEventListener('click', () => {
    const off = b.getAttribute('aria-pressed') === 'true';
    show(off ? '' : b.dataset.route);
    note.textContent = off ? start : b.dataset.note;
  }));
}
// Hours page: highlight today.
const today = document.querySelector(`[data-day="${new Date().getDay()}"]`);
if (today) {
  today.classList.add('today');
  today.querySelector('th').append(' (today)');
}
