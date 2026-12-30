const menu = document.querySelector('.menu');
const navigation = document.querySelector('#navigation');
function toggleMenu(open) {
  navigation.classList.toggle('visible', open);
  menu.setAttribute('aria-expanded', String(open));
}
menu.addEventListener('click', () => toggleMenu(!navigation.classList.contains('visible')));
document.addEventListener('click', event => {
  if (!menu.contains(event.target)) toggleMenu(false);
});
document.addEventListener('keydown', event => {
  if (event.key === 'Escape' && navigation.classList.contains('visible')) {
    toggleMenu(false);
    menu.focus();
  }
});
const form = document.querySelector('#enquiry');
const output = document.querySelector('.output');
const draft = document.querySelector('#draft');
const statusText = document.querySelector('#status');
const levels = document.querySelectorAll('[data-level]');
levels.forEach(button => {
  button.addEventListener('click', () => {
    const level = button.dataset.level;
    levels.forEach(item => item.setAttribute('aria-pressed',String(item === button)));
    document.querySelectorAll('[data-course]').forEach(item => {
      item.hidden = item.dataset.course !== level;
    });
    if (output.hidden) form.elements.level.value = level;
  });
});
form.addEventListener('input', event => {
  if (event.target !== draft) output.hidden = true;
  statusText.textContent = '';
});
form.addEventListener('submit', event => {
  event.preventDefault();
  const {level,subject,message} = form.elements;
  const course = subject.value === 'Both' ? 'maths and physics' : subject.value.toLowerCase();
  draft.value = ['Hello,', 'I’m interested in ' + level.value + ' ' + course + ' tutoring.', message.value.trim(), 'Could you let me know your availability and rates?', 'Thank you!'].filter(Boolean).join('\n\n');
  output.hidden = false;
  statusText.textContent = '';
  draft.focus();
});
document.querySelector('#copy').addEventListener('click', async () => {
  try {
    await navigator.clipboard.writeText(draft.value);
    statusText.textContent = 'Copied';
  } catch {
    draft.focus();
    draft.select();
    statusText.textContent = 'Text selected. Use Copy on your device.';
  }
});
