/* 花束の描画と、トップページの花選び */
(function () {
  var FLOWERS = {
    tulip:       { name: 'チューリップ',     price: 280, head: 180, back: false },
    anemone:     { name: 'アネモネ',         price: 350, head: 175, back: false },
    ranunculus:  { name: 'ラナンキュラス',   price: 380, head: 170, back: false },
    sweetpea:    { name: 'スイートピー',     price: 250, head: 210, back: false },
    gypsophila:  { name: 'かすみ草',         price: 450, head: 260, back: true },
    mimosa:      { name: 'ミモザ',           price: 600, head: 250, back: true },
    eucalyptus:  { name: 'ユーカリ',         price: 400, head: 300, back: true },
    delphinium:  { name: 'デルフィニウム',   price: 480, head: 270, back: true }
  };
  var MAX = 24;
  var NS = 'http://www.w3.org/2000/svg';

  function el(name, attrs, parent) {
    var n = document.createElementNS(NS, name);
    for (var k in attrs) n.setAttribute(k, attrs[k]);
    if (parent) parent.appendChild(n);
    return n;
  }

  /* 同じ花が固まらないよう、種類ごとに順番に並べる */
  function spread(counts, back) {
    var left = {}, out = [], more = true;
    Object.keys(FLOWERS).forEach(function (k) { if (FLOWERS[k].back === back) left[k] = counts[k] || 0; });
    while (more) {
      more = false;
      Object.keys(left).forEach(function (k) { if (left[k] > 0) { out.push(k); left[k]--; more = true; } });
    }
    return out;
  }

  function draw(svg, counts, base) {
    base = base || 'images/';
    while (svg.firstChild) svg.removeChild(svg.firstChild);
    var front = spread(counts, false), back = spread(counts, true);
    var n = front.length + back.length;
    var k = Math.min(1, 0.66 + n * 0.024);
    var BX = 400, BY = 720;
    var defs = el('defs', {}, svg);
    var id = 'c' + Math.random().toString(36).slice(2, 8);
    el('rect', { x: -100, y: -200, width: 1000, height: 1056 }, el('clipPath', { id: id }, defs));

    function paper(d, fill, parent) { el('path', { d: d, fill: fill }, parent); }
    var tf = 'translate(' + BX + ' ' + BY + ') scale(' + k + ')';

    if (n) {
      var b = el('g', { transform: tf }, svg);
      paper('M0 30L-292 -300L-226 -418L-120 -372L-22 -452L96 -388L214 -430L300 -296Z', '#ffffff', b);
      paper('M0 30L-292 -300L-226 -418L-150 -300Z', '#e6eeee', b);
      paper('M0 30L300 -296L214 -430L150 -300Z', '#eef4f3', b);
    }

    var g = el('g', { 'clip-path': 'url(#' + id + ')' }, svg);
    function place(key, x, y, s) {
      var f = FLOWERS[key];
      var a = Math.atan2(x - BX, BY - y) * 180 / Math.PI;
      var im = el('image', {
        width: 400, height: 1200,
        transform: 'translate(' + x.toFixed(1) + ' ' + y.toFixed(1) + ') rotate(' + a.toFixed(1) + ') scale(' + s.toFixed(3) + ') translate(-200 ' + (-f.head) + ')'
      }, g);
      im.setAttribute('href', base + key + '.webp');
    }

    back.forEach(function (key, i) {
      var t = back.length === 1 ? (front.length ? 0.32 : 0.5) : i / (back.length - 1);
      var a = (-33 + 66 * t) * Math.PI / 180;
      var R = (i % 2 ? 415 : 455) * k;
      place(key, BX + Math.sin(a) * R, BY - Math.cos(a) * R, 0.7);
    });

    var pts = front.map(function (key, i) {
      var r = Math.min(66, 205 / Math.sqrt(front.length)) * Math.sqrt(i + (front.length > 1 ? 0.45 : 0)), th = i * 2.39996 + 0.6;
      return { key: key, x: BX + Math.cos(th) * r * 1.12, y: BY - 318 * k + Math.sin(th) * r * 0.86 };
    });
    pts.sort(function (a, b) { return a.y - b.y; });
    pts.forEach(function (p) { place(p.key, p.x, p.y, 0.6); });

    if (n) {
      var w = el('g', { transform: tf }, svg);
      paper('M-250 -214L-60 -120L30 40L-34 34Z', '#dfe9e9', w);
      paper('M256 -220L40 -110L-36 40L36 34Z', '#ffffff', w);
      paper('M-250 -214L70 -96L36 36L-34 36Z', '#f3f7f6', w);
      paper('M-34 30L36 30L96 150L40 132L4 156L-40 130L-92 148Z', '#e6eeee', w);
      paper('M-40 16L42 16L42 44L-40 44Z', '#e8506c', w);
      paper('M0 30C-60 -24 -112 -8 -104 24C-98 54 -44 50 0 30Z', '#f2708a', w);
      paper('M0 30C60 -24 112 -8 104 24C98 54 44 50 0 30Z', '#e8506c', w);
      paper('M-6 34L-52 124L-34 120L-22 134L8 38Z', '#e8506c', w);
      paper('M6 34L50 118L34 118L24 134L-6 38Z', '#f2708a', w);
      el('circle', { cx: 0, cy: 30, r: 15, fill: '#d23f5b' }, w);
    }
  }

  window.Bouquet = { FLOWERS: FLOWERS, draw: draw };

  /* ---- トップページ ---- */
  var builder = document.getElementById('kumu');
  if (!builder) return;

  var START = { ranunculus: 3, anemone: 2, sweetpea: 2, mimosa: 1, eucalyptus: 2 };
  var counts = {};
  Object.keys(FLOWERS).forEach(function (k) { counts[k] = START[k] || 0; });

  var svg = document.getElementById('bouquet');
  var say = document.getElementById('say');
  var yen = function (v) { return v.toLocaleString('ja-JP') + '円'; };

  function total() {
    var n = 0, p = 0;
    for (var k in counts) { n += counts[k]; p += counts[k] * FLOWERS[k].price; }
    return { n: n, p: p };
  }

  function render() {
    var t = total();
    draw(svg, counts);
    svg.setAttribute('aria-label', t.n ? '選んだ花 ' + t.n + '本の花束' : '花はまだ選ばれていません');
    document.querySelectorAll('[data-count]').forEach(function (n) {
      var c = counts[n.dataset.count];
      n.textContent = c;
      if (n.classList.contains('tag-count')) { n.textContent = c + '本'; n.hidden = !c; }
    });
    document.querySelectorAll('[data-minus]').forEach(function (b) { b.disabled = !counts[b.dataset.minus]; });
    document.querySelectorAll('[data-plus],[data-pick]').forEach(function (b) { b.disabled = t.n >= MAX; });
    document.querySelectorAll('.row').forEach(function (r) { r.classList.toggle('is-in', counts[r.dataset.row] > 0); });
    document.querySelectorAll('[data-total-n]').forEach(function (n) { n.textContent = t.n + '本'; });
    document.querySelectorAll('[data-total-p]').forEach(function (n) { n.textContent = yen(t.p); });
    document.getElementById('empty').hidden = t.n > 0;
    document.getElementById('copy').disabled = !t.n;
    document.getElementById('clear').disabled = !t.n;
    document.getElementById('full').hidden = t.n < MAX;
  }

  function change(key, d) {
    var next = counts[key] + d;
    if (next < 0 || (d > 0 && total().n >= MAX)) return;
    counts[key] = next;
    render();
    say.textContent = FLOWERS[key].name + ' ' + next + '本。合計 ' + total().n + '本、' + yen(total().p);
  }

  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-pick],[data-plus],[data-minus]');
    if (!b) return;
    if (b.dataset.pick) {
      change(b.dataset.pick, 1);
      b.classList.remove('is-picked'); void b.offsetWidth; b.classList.add('is-picked');
    }
    if (b.dataset.plus) change(b.dataset.plus, 1);
    if (b.dataset.minus) change(b.dataset.minus, -1);
  });

  document.getElementById('clear').addEventListener('click', function () {
    for (var k in counts) counts[k] = 0;
    render();
    say.textContent = '花をすべて外しました';
  });

  document.getElementById('copy').addEventListener('click', function () {
    var lines = ['花束の注文メモ'];
    for (var k in counts) if (counts[k]) lines.push(FLOWERS[k].name + ' ' + counts[k] + '本');
    lines.push('合計 ' + total().n + '本 ' + yen(total().p) + '(税込)');
    var text = lines.join('\n'), btn = this;
    function done() {
      btn.textContent = 'コピーしました';
      say.textContent = '注文メモをコピーしました';
      setTimeout(function () { btn.textContent = '注文メモをコピー'; }, 2200);
    }
    function fallback() {
      var a = document.createElement('textarea');
      a.value = text; a.style.position = 'fixed'; a.style.opacity = '0';
      document.body.appendChild(a); a.select();
      var ok = false; try { ok = document.execCommand('copy'); } catch (err) {}
      a.remove();
      if (ok) done(); else window.prompt('このメモをコピーしてください', text);
    }
    if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(text).then(done, fallback);
    else fallback();
  });

  render();
})();
