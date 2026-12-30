// Turns the ticked tape on the house into a ready-written text or email.
(function () {
  var list = document.querySelector('.list');
  if (!list) return;
  var boxes = document.querySelectorAll('.spots input');
  var items = list.querySelector('ul');
  var empty = list.querySelector('.empty');
  var sms = list.querySelector('[data-sms]');
  var mail = list.querySelector('[data-mail]');
  var smsBase = sms.getAttribute('href');
  var mailBase = mail.getAttribute('href');

  function update() {
    var jobs = Array.prototype.filter.call(boxes, function (b) { return b.checked; })
      .map(function (b) { return b.value; });
    items.textContent = '';
    jobs.forEach(function (job) {
      var li = document.createElement('li');
      li.textContent = job;
      items.appendChild(li);
    });
    empty.hidden = jobs.length > 0;
    var text = encodeURIComponent('Hi Evan, I have some jobs for you:\n' +
      jobs.map(function (j) { return '- ' + j; }).join('\n') + '\n\nMy address is: ');
    sms.href = jobs.length ? smsBase + '?&body=' + text : smsBase;
    mail.href = jobs.length ? mailBase + '?subject=' + encodeURIComponent('Jobs at my place') + '&body=' + text : mailBase;
  }
  boxes.forEach(function (b) { b.addEventListener('change', update); });
  update();
})();
