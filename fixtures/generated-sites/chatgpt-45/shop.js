'use strict';
const $ = s => document.querySelector(s);
const $$ = s => Array.from(document.querySelectorAll(s));
const panel = $('dialog'), content = $('.contents');
const teas = $$('.tea').map((card,id)=>({
  ...card.dataset, id, card, name:card.querySelector('.title').textContent,
  notes:card.querySelector('p').textContent, type:card.querySelector('.meta').textContent,
  img:card.querySelector('img').src
}));
const cost = (id,size) => Number(size===50 ? teas[id].price : teas[id].large);
const money = value => '$'+value.toFixed(2);
const shopLink = '<a class="pill" href="#collection" data-type="all">Shop all teas</a>';
let current=0, cart=[];
try {
  const prev=JSON.parse(localStorage.getItem('kiri-bag-v1'));
  if(Array.isArray(prev)) cart=prev.filter(item=>item && Number.isInteger(item.id) && teas[item.id] && [50,100].includes(item.size) && Number.isSafeInteger(item.qty) && item.qty>0);
} catch {}
function save(){
  const count=cart.reduce((n,item)=>n+item.qty,0);
  $('#count').textContent=count;
  $('.tools [data-action=bag]').setAttribute('aria-label','Shopping bag, '+count+' items');
  try{ localStorage.setItem('kiri-bag-v1',JSON.stringify(cart)); }catch{}
}
save();
function showSlide(index){
  const slides=$$('.slide');
  current=(index+slides.length)%slides.length;
  slides.forEach((slide,i)=>slide.hidden=i!==current);
  $$('[data-slide]').forEach((b,i)=>b.setAttribute('aria-pressed',i===current));
}
function filter(value){
  $('#type').value=value;
  $('#heading').textContent=value==='all'?'All teas':$('.types [data-type="'+value+'"]').textContent;
  teas.forEach(t=>t.card.hidden=value!=='all' && t.id!==Number(value));
  $('.reset').hidden=value==='all';
}
$('#type').onchange=e=>filter(e.target.value);
function dropdown(open){
  $('#options').hidden=!open;
  $('#shop').setAttribute('aria-expanded',open);
}
document.addEventListener('keydown',e=>{
  if(e.key==='Escape' && !$('#options').hidden){dropdown(false);$('#shop').focus()}
});
document.addEventListener('focusin',e=>{if(!e.target.closest('.dropdown')) dropdown(false)});
function show(title,html){
  $('#panelTitle').textContent=title;
  content.innerHTML=html;
  if(!panel.open)panel.showModal();
  panel.scrollTop=0;
  $('.panel-top button').focus({preventScroll:true});
}
panel.addEventListener('click',e=>{
  if(e.target===panel && e.clientX<panel.getBoundingClientRect().left) panel.close();
});
function menu(){
  show('Kiri Tea',$('footer .wrap>div').innerHTML+$('#options').innerHTML.split('</a>').slice(1).join('</a>'));
  Array.from(content.children).forEach(b=>b.classList.add('menu-item'));
}
function product(id,matched=false){
  const t=teas[id];
  show(t.name,`
    ${matched?'<div class="notice">Your tea match</div>':''}
    <img src="${t.img}" alt="${t.name} tea tin">
    <span class="meta">${t.type}</span><h3>${t.notes}</h3>
    <p>${t.desc}</p>
    <div class="choices">${[50,100].map(size=>`<button class="choice" data-size="${size}" aria-pressed="${size===50}">${size} g · $${cost(id,size)}</button>`).join('')}</div>
    <button class="pill" data-add="${id}" id="toBag">Add to bag · ${money(cost(id,50))}</button>
    <p>Ingredients — ${t.ingredients}.</p>
    <div class="line">Caffeine <span>${t.caf}</span></div>
    <div class="line">Per 250 ml <span>3 g · ${t.temp} · ${t.time}</span></div>
    ${matched?'<button class="link" data-action="finder">Retake tea finder</button>':''}
  `);
}
function result(t){
  return `<button class="result" data-id="${t.id}"><img src="${t.img}" alt=""><span>${t.name} · $${t.price}<small>${t.notes}</small></span></button>`;
}
function search(){
  show('Search teas','<input type="search" placeholder="Try rose, green or Assam" aria-label="Search by name, ingredient or flavour"><div id="results" aria-live="polite"></div>');
  const input=$('.contents input');
  input.oninput=()=>{
    const q=input.value.trim().toLowerCase();
    $('#results').innerHTML=teas.filter(t=>[t.name,t.type,t.notes,t.ingredients,t.caf==='None'?'caffeine-free herbal':''].join(' ').toLowerCase().includes(q)).map(result).join('')||'<p>No teas found. Try a different flavour or tea type.</p>'+shopLink;
  };
  input.focus();input.oninput();
}
function finder(){
  show('Tea finder',`<p>How much caffeine would you like?</p>
  <button class="choice" data-finder="light">Low or caffeine-free</button>
  <button class="choice" data-finder="middle">A little lift</button>
  <button class="choice" data-finder="bold">A strong cup</button>
  <button class="choice" data-finder="any">Choose by flavour instead</button>`);
}
function flavours(group){
  const ids={light:[4,3],middle:[0,2],bold:[1,5],any:[0,1,2,3,4,5]}[group];
  show('Tea finder','<p>Which flavours sound best?</p>'+ids.map(i=>`<button class="choice" data-match="${i}">${teas[i].notes} ${group==='any'?'':'· '+(i===4?'Caffeine-free':teas[i].caf+' caffeine')}</button>`).join('')+'<button class="link" data-action="finder">Back</button>');
}
function add(id,size){
  const line=cart.find(item=>item.id===id && item.size===size);
  if(line) line.qty++; else cart.push({id,size,qty:1});
  save();bag();
}
function bag(review=false){
  if(!cart.length) return show('Your bag','<p>Your bag is empty.</p>'+shopLink);
  const subtotal=cart.reduce((sum,item)=>sum+cost(item.id,item.size)*item.qty,0);
  const shipping=subtotal>=65?0:8;
  const items=cart.map(({id,qty,size},i)=>`
    <div class="row"><img src="${teas[id].img}" alt="">
    <div>${teas[id].name}<small>${size} g ${review?'× '+qty:''}</small>
    ${review?'':`<div class="stepper">
      <button data-delta="-1" data-i="${i}" aria-label="Decrease ${teas[id].name}">−</button>
      ${qty}
      <button data-delta="1" data-i="${i}" aria-label="Increase ${teas[id].name}">+</button>
      <button class="remove" data-delta="0" data-i="${i}">Remove</button>
    </div>`}</div><span>${money(qty*cost(id,size))}</span></div>`).join('');
  show(review?'Checkout preview':'Your bag',`
    <div class="notice">${review?'Demo checkout only. No order will be placed and no payment will be taken.':shipping?'Add '+money(65-subtotal)+' more for free shipping in Canada.':'Your order qualifies for free shipping in Canada.'}</div>
    ${items}
    <div class="line">Subtotal <span>${money(subtotal)}</span></div>
    <div class="line">Canada shipping <span>${shipping?money(shipping):'Free'}</span></div>
    <div class="line">Total before tax (CAD) <span>${money(subtotal+shipping)}</span></div>
    ${review?'<button class="pill" data-action="bag">Edit bag</button>':'<button class="pill" data-action="checkout">Preview checkout</button>'}
    <a href="#collection" class="link" data-type="all">Continue shopping</a>`);
}
const actions={finder,menu,search,bag:()=>bag(),checkout:()=>bag(true),close:()=>panel.close()};
document.addEventListener('click',e=>{
  const el=e.target.closest('a,button');
  if(el && el.id==='shop')return dropdown($('#options').hidden);
  dropdown(false);
  if(!el)return;
  const d=el.dataset;
  if(el.tagName==='A' && panel.open)panel.close();
  if(d.type!==undefined)filter(d.type);
  if(d.slide!==undefined)showSlide(+d.slide);
  if(d.dir)showSlide(current+Number(d.dir));
  if(d.action)actions[d.action]();
  if(d.id!==undefined)product(+d.id);
  if(d.match!==undefined)product(+d.match,true);
  if(d.finder)flavours(d.finder);
  if(d.size){
    $$('[data-size]').forEach(button=>button.setAttribute('aria-pressed',button===el));
    $('#toBag').textContent='Add to bag · '+money(cost(+$('#toBag').dataset.add,+d.size));
  }
  if(d.add!==undefined)add(+d.add,el.id==='toBag'?Number($('[data-size][aria-pressed=true]').dataset.size):50);
  if(d.delta!==undefined){
    const top=panel.scrollTop;
    const row=cart[+d.i];
    row.qty+=+d.delta;
    if(row.qty<1||d.delta==='0')cart.splice(+d.i,1);
    save();bag();
    panel.scrollTop=top;
    $('.stepper [data-i="'+d.i+'"][data-delta="'+d.delta+'"]')?.focus({preventScroll:true});
  }
});
