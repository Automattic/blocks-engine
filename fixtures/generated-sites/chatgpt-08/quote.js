(() => {
  'use strict';
  const menu = document.querySelector('.menu');
  const nav = document.querySelector('nav');
  function setMenu(open) {
    nav.classList.toggle('open', open);
    menu.setAttribute('aria-expanded', String(open));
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

  const form = document.querySelector('#request');
  const summary = document.querySelector('#summary');
  const fields = form.elements;
  const sizes = { House: '', Office: '' };
  let current = fields.space.value;
  function switchSpace(type) {
    sizes[current] = fields.size.value;
    fields.space.value = type;
    current = type;
    fields.size.value = sizes[type];
    fields.size.placeholder = type === 'Office' ? 'e.g. 1,500 sq ft, 12 desks' : 'e.g. 3 bedrooms, 2 bathrooms';
  }
  form.addEventListener('change', event => {
    if (event.target.name === 'space') switchSpace(event.target.value);
  });
  function showForm() {
    summary.hidden = true;
    form.hidden = false;
  }
  document.querySelectorAll('a[href="#quote"]').forEach(link => {
    link.addEventListener('click', () => {
      showForm();
      if (link.dataset.choice) switchSpace(link.dataset.choice);
    });
  });
  document.querySelector('#edit').addEventListener('click', () => {
    showForm();
    form.querySelector('input:checked').focus();
    form.scrollIntoView({block:'start'});
  });

  // Offline preview. Keep personal information on this page until a form
  // handler and a verified recipient are configured for the live site.
  form.addEventListener('submit', event => {
    event.preventDefault();
    const labels = {space:'Space',customer:'Name',email:'Email',area:'Area',frequency:'Frequency',size:'Size',notes:'Notes'};
    const list = summary.querySelector('dl');
    list.replaceChildren();
    const lines = ['Sudsy cleaning quote request', ''];
    for (const [key, raw] of new FormData(form)) {
      const value = raw.trim();
      if (!value) continue;
      const label = document.createElement('dt');
      const description = document.createElement('dd');
      label.textContent = labels[key];
      description.textContent = value;
      list.append(label, description);
      lines.push(labels[key] + ': ' + value);
    }
    document.querySelector('#save').href = 'data:text/plain;charset=utf-8,' + encodeURIComponent(lines.join('\n'));
    form.hidden = true;
    summary.hidden = false;
    summary.querySelector('h3').focus({preventScroll:true});
    summary.scrollIntoView({block:'center'});
  });
  form.querySelector('button[type="submit"]').disabled = false;
})();
