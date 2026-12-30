const select = selector => document.querySelector(selector);
const navigation = select('nav');
const toggle = select('.toggle');

function showNavigation(open) {
  navigation.classList.toggle('is-open', open);
  toggle.setAttribute('aria-expanded', String(open));
}
toggle.addEventListener('click', () => showNavigation(!navigation.classList.contains('is-open')));
document.addEventListener('click', event => {
  if (!toggle.contains(event.target)) showNavigation(false);
});
document.addEventListener('keydown', event => {
  if (event.key === 'Escape' && navigation.classList.contains('is-open')) {
    showNavigation(false);
    toggle.focus();
  }
});
const slides = Array.from(document.querySelectorAll('.scenes img'));
let current = 0;
function moveSlide(step) {
  current = (current + step + slides.length) % slides.length;
  slides.forEach((slide, index) => {
    slide.classList.toggle('current', index === current);
    slide.setAttribute('aria-hidden', String(index !== current));
  });
  select('.controls').classList.toggle('second', current === 1);
  select('.controls [role=status]').textContent = slides[current].alt;
}
select('.next').onclick = () => moveSlide(1);
select('.prev').onclick = () => moveSlide(-1);

const buttons = document.querySelectorAll('[data-filter]');
const dishes = document.querySelectorAll('[data-category]');
buttons.forEach(button => button.addEventListener('click', () => {
  buttons.forEach(option => option.setAttribute('aria-pressed', String(option === button)));
  const category = button.dataset.filter;
  dishes.forEach(dish => {
    dish.hidden = category !== 'all' && category !== dish.dataset.category;
  });
}));
