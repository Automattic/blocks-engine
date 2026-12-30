// Stagioni: all'apertura il sito mostra quella in corso; i pulsanti la cambiano.
(function () {
  var radice = document.documentElement, corpo = document.body;
  radice.classList.add('js');
  var pulsanti = document.querySelectorAll('[data-scegli]');
  function mostra(s) {
    corpo.dataset.stagione = s;
    pulsanti.forEach(function (b) { b.setAttribute('aria-pressed', b.dataset.scegli === s); });
  }
  var m = new Date().getMonth();
  mostra(m < 2 || m === 11 ? 'inverno' : m < 5 ? 'primavera' : m < 8 ? 'estate' : 'autunno');
  pulsanti.forEach(function (b) { b.addEventListener('click', function () { mostra(b.dataset.scegli); }); });

  // Modulo: prepara un'email già scritta nel programma di posta di chi scrive.
  var modulo = document.getElementById('richiesta');
  if (!modulo) return;
  function aggiorna() {
    var tipo = modulo.elements.tipo.value;
    modulo.querySelectorAll('[data-per]').forEach(function (c) {
      var attivo = c.dataset.per === tipo;
      c.hidden = !attivo;
      c.querySelectorAll('input,select').forEach(function (i) { i.disabled = !attivo; });
    });
  }
  var p = new URLSearchParams(location.search);
  if (p.get('per') === 'tavolo') modulo.elements.tipo.value = 'tavolo';
  if (p.get('camera')) modulo.elements.camera.value = p.get('camera');
  modulo.addEventListener('change', function (e) {
    if (e.target.name === 'tipo') aggiorna();
    if (e.target.name === 'arrivo') modulo.elements.partenza.min = e.target.value;
  });
  aggiorna();
  modulo.addEventListener('submit', function (e) {
    e.preventDefault();
    var righe = [];
    new FormData(modulo).forEach(function (v, k) {
      if (k === 'tipo' || !v) return;
      if (/^\d{4}-\d\d-\d\d$/.test(v)) v = v.split('-').reverse().join('/');
      righe.push(k.charAt(0).toUpperCase() + k.slice(1) + ': ' + v);
    });
    var oggetto = modulo.elements.tipo.value === 'tavolo' ? 'Richiesta tavolo' : 'Richiesta camera';
    location.href = modulo.getAttribute('action') + '?subject=' + encodeURIComponent(oggetto) + '&body=' + encodeURIComponent(righe.join('\n'));
    document.getElementById('esito').hidden = false;
  });
})();
