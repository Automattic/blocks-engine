// Tombola card on the home page: pressing a number shows its picture and meaning.
(function () {
  var box = document.getElementById('reading');
  if (!box) return;
  var cells = document.querySelectorAll('.cell.live');
  cells.forEach(function (cell) {
    cell.addEventListener('click', function () {
      cells.forEach(function (c) { c.setAttribute('aria-pressed', c === cell); });
      var d = cell.dataset, img = box.querySelector('img'), name = box.querySelectorAll('.reading-name span'), link = box.querySelector('a');
      img.src = d.img; img.alt = d.alt;
      box.querySelector('.reading-n').textContent = d.n;
      name[0].textContent = d.nap; name[1].textContent = d.en;
      box.querySelector('.reading-txt').textContent = d.txt;
      link.href = d.href; link.textContent = d.cta;
    });
  });
})();

// Contact form: switches between room and table, then opens the visitor's email app.
(function () {
  var form = document.getElementById('ask');
  if (!form) return;
  var to = 'ciao@example.com'; // the hotel's address
  var status = document.getElementById('status');
  function show(kind) {
    ['room', 'table'].forEach(function (k) {
      form.querySelectorAll('.for-' + k).forEach(function (el) {
        el.hidden = k !== kind;
        el.querySelectorAll('input,select').forEach(function (i) { i.disabled = k !== kind; });
      });
    });
  }
  var q = new URLSearchParams(location.search);
  if (q.get('about') === 'table') form.elements.About.value = 'table';
  if (q.get('room') && form.querySelector('#room option[value="' + CSS.escape(q.get('room')) + '"]')) form.elements.Room.value = q.get('room');
  form.querySelectorAll('[name=About]').forEach(function (r) { r.addEventListener('change', function () { show(r.value); }); });
  show(form.elements.About.value);
  var arrive = document.getElementById('in'), leave = document.getElementById('out');
  function dates() {
    leave.setCustomValidity(arrive.value && leave.value && leave.value <= arrive.value ? 'Choose a leaving date after your arrival.' : '');
  }
  arrive.addEventListener('input', dates); leave.addEventListener('input', dates);
  form.addEventListener('submit', function (e) {
    e.preventDefault();
    var lines = [];
    new FormData(form).forEach(function (v, k) { if (v && k !== 'About') lines.push(k + ': ' + v); });
    var subject = form.elements.About.value === 'table' ? 'A table at Ottantadue' : 'A room at Hotel Settantadue';
    location.href = 'mailto:' + to + '?subject=' + encodeURIComponent(subject) + '&body=' + encodeURIComponent(lines.join('\n'));
    status.textContent = 'Your email app should be open with the details filled in. If it is not, write to ' + to + '.';
  });
})();
