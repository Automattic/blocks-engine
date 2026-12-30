// Carries the chosen home size from the home page to the quote form.
const cta = document.querySelector('[data-size-link]');
if (cta) {
  const sync = () => {
    const size = document.querySelector('input[name="size"]:checked');
    if (size) cta.href = 'quote.html?size=' + encodeURIComponent(size.value);
  };
  document.querySelectorAll('input[name="size"]').forEach(r => r.addEventListener('change', sync));
  sync();
}

const form = document.querySelector('#quote-form');
if (form) {
  const wanted = new URLSearchParams(location.search).get('size');
  form.querySelectorAll('input[name="size"]').forEach(r => { if (r.value === wanted) r.checked = true; });

  const messages = {
    name: 'Enter your name.',
    email: 'Enter an email address, like sam@example.com.',
    from: 'Enter the city or address you are leaving.',
    to: 'Enter the city or address you are going to.'
  };
  const check = input => {
    const ok = input.checkValidity() && input.value.trim() !== '';
    input.setAttribute('aria-invalid', String(!ok));
    document.getElementById(input.id + '-error').textContent = ok ? '' : messages[input.name];
    return ok;
  };
  const required = [...form.querySelectorAll('input[required]')];
  form.noValidate = true;
  required.forEach(i => i.addEventListener('input', () => { if (i.getAttribute('aria-invalid') === 'true') check(i); }));

  // Design preview only: nothing is sent. Connect a real form handler before launch.
  form.addEventListener('submit', e => {
    e.preventDefault();
    const bad = required.filter(i => !check(i));
    if (bad.length) { bad[0].focus(); return; }
    const note = document.querySelector('#sent');
    note.hidden = false;
    note.focus();
  });
}
