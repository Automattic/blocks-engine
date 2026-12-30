const toggle = document.querySelector('.menu-btn');
const nav = document.querySelector('#menu');
function showMenu(open) {
  toggle.setAttribute('aria-expanded', String(open));
  nav.classList.toggle('visible', open);
}
toggle.addEventListener('click', () => {
  showMenu(!nav.classList.contains('visible'));
  if (nav.classList.contains('visible')) nav.querySelector('a').focus({preventScroll:true});
});
document.addEventListener('click', e => {
  if (!toggle.contains(e.target)) showMenu(false);
});
document.addEventListener('keydown', e => {
  if (e.key === 'Escape' && nav.classList.contains('visible')) {
    showMenu(false);
    toggle.focus();
  }
});
document.querySelector('header').addEventListener('focusout', e => {
  if (e.relatedTarget && !e.currentTarget.contains(e.relatedTarget)) showMenu(false);
});

const dialog = document.querySelector('dialog');
document.querySelectorAll('.dates a').forEach(link => {
  link.addEventListener('click', e => {
    if (!dialog.showModal || e.ctrlKey || e.metaKey || e.shiftKey) return;
    e.preventDefault();
    const date = link.querySelector('span').firstChild.textContent;
    const time = link.querySelector('small').textContent;
    document.querySelector('#chosen').textContent = date + ' · ' + time;
    const body = 'Hello Little Meadow,\n\nCould we visit on ' + date + ' (' + time + ')?\n\nAdults attending: \nChildren attending: \n\nThank you,\n';
    document.querySelector('#email').href = link.href + '&body=' + encodeURIComponent(body);
    dialog.showModal();
  });
});
dialog.addEventListener('click', e => {
  if (e.target !== dialog) return;
  const box = dialog.getBoundingClientRect();
  if (e.clientX < box.left || e.clientX > box.right || e.clientY < box.top || e.clientY > box.bottom) dialog.close();
});
