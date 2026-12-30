const $ = selector => document.querySelector(selector);
const all = selector => [...document.querySelectorAll(selector)];
const nav = $('#nav');
const toggle = $('.toggle');
function menu(open) {
  nav.classList.toggle('open', open);
  toggle.setAttribute('aria-expanded', String(open));
}
toggle.onclick = () => menu(!nav.classList.contains('open'));
document.addEventListener('click', e => { if (!toggle.contains(e.target)) menu(false); });
document.addEventListener('keydown', e => {
  if (e.key === 'Escape' && nav.classList.contains('open')) {
    menu(false);
    toggle.focus();
  }
});
const links = all('nav a');
function highlight() {
  let active = links.filter(link => $(link.hash).getBoundingClientRect().top <= innerHeight * .33).pop();
  if (scrollY + innerHeight >= document.documentElement.scrollHeight - 2) active = links.at(-1);
  links.forEach(link => link === active ? link.setAttribute('aria-current','location') : link.removeAttribute('aria-current'));
}
window.addEventListener('scroll',highlight,{passive:true});
highlight();

const track = $('.cards');
const detail = $('#detail');
function move(direction) {
  const max = track.scrollWidth - track.clientWidth;
  const step = track.children[1].offsetLeft - track.children[0].offsetLeft;
  let left = track.scrollLeft + direction * step;
  if (direction > 0 && track.scrollLeft >= max - 3) left = 0;
  if (direction < 0 && track.scrollLeft <= 3) left = max;
  track.scrollTo({left,behavior:matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth'});
}
$('.prev').onclick = () => move(-1);
$('.next').onclick = () => move(1);
all('.card button').forEach(button => {
  button.onclick = () => {
    const urgent = button.dataset.detail === '0';
    $('#detail-title').textContent = button.querySelector('.card-title').textContent;
    $('.detail-img').src = button.querySelector('img').src;
    $('.info p').textContent = button.nextElementSibling.textContent;
    $('.info .yellow').hidden = !urgent;
    $('.info .black').hidden = urgent;
    detail.showModal();
  };
});
$('.close').onclick = () => detail.close();
detail.onclick = event => {
  if (event.target === detail) detail.close();
};
$('.info .black').onclick = () => {
  const job = $('#job');
  if (!job.value || job.value === job.dataset.suggestion) {
    job.value = $('#detail-title').textContent + ' — ';
    job.dataset.suggestion = job.value;
  }
  detail.close();
};

// Districts match the four groups listed under Areas we cover.
const districts = [
  Array.from({length:16},(_,i) => 'BS'+(i+1)),
  ['BA1','BA2'], ['BS32','BS34','BS36'], ['BS30','BS31']
];
const groups = all('.areas-list details');
const normalize = text => text.toUpperCase().replace(/[^A-Z0-9]/g,'');
const towns = groups.map(group => [group.querySelector('summary').firstChild.textContent,
  ...group.querySelector('p').textContent.split(',')].map(normalize));
$('#place').oninput = () => { $('#result').textContent = ''; };
$('#check').onsubmit = event => {
  event.preventDefault();
  const value = normalize($('#place').value);
  const code = value.match(/^([A-Z]{1,2}[0-9]{1,2})(?:[0-9][A-Z]{2})?$/);
  const index = groups.findIndex((group,i) => towns[i].includes(value) || (code && districts[i].includes(code[1])));
  groups.forEach((group,i) => group.open = i === index);
  $('#result').textContent = !value ? 'Please enter a town or postcode.' : index < 0 ?
    'This area isn’t listed. Call 0117 496 0128 to check with us.' :
    'Yes, we cover ' + (code ? code[1] : $('#place').value.trim()) + '. Call for an emergency or request a quote below.';
  if (code && index >= 0) $('#postcode').value = $('#place').value.trim().toUpperCase();
};
$('#enquiry').onsubmit = event => {
  event.preventDefault();
  const fields = new FormData(event.target);
  const body = 'Hello Voltline,\n\nI’d like a quote for the following work.\n\n' + fields.get('job').trim() +
    '\n\nPostcode: ' + fields.get('postcode').trim() + '\nName: ' + fields.get('name').trim();
  $('#email-status').textContent = 'If your email app didn’t open, copy the details above into an email to hello@voltline.example.';
  location.href = 'mailto:hello@voltline.example?subject=Electrical%20quote%20request&body=' + encodeURIComponent(body);
};
