const find = selector => document.querySelector(selector);
const all = selector => Array.from(document.querySelectorAll(selector));
const products = all('.bags article');
const slides = all('.photographs img');
const dialog = find('#detail');
let current = 0;
function changeSlide(step) {
  current = (current + step + slides.length) % slides.length;
  slides.forEach((slide, i) => {
    slide.classList.toggle('shown', i === current);
    slide.setAttribute('aria-hidden', i !== current);
  });
  find('#position').textContent = String(current+1).padStart(2,'0');
  find('.track').style.setProperty('--shift', current*100+'%');
  find('#featured span').textContent = products[current].querySelector('.title').textContent;
}
find('#previous').onclick = () => changeSlide(-1);
find('#next').onclick = () => changeSlide(1);
let start;
find('.hero').addEventListener('touchstart', e => {start = e.touches[0]}, {passive:true});
find('.hero').addEventListener('touchend', e => {
  if (!start || e.touches.length) return;
  const x = e.changedTouches[0].clientX - start.clientX;
  const y = e.changedTouches[0].clientY - start.clientY;
  if (Math.abs(x)>55 && Math.abs(y)<Math.abs(x)*0.6) changeSlide(x<0?1:-1);
  start = null;
});
const filters = all('.filters button');
filters.forEach(filter => filter.onclick = () => {
  filters.forEach(button => button.setAttribute('aria-pressed', button === filter));
  const choice = filter.dataset.show;
  products.forEach(product => {
    product.hidden = choice !== 'all' && !product.dataset.style.split(' ').includes(choice);
  });
  const count = products.filter(product => !product.hidden).length;
  find('#count').textContent = count + (count === 1 ? ' bag shown' : ' bags shown');
});

function showBag(product) {
  const name = product.querySelector('.title').textContent;
  const photo = product.querySelector('img');
  find('.inside img').src = photo.src;
  find('.inside img').alt = photo.alt;
  find('#bag-title').textContent = name;
  find('#bag-finish').textContent = product.querySelector('.finish').textContent;
  find('#bag-description').textContent = product.querySelector('p').textContent;
  find('#ask').href = find('.email').getAttribute('href') + '?subject=' + encodeURIComponent(name+' — price and availability');
  dialog.showModal();
  dialog.scrollTop = 0;
}
products.forEach(product => product.querySelector('button').onclick = () => showBag(product));
find('#featured').onclick = () => showBag(products[current]);
find('.close').onclick = () => dialog.close();
dialog.addEventListener('click', e => { if (e.target === dialog) dialog.close() });

const menu = find('#navigation');
const toggle = find('#toggle');
function setMenu(open) {
  menu.classList.toggle('open',open);
  toggle.setAttribute('aria-expanded',open);
}
toggle.onclick = () => {
  setMenu(!menu.classList.contains('open'));
  if(menu.classList.contains('open')) menu.querySelector('a').focus({preventScroll:true});
};
document.addEventListener('click', e => {if (!toggle.contains(e.target)) setMenu(false)});
document.addEventListener('keydown', e => {
  if (e.key === 'Escape' && menu.classList.contains('open')) {setMenu(false);toggle.focus()}
});
document.addEventListener('focusin', e => {if(!e.target.closest('header')) setMenu(false)});
