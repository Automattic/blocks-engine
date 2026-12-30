// Para ativar o contato, informe o número real com 55 e DDD, apenas dígitos.
const whatsapp = '';
const one = selector => document.querySelector(selector);
const all = selector => [...document.querySelectorAll(selector)];
const nav = one('nav');
const menu = one('.menu');
function toggleMenu(open) {
  menu.setAttribute('aria-expanded', String(open));
  nav.classList.toggle('open',open);
}
menu.onclick = () => toggleMenu(!nav.classList.contains('open'));
document.addEventListener('click', e => { if (!menu.contains(e.target)) toggleMenu(false); });
document.addEventListener('keydown', e => {
  if(e.key === 'Escape' && nav.classList.contains('open')) { toggleMenu(false); menu.focus(); }
});
const links = all('nav a');
function highlight() {
  const bottom = window.scrollY + innerHeight >= document.documentElement.scrollHeight - 3;
  const active = bottom ? links.at(-1) : links.filter(a => one(a.hash).getBoundingClientRect().top <= one('header').offsetHeight + 40).pop();
  links.forEach(a => a === active ? a.setAttribute('aria-current','location') : a.removeAttribute('aria-current'));
}
window.addEventListener('scroll',highlight,{passive:true});
window.addEventListener('resize',highlight);
highlight();

let index = 0;
const photos = all('.slides img');
function showPhoto(change) {
  index = (index + change + photos.length) % photos.length;
  photos.forEach((photo,i) => {
    photo.classList.toggle('active',i===index);
    photo.setAttribute('aria-hidden',String(i!==index));
  });
  one('.counter b').textContent = String(index+1).padStart(2,'0');
  one('.counter i').style.setProperty('--pos',index*100/photos.length+'%');
  one('.gallery .sr').textContent = 'Foto '+(index+1)+' de '+photos.length+'. '+photos[index].alt;
}
one('.next').onclick = () => showPhoto(1);
one('.prev').onclick = () => showPhoto(-1);
one('.gallery').onkeydown = e => {
  if(e.key === 'ArrowLeft') showPhoto(-1);
  if(e.key === 'ArrowRight') showPhoto(1);
};

const box = one('dialog');
const form = one('form');
const service = one('#service');
const when = one('#when');
const message = one('textarea');
const statusText = one('form small');
const notice = whatsapp ? 'O horário depende da confirmação da barbearia.' : statusText.textContent;
if (whatsapp) one('form button').textContent = 'Abrir WhatsApp';
function prepare() {
  const time = when.value.trim();
  message.value = 'Oi! Gostaria de agendar ' + service.value.toLowerCase() + (time ? ' para ' + time : '') + '. Vocês têm horário disponível?';
  statusText.textContent = notice;
}
all('[data-book]').forEach(button => button.onclick = () => {
  service.value = button.dataset.book || 'Corte';
  prepare();
  box.showModal();
});
one('.close').onclick = () => box.close();
box.onclick = e => {
  const r = box.getBoundingClientRect();
  if(e.target === box && (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom)) box.close();
};
form.oninput = prepare;
form.onsubmit = async e => {
  e.preventDefault();
  if(whatsapp) {
    window.open('https://wa.me/'+whatsapp+'?text='+encodeURIComponent(message.value),'_blank','noopener');
    return;
  }
  try {
    await navigator.clipboard.writeText(message.value);
    statusText.textContent = 'Mensagem copiada. Nenhum pedido foi enviado.';
  } catch {
    message.focus();
    message.select();
    statusText.textContent = 'Use a opção Copiar no texto selecionado. Nenhum pedido foi enviado.';
  }
};
