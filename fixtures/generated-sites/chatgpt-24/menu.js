const get = selector => document.querySelector(selector);
const filters = [...document.querySelectorAll('[data-cat]')];
const cards = [...document.querySelectorAll('article')];
const dialog = get('dialog');
const nav = get('#nav');
const toggle = get('#toggle');
const summary = get('.summary');
const amounts = cards.map(() => 0);
const money = value => (value / 100).toFixed(2) + ' د.أ';
const nameOf = index => cards[index].querySelector('h3').textContent;
const cost = index => amounts[index] * Number(cards[index].dataset.price);

function showNav(open) {
  nav.classList.toggle('open', open);
  toggle.setAttribute('aria-expanded', open);
}
toggle.onclick = () => showNav(!nav.classList.contains('open'));
document.addEventListener('click', e => {
  if (!toggle.contains(e.target)) showNav(false);
});
document.addEventListener('keydown', e => {
  if (e.key === 'Escape' && nav.classList.contains('open')) {
    showNav(false);
    toggle.focus();
  }
});
filters.forEach(tab => tab.onclick = () => {
  filters.forEach(other => other.setAttribute('aria-pressed', other === tab));
  const category = tab.dataset.cat;
  cards.forEach(card => card.hidden = category !== '0' && card.dataset.group !== category);
  get('#updates').textContent = tab.textContent + '، عدد الأطباق ' + cards.filter(c => !c.hidden).length;
});

function update() {
  const count = amounts.reduce((a,b) => a + b, 0);
  const total = money(amounts.reduce((sum,n,i) => sum + cost(i), 0));
  get('#count').textContent = count;
  get('.summary span').textContent = total;
  summary.hidden = count === 0;
  get('.total strong').textContent = total;
  const rows = get('#rows');
  rows.replaceChildren();
  if (!count) rows.textContent = 'ما اخترت أي طبق بعد. اضغط على علامة + بجانب السعر لإضافة طبق.';
  amounts.forEach((qty,i) => {
    if (!qty) return;
    const row = document.createElement('div');
    row.className = 'entry';
    row.innerHTML = '<div><b></b><small></small></div><div class="stepper"><button>+</button><span></span><button>−</button></div>';
    row.querySelector('b').textContent = nameOf(i);
    row.querySelector('small').textContent = money(cost(i));
    row.querySelector('span').textContent = qty;
    row.querySelectorAll('button').forEach((button, j) => {
      button.id = 'change-' + i + '-' + j;
      button.setAttribute('aria-label', (j ? 'إنقاص كمية ' : 'زيادة كمية ') + nameOf(i));
      button.onclick = () => {
        amounts[i] += j ? -1 : 1;
        update();
        (document.getElementById(button.id) || get('#rows button') || get('#back')).focus({preventScroll:true});
      };
    });
    rows.append(row);
  });
}
cards.forEach((card, i) => {
  card.querySelector('.add').onclick = () => {
    amounts[i]++;
    update();
    get('#updates').textContent = nameOf(i) + '، الكمية ' + amounts[i] + '، المجموع ' + get('.total strong').textContent;
  };
});
get('.basket').onclick = summary.onclick = () => dialog.showModal();
get('#close').onclick = () => dialog.close();
get('#back').onclick = () => {
  dialog.close();
  if (get('#menu').getBoundingClientRect().top > 0 || get('#menu').getBoundingClientRect().bottom < 100)
    get('#menu').scrollIntoView();
};
dialog.addEventListener('click', e => {
  const rect = dialog.getBoundingClientRect();
  if (e.target === dialog && (e.clientX < rect.left || e.clientX > rect.right || e.clientY < rect.top || e.clientY > rect.bottom)) dialog.close();
});
update();
