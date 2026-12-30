// Add the property email here to enable the email app link after review.
const propertyEmail = '';
const $ = (query, scope = document) => scope.querySelector(query);
const all = query => [...document.querySelectorAll(query)];

const menu = $('.menu');
function toggleMenu(open) {
  menu.setAttribute('aria-expanded', String(open));
  $('#nav').classList.toggle('open', open);
}
menu.onclick = () => toggleMenu(menu.getAttribute('aria-expanded') !== 'true');
document.addEventListener('click', e => {
  if (!menu.contains(e.target)) toggleMenu(false);
});
document.addEventListener('keydown', e => {
  if (e.key === 'Escape' && $('#nav').classList.contains('open')) {
    toggleMenu(false);
    menu.focus();
  }
});
const pictures = all('.photos img');
let current = 0;
function move(direction) {
  current = (current + direction + pictures.length) % pictures.length;
  pictures.forEach((img, i) => {
    img.classList.toggle('active', i === current);
    img.setAttribute('aria-hidden', String(i !== current));
  });
  $('#number').textContent = String(current + 1).padStart(2, '0');
  $('.track').style.setProperty('--step', (100 * current) + '%');
  $('#announcement').textContent = pictures[current].alt;
}
all('.gallery button').forEach((button, i) => button.onclick = () => move(i ? 1 : -1));

const rooms = all('.room');
const details = $('#details'), enquiry = $('#enquire'), choice = $('#choice');
const arrival = $('#arrival'), departure = $('#departure'), guests = $('#guests');
all('dialog').forEach(dialog => {
  $('.close',dialog).onclick = () => dialog.close();
  dialog.onclick = event => {
    if (event.target === dialog) {
      const r = dialog.getBoundingClientRect();
      if(event.clientX < r.left || event.clientX > r.right || event.clientY < r.top || event.clientY > r.bottom) dialog.close();
    }
  };
});
rooms.forEach((room, i) => {
  const name = $('h3',room).textContent;
  choice.add(new Option(name, i));
  $('.detail',room).onclick = () => {
    const content = $('.contents', details);
    const info = document.createElement('div');
    info.className = 'inner';
    const title = document.createElement('h2');
    title.id = 'roomTitle';
    title.textContent = name;
    info.append(title, ...['.type','.price','.more'].map(sel => $(sel,room).cloneNode(true)));
    content.replaceChildren($('img',room).cloneNode(true), info);
    $('#ask').onclick = () => {details.close(); openEnquiry(i)};
    details.showModal();
    details.scrollTop = 0;
  };
});
const day = 86400000;
const iso = date => date.toISOString().slice(0,10);
function openEnquiry(i) {
  if (i !== undefined) choice.value = i;
  const now = new Date();
  arrival.min = iso(new Date(Date.UTC(now.getFullYear(),now.getMonth(),now.getDate())));
  calculate();
  enquiry.showModal();
  enquiry.scrollTop = 0;
}
all('[data-enquire]').forEach(a => a.onclick = e => {e.preventDefault();openEnquiry()});
function calculate() {
  $('#draft').hidden = true;
  $('#status').textContent = '';
  $('#stay button').hidden = false;
  const start = arrival.valueAsNumber;
  departure.min = iso(new Date((Number.isFinite(start) ? start : Date.parse(arrival.min)) + day));
  if (departure.value && departure.value < departure.min) departure.value = '';
  const nights = (departure.valueAsNumber - start) / day;
  const rate = Number(rooms[choice.value].dataset.price);
  $('#estimate').textContent = nights > 0 && arrival.validity.valid
    ? nights + (nights === 1 ? ' night' : ' nights') + ' × £' + rate + ' = £' + (nights * rate).toLocaleString('en-GB') + ' with breakfast'
    : '£' + rate + ' per night with breakfast';
}
$('#stay').oninput = calculate;
const format = input => input.valueAsDate.toLocaleDateString('en-GB', {day:'numeric',month:'long',year:'numeric',timeZone:'UTC'});
if (propertyEmail) $('#preview').hidden = true;
$('#stay').onsubmit = e => {
  e.preventDefault();
  const name = choice.selectedOptions[0].textContent;
  const body = 'Hello Fellmere,\n\nIs ' + name + ' available for ' + guests.selectedOptions[0].textContent + ' from ' + format(arrival) + ' to ' + format(departure) + '? Could you confirm the total price including breakfast?\n\nMany thanks!';
  if (propertyEmail) {
    $('#email').href = 'mailto:' + propertyEmail + '?subject=' + encodeURIComponent('Room enquiry – ' + name) + '&body=' + encodeURIComponent(body);
    $('#email').hidden = false;
  }
  $('#draft textarea').value = body;
  $('#draft').hidden = false;
  $('#stay button').hidden = true;
  $('#draft textarea').focus();
  $('#draft').scrollIntoView({block:'nearest'});
};
$('#copy').onclick = async () => {
  const message = $('#draft textarea');
  message.select();
  try {
    await navigator.clipboard.writeText(message.value);
    $('#status').textContent = 'Copied';
  } catch {
    $('#status').textContent = document.execCommand('copy') ? 'Copied' : 'Select Copy to copy the highlighted text.';
  }
};
