document.documentElement.classList.add('js');
const one = selector => document.querySelector(selector);
const menu = one('#menu');
const toggle = one('.menu-btn');
function showMenu(open) {
  toggle.setAttribute('aria-expanded', open);
  menu.classList.toggle('open', open);
}
toggle.addEventListener('click', () => showMenu(!menu.classList.contains('open')));
document.addEventListener('click', event => {
  if (!toggle.contains(event.target)) showMenu(false);
});
document.addEventListener('keydown', event => {
  if (event.key === 'Escape' && menu.classList.contains('open')) {
    showMenu(false);
    toggle.focus();
  }
});
const stories = Array.from(document.querySelectorAll('.story'));
let current = 0;
function changeStory(step) {
  current = (current + step + stories.length) % stories.length;
  stories.forEach((item, index) => { item.hidden = index !== current; });
  one('#count').textContent = [current + 1,stories.length].map(n => String(n).padStart(2,'0')).join(' / ');
}
changeStory(0);
document.querySelectorAll('[data-step]').forEach(button =>
  button.addEventListener('click', () => changeStory(Number(button.dataset.step)))
);
const plan = one('#package');
document.querySelectorAll('[data-plan]').forEach(link => {
  link.addEventListener('click', () => { plan.value = link.dataset.plan; });
});
one('[data-compare]').addEventListener('click', () => one('#comparison').showModal());
one('#comparison a').addEventListener('click', () => { plan.selectedIndex = 0; });
document.querySelectorAll('dialog').forEach(dialog => {
  dialog.querySelectorAll('.close, a').forEach(control =>
    control.addEventListener('click', () => dialog.close())
  );
  dialog.addEventListener('click', event => {
    if (event.target !== dialog) return;
    const rect = dialog.getBoundingClientRect();
    if (event.clientX < rect.left || event.clientX > rect.right ||
        event.clientY < rect.top || event.clientY > rect.bottom) dialog.close();
  });
});
const draft = one('#draft');
const message = one('#draft textarea');
const copy = one('#copy');
one('#enquiry').addEventListener('submit', event => {
  event.preventDefault();
  const interest = plan.selectedIndex === 0 ? 'I’d love some help choosing a package.' : 'I’m interested in ' + plan.value + '.';
  message.value = ['Hi Alex,', '', interest + ' Could we arrange a free intro call?', '', one('#goal').value.trim(), '', 'Thanks,', one('#name').value.trim()].join('\n');
  copy.textContent = 'Copy message';
  draft.showModal();
});
copy.addEventListener('click', async () => {
  try {
    await navigator.clipboard.writeText(message.value);
    copy.textContent = 'Message copied';
  } catch {
    message.focus();
    message.select();
    copy.textContent = document.execCommand('copy') ? 'Message copied' : 'Use your device’s Copy command';
  }
});
