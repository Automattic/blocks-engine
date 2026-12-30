const one = selector => document.querySelector(selector);
const all = selector => [...document.querySelectorAll(selector)];

// The menu collapses on phones and smaller tablets.
const toggle = one('.toggle');
const menu = one('#menu');
function setMenu(open) {
  menu.classList.toggle('open', open);
  toggle.setAttribute('aria-expanded', String(open));
  toggle.setAttribute('aria-label', open ? 'Close menu' : 'Open menu');
}
toggle.addEventListener('click', () => setMenu(!menu.classList.contains('open')));
document.addEventListener('click', e => {
  if (!toggle.contains(e.target)) setMenu(false);
});
document.addEventListener('keydown', e => {
  if (e.key === 'Escape' && menu.classList.contains('open')) {
    setMenu(false);
    toggle.focus();
  }
});

// The featured photos only change on request.
const slides = all('.feature img');
let slide = 0;
function showSlide(step) {
  slide = (slide + step + slides.length) % slides.length;
  slides.forEach((image,i) => {
    image.classList.toggle('selected', slide === i);
    image.setAttribute('aria-hidden', String(slide !== i));
  });
  one('#number').textContent = String(slide+1).padStart(2,'0');
  one('#slide-name').textContent = (slide+1) + ' of ' + slides.length + '. ' + slides[slide].alt;
}
one('.hero .prev').onclick = () => showSlide(-1);
one('.hero .next').onclick = () => showSlide(1);

const viewer = one('#viewer');
const cards = all('.gallery button');
let current = 0;
function displayCake(i) {
  current = (i + cards.length) % cards.length;
  const card = cards[current];
  const photo = card.querySelector('img');
  one('#viewer img').src = photo.src;
  one('#viewer img').alt = photo.alt;
  one('#cake-name').textContent = card.querySelector('span').textContent.trim();
  one('.details p').textContent = card.dataset.note;
}
cards.forEach((card,i) => card.onclick = () => {
  displayCake(i);
  viewer.showModal();
});
one('#viewer .prev').onclick = () => displayCake(current-1);
one('#viewer .next').onclick = () => displayCake(current+1);
one('#viewer .close').onclick = () => viewer.close();
viewer.addEventListener('keydown', e => {
  if (e.key === 'ArrowLeft') displayCake(current-1);
  if (e.key === 'ArrowRight') displayCake(current+1);
});
viewer.addEventListener('click', e => {
  if (e.target === viewer) viewer.close();
});

const form = one('#enquiry');
const draft = one('#draft');
one('.details a').onclick = () => {
  const field = form.elements.ideas;
  const cake = one('#cake-name').textContent;
  if (!field.value.includes(cake)) {
    field.value += (field.value ? '\n' : '') + "We like the " + cake + " cake.";
    draft.hidden = true;
  }
  viewer.close();
};

// Local preview only. No data is stored or submitted to a server.
form.addEventListener('input', () => { draft.hidden = true; });
form.addEventListener('submit', e => {
  e.preventDefault();
  const data = new FormData(form);
  const email = [
    'Hello Fleur & Flour,',
    '',
    'We’d like to ask about a wedding cake.',
    'Date: ' + (data.get('date') || 'To be confirmed'),
    'Guests: ' + (data.get('guests') || 'To be confirmed'),
    '',
    data.get('ideas').trim(),
    '',
    data.get('name').trim(),
    data.get('email').trim()
  ].join('\n');
  one('#draft textarea').value = email;
  one('#email-link').href = one('#address').getAttribute('href') +
    '?subject=' + encodeURIComponent('Wedding cake enquiry') + '&body=' + encodeURIComponent(email);
  draft.hidden = false;
  one('#draft textarea').focus({preventScroll:true});
  draft.scrollIntoView({block:'center'});
});
