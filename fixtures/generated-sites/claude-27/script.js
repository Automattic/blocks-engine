// Opens today's drawer and writes today's hours under the store name.
(function () {
  var drawer = document.querySelector('[data-day="' + new Date().getDay() + '"]');
  if (!drawer) return;
  var time = drawer.querySelector('.time').textContent.trim();
  var day = drawer.querySelector('b').textContent.trim();
  drawer.classList.add('is-today');
  drawer.setAttribute('aria-current', 'date');
  document.getElementById('today').textContent =
    /closed/i.test(time) ? "We're closed today, " + day + '.' : 'Open today, ' + day + ', ' + time + '.';
})();
