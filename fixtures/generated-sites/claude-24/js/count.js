// Counts one round of eight on load, and again when the button is pressed.
(function () {
  var ring = document.querySelector('.ring'), btn = document.querySelector('.replay');
  if (!ring || !btn) return;
  var steps = ring.querySelectorAll('.step'), num = ring.querySelector('.num'), timer;
  function count() {
    clearInterval(timer);
    var i = 0;
    steps.forEach(function (s) { s.classList.remove('on'); });
    ring.classList.add('counting');
    function next() {
      if (i === 8) { clearInterval(timer); ring.classList.remove('counting'); return; }
      steps[i].classList.add('on');
      num.textContent = ++i;
    }
    next();
    timer = setInterval(next, 480);
  }
  btn.hidden = false;
  btn.addEventListener('click', count);
  if (!matchMedia('(prefers-reduced-motion: reduce)').matches) count();
})();
