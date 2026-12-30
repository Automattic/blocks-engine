// Filters for the timetable. Without JavaScript the full week is shown.
(function () {
  var box = document.querySelector('.filters');
  if (!box) return;
  var state = { fstyle: 'all', flevel: 'all', fday: 'all' };
  var days = document.querySelectorAll('.day'), status = box.querySelector('.status');
  var narrow = matchMedia('(max-width: 900px)');
  function apply() {
    var total = 0;
    days.forEach(function (day) {
      var shown = 0, dayOk = !narrow.matches || state.fday === 'all' || state.fday === day.dataset.day;
      day.querySelectorAll('.cls').forEach(function (c) {
        var ok = dayOk && (state.fstyle === 'all' || c.dataset.style === state.fstyle) &&
          (state.flevel === 'all' || c.dataset.level === state.flevel);
        c.classList.toggle('off', !ok);
        if (ok) shown++;
      });
      day.classList.toggle('off', !shown);
      total += shown;
    });
    box.querySelectorAll('button').forEach(function (b) {
      var k = Object.keys(b.dataset)[0];
      b.setAttribute('aria-pressed', String(state[k] === b.dataset[k]));
    });
    var span = narrow.matches && state.fday !== 'all' ? 'ביום הזה' : 'בשבוע';
    status.textContent = total === 0 ? 'אין שיעור כזה ' + span + '. נסו רמה או סגנון אחרים.' :
      total === 1 ? 'שיעור אחד ' + span : total + ' שיעורים ' + span;
  }
  box.addEventListener('click', function (e) {
    var b = e.target.closest('button');
    if (!b) return;
    var k = Object.keys(b.dataset)[0];
    state[k] = b.dataset[k];
    if (k !== 'fday') state.fday = 'all'; // a new filter searches the whole week
    apply();
  });
  narrow.addEventListener('change', apply);
  var today = new Date().getDay();
  if (days[today]) { days[today].classList.add('today'); if (narrow.matches) state.fday = String(today); }
  box.hidden = false;
  apply();
})();
