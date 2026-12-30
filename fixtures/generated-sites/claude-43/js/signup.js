// Picks the date the visitor clicked on the home page (sign-up.html#feb-6).
const wanted = document.getElementById(location.hash.slice(1));
if (wanted && wanted.type === 'radio') wanted.checked = true;

// Design preview: nothing is sent. Connect a real form when this goes on WordPress.
const form = document.getElementById('signup-form');
const done = document.getElementById('done');
form.addEventListener('submit', (event) => {
  event.preventDefault();
  const picked = form.querySelector('input[name="date"]:checked');
  document.getElementById('done-date').textContent = picked.value;
  form.hidden = true;
  done.hidden = false;
  done.focus();
});
