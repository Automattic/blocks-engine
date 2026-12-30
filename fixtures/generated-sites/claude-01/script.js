// Highlights today's stop and shows the next open one at the top of the page.
(function () {
  var d = new Date();
  var today = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
  var stops = Array.from(document.querySelectorAll('.stops li'));
  stops.forEach(function (s) { if (s.dataset.date === today) s.classList.add('today'); });
  var next = stops.find(function (s) { return s.dataset.date >= today && !s.classList.contains('closed'); });
  if (!next) return;
  var box = document.getElementById('next');
  var day = next.dataset.date === today ? 'Today' : next.querySelector('h3').textContent;
  box.querySelector('.next-when').textContent = day + ', ' + next.querySelector('.hours').textContent;
  box.querySelector('.next-place').textContent = next.querySelector('strong').textContent;
  var link = box.querySelector('.button');
  link.href = next.querySelector('a').href;
  link.textContent = 'Get directions';
})();
