const menu = document.querySelector('.menu');
const closeMenu = () => menu.setAttribute('aria-expanded', 'false');
menu.addEventListener('click', () => menu.setAttribute('aria-expanded', String(menu.getAttribute('aria-expanded') !== 'true')));
document.addEventListener('click', event => {
  if (!menu.contains(event.target)) closeMenu();
});
document.addEventListener('keydown', event => {
  if (event.key === 'Escape' && menu.getAttribute('aria-expanded') === 'true') {
    closeMenu();
    menu.focus();
  }
});
const dialog = document.querySelector('dialog');
const form = document.getElementById('signup');
const draft = document.getElementById('draft');
const send = document.getElementById('send');
const start = () => {
  form.hidden = false;
  draft.hidden = true;
};
document.getElementById('join').onclick = () => dialog.showModal();
document.getElementById('close').onclick = () => dialog.close();
dialog.addEventListener('close', () => {
  form.reset();
  send.removeAttribute('href');
  draft.querySelector('textarea').value = '';
  start();
});
document.getElementById('edit').onclick = () => {
  start();
  form.elements.person.focus();
};
form.addEventListener('submit', event => {
  event.preventDefault();
  const data = new FormData(form);
  const body = [
    'Hello Team Maya,', '', 'I’d like to volunteer with the campaign.',
    'Name: ' + data.get('person').trim(), 'Email: ' + data.get('reply'),
    'Interest: ' + data.get('role'), 'Availability: ' + (data.get('availability').trim() || 'Let’s discuss')
  ].join('\n');
  draft.querySelector('textarea').value = body;
  send.href = document.querySelector('.email').href + '?subject=Volunteering%20with%20Team%20Maya&body=' + encodeURIComponent(body);
  form.hidden = true;
  draft.hidden = false;
  send.focus();
});
