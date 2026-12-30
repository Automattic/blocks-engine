// Mobile menu
var btn = document.querySelector('.menu-button');
var nav = document.getElementById('site-nav');
document.documentElement.classList.add('js');
btn.addEventListener('click', function () {
  var open = nav.classList.toggle('is-open');
  btn.setAttribute('aria-expanded', open);
  btn.textContent = open ? 'Close' : 'Menu';
});
// Contact form: not connected in this draft
var form = document.getElementById('message');
if (form) form.addEventListener('submit', function (e) {
  e.preventDefault();
  form.querySelector('.form-status').textContent = 'This is a design draft, so your message was not sent. Please call the office.';
});
