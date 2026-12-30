(() => {
  'use strict';
  const $ = selector => document.querySelector(selector);
  const $$ = selector => Array.from(document.querySelectorAll(selector));
  const panel = $('#panel'), content = $('#content');
  const products = $$('article').map(card => ({
    id: card.dataset.id, kind: card.dataset.kind, price: Number(card.dataset.cents),
    name: card.querySelector('.product span').textContent,
    description: card.querySelector('p').textContent,
    src: card.querySelector('img').getAttribute('src'), card
  }));
  const money = cents => '$' + (cents/100).toFixed(2);
  const cart = new Map();
  const key = 'bramble-spoon-basket-v1';
  const get = id => products.find(item => item.id === id);
  const mobile = matchMedia('(max-width:760px)');
  function count() {
    const n = Array.from(cart.values()).reduce((a,b) => a+b,0);
    $('#count').textContent = mobile.matches ? n : '(' + n + ')';
    $('#basket').setAttribute('aria-label', 'Basket, ' + n + (n===1 ? ' jar' : ' jars'));
  }
  try {
    const saved = JSON.parse(localStorage.getItem(key));
    for (const {id} of products) {
      if (Number.isInteger(saved?.[id]) && saved[id] > 0) cart.set(id,saved[id]);
    }
  } catch { /* The basket also works without browser storage. */ }
  count();
  mobile.addEventListener('change',count);
  function save() {
    count();
    try { localStorage.setItem(key,JSON.stringify(Object.fromEntries(cart))); } catch {}
  }

  function menus(mobileOpen=false, desktopOpen=false) {
    $('#hamburger').setAttribute('aria-expanded',mobileOpen);
    $('#toggle').setAttribute('aria-expanded',desktopOpen);
    $('#categories').hidden = !desktopOpen;
  }
  document.addEventListener('click', e => {
    if (e.target.closest('#hamburger')) return menus($('#hamburger').getAttribute('aria-expanded') !== 'true');
    if (e.target.closest('#toggle')) return menus(false,$('#categories').hidden);
    menus();
    const filter = e.target.closest('[data-group]');
    if (filter) {
      const group = filter.dataset.group;
      $$('.filters button').forEach(b => b.setAttribute('aria-pressed',b.dataset.group===group));
      products.forEach(item => item.card.hidden = group !== 'all' && group !== item.kind);
      $('#status').textContent = $$('article:not([hidden])').length + ' products shown';
    }
  });
  document.addEventListener('keydown',e => { if (e.key==='Escape') menus(); });
  document.addEventListener('focusin',e => { if(!e.target.closest('header')) menus(); });
  function show(title,body,drawer=true) {
    panel.classList.toggle('drawer',drawer);
    content.innerHTML = '<h2 id="panelTitle" tabindex="-1">'+title+'</h2>'+body;
    if (!panel.open) panel.showModal();
    panel.scrollTop=0;
    $('#panelTitle').focus({preventScroll:true});
  }
  $('.close').onclick = () => panel.close();
  panel.addEventListener('click',e => {
    if(e.target !== panel) return;
    const r=panel.getBoundingClientRect();
    if (e.clientX<r.left || e.clientX>r.right || e.clientY<r.top || e.clientY>r.bottom) panel.close();
  });
  const photo = p => '<img src="'+p.src+'" alt="">';
  const step = (p,n,minimum=0) => `<div class="step" data-id="${p.id}">
    <button data-change="-1" aria-label="Decrease ${p.name} quantity" ${n<=minimum?'disabled':''}>−</button>
    <output aria-label="${p.name} quantity">${n}</output>
    <button data-change="1" aria-label="Increase ${p.name} quantity">+</button></div>`;
  function detail(p) {
    show(p.name,`<div class="detail">${photo(p)}
      <div class="meta">250 g <span>${money(p.price)} CAD</span></div>
      <p>${p.description}</p>
      <div class="buy">${step(p,1,1)}<button class="primary" id="add">Add to basket</button></div></div>`,false);
    $('#add').onclick=()=>add(p,Number($('.step output').value));
  }
  function add(p,n=1) {
    cart.set(p.id,(cart.get(p.id)||0)+n);
    save();
    basket();
  }
  for(const p of products) {
    p.card.querySelector('.product').onclick=()=>detail(p);
    const btn=p.card.querySelector('.add');
    btn.setAttribute('aria-label','Add '+p.name+' to basket');
    btn.onclick=()=>add(p);
  }
  function basket(review=false) {
    const rows = Array.from(cart,([id,n])=>({p:get(id),n}));
    const subtotal=rows.reduce((a,{p,n})=>a+n*p.price,0);
    const delivery=subtotal>=4500?0:800;
    const lines=rows.map(({p,n})=>`<div class="row">${photo(p)}
      <div><strong>${p.name}</strong>${review?n+' × '+money(p.price):step(p,n)}</div>
      <b>${money(p.price*n)}</b></div>`).join('');
    if(!rows.length) {
      show('Your basket','<p>Your basket is empty.</p><button class="primary" id="continue">Browse the jars</button>');
    } else if(review) {
      show('Checkout preview',`<p>This is a sample order. No payment will be taken and nothing will be shipped.</p>${lines}
        <div class="summary"><span>Subtotal</span>${money(subtotal)}</div>
        <div class="summary"><span>Delivery in Canada</span>${delivery?money(delivery):'Free'}</div>
        <div class="summary total"><span>Estimated total</span>${money(subtotal+delivery)} CAD</div>
        <button class="primary" id="finish">Complete demo order</button>
        <button class="under" id="back">Edit basket</button>`);
      $('#back').onclick=()=>basket();
      $('#finish').onclick=()=>{
        cart.clear(); save();
        show('Demo complete','<p>Your sample basket has been cleared. No order was sent or payment collected.</p><button class="primary" id="continue">Back to the shop</button>');
        continueButton();
      };
    } else {
      show('Your basket',`${lines}<div class="summary total"><span>Subtotal</span>${money(subtotal)} CAD</div>
        <p class="note">${delivery?'Add '+money(4500-subtotal)+' more for free delivery in Canada.':'Delivery in Canada is free on this basket.'}</p>
        <button id="checkout" class="primary">Preview checkout <svg><use href="#arrow"/></svg></button>
        <button class="under" id="continue">Continue shopping</button>`);
      $('#checkout').onclick=()=>basket(true);
    }
    continueButton();
  }
  function continueButton() {
    const btn=$('#continue');
    if(btn) btn.onclick=()=>{panel.close();$('#shop').scrollIntoView();};
  }
  $('#basket').onclick=()=>basket();
  content.addEventListener('click',e=>{
    const b=e.target.closest('[data-change]');
    if(!b) return;
    const control=b.closest('.step'), id=control.dataset.id;
    const n=Number(control.querySelector('output').value)+Number(b.dataset.change);
    if(b.closest('.buy')) {
      control.querySelector('output').value=n;
      control.querySelector('button').disabled=n<=1;
      $('#add').textContent=n>1?'Add '+n+' to basket':'Add to basket';
    } else {
      const y=panel.scrollTop;
      if(n>0) cart.set(id,n); else cart.delete(id);
      save(); basket();
      panel.scrollTop=y;
      content.querySelector('[data-id="'+id+'"] [data-change="'+b.dataset.change+'"]')?.focus({preventScroll:true});
    }
  });
  $('#search').onclick=()=>{
    show('Find a jar','<input type="search" id="query" aria-label="Search jars" placeholder="Search by fruit or flavour"><div id="results" aria-live="polite"></div>');
    const input=$('#query');
    function results(){
      const q=input.value.trim().toLowerCase().replace(/\b(jam|chutney)s\b/g,'$1');
      const matches=products.filter(p=>(p.name+' '+p.description).toLowerCase().includes(q));
      $('#results').innerHTML=matches.map(p=>`<button class="row" data-open="${p.id}">${photo(p)}<strong>${p.name}</strong><span>${money(p.price)}</span></button>`).join('')||'<p>No jars found. Try “jam” or “chutney”.</p>';
      $$('#results button').forEach(b=>b.onclick=()=>detail(get(b.dataset.open)));
    }
    input.oninput=results;results();input.focus();
  };
})();
