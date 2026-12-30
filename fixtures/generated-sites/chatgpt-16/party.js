const menu = document.querySelector('#toggle');
const nav = document.querySelector('#navigation');
function setMenu(open) {
  menu.setAttribute('aria-expanded', String(open));
  nav.classList.toggle('open',open);
}
menu.addEventListener('click', () => setMenu(!nav.classList.contains('open')));
document.addEventListener('click', e => {
  if (!menu.contains(e.target)) setMenu(false);
});
document.addEventListener('keydown', e => {
  if (e.key === 'Escape' && nav.classList.contains('open')) {
    setMenu(false);
    menu.focus();
  }
});
function activeLink(){
  for (const link of nav.querySelectorAll('a')) {
    if (link.hash === (location.hash || '#home')) link.setAttribute('aria-current','location');
    else link.removeAttribute('aria-current');
  }
}
window.addEventListener('hashchange', activeLink);
activeLink();

const form = document.getElementById('enquiry');
const result = document.querySelector('#result');
const output = result.querySelector('textarea');
const statusText = result.querySelector('[role=status]');
const today = new Date();
today.setMinutes(today.getMinutes()-today.getTimezoneOffset());
form.elements.date.min = today.toISOString().slice(0,10);
document.querySelectorAll('[data-party]').forEach(link => {
  link.addEventListener('click', () => {
    form.elements.package.value = link.dataset.party;
    result.hidden = true;
  });
});
form.addEventListener('input', () => result.hidden=true);
form.addEventListener('submit', event => {
  event.preventDefault();
  const fields = new FormData(form);
  const date = new Date(fields.get('date')+'T12:00:00').toLocaleDateString('en-CA',{dateStyle:'long'});
  const choice = fields.get('package');
  const party = choice === 'Help me choose' ? 'Could you help me pick a package?' : 'We’re interested in '+choice+'.';
  output.value = 'Hi Poppy! Are you available on '+date+' for a birthday party in '+fields.get('town').trim()+'? We’re expecting '+fields.get('guests')+(fields.get('guests') === '1' ? ' child. ' : ' kids. ')+party+' Could you send me a quote? Thanks!';
  result.hidden = false;
  statusText.textContent='';
  result.focus();
  result.scrollIntoView({block:'nearest'});
});
document.querySelector('#copy').addEventListener('click',async () => {
  try {
    await navigator.clipboard.writeText(output.value);
    statusText.textContent='Copied!';
  } catch {
    output.focus();
    output.select();
    statusText.textContent='Message selected. Use Copy on your device.';
  }
});
