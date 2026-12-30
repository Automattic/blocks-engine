const menu = document.querySelector('.menu');
const nav = document.querySelector('nav');
function toggleMenu(visible) {
  menu.setAttribute('aria-expanded', String(visible));
  nav.classList.toggle('open', visible);
}
menu.addEventListener('click', () => toggleMenu(!nav.classList.contains('open')));
document.addEventListener('click', e => {
  if (!menu.contains(e.target)) toggleMenu(false);
});
document.addEventListener('keydown', e => {
  if (e.key === 'Escape' && nav.classList.contains('open')) {
    toggleMenu(false);
    menu.focus();
  }
});
const lesson = document.querySelector('#lesson');
const checkout = document.querySelector('#checkout');
document.querySelectorAll('[data-lesson]').forEach(trigger => {
  trigger.addEventListener('click', () => {
    checkout.close();
    lesson.showModal();
  });
});
document.querySelector('#enroll').addEventListener('click', () => checkout.showModal());
document.querySelectorAll('dialog').forEach(dialog => {
  dialog.addEventListener('click', e => {
    const r = dialog.getBoundingClientRect();
    if (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom) dialog.close();
  });
});

// A silent count for practising downstrokes.
const pulse = document.querySelector('#pulse');
const tempo = document.querySelector('#tempo');
const beats = [...document.querySelectorAll('.beats b')];
let timer;
function stop() {
  clearInterval(timer);
  timer = null;
  beats.forEach(beat => beat.classList.remove('hit'));
  pulse.textContent = 'Start beat';
}
function start() {
  stop();
  let index = 0;
  const tick = () => {
    beats.forEach((beat, i) => beat.classList.toggle('hit', i === index));
    index = (index + 1) % 4;
  };
  tick();
  timer = setInterval(tick, 60000 / Number(tempo.value));
  pulse.textContent = 'Stop beat';
}
pulse.addEventListener('click', () => timer ? stop() : start());
tempo.addEventListener('change', () => { if (timer) start(); });
lesson.addEventListener('close', stop);
