const $ = (s,root=document)=>root.querySelector(s);
const $$ = (s,root=document)=>Array.from(root.querySelectorAll(s));
function setMenu(open){
  $('#menu').setAttribute('aria-expanded',String(open));
  $('header').classList.toggle('expanded',open);
}
$('#menu').onclick=()=>setMenu(!$('.expanded'));
$('nav').addEventListener('click',()=>setMenu(false));
document.addEventListener('keydown',e=>{if(e.key==='Escape' && $('.expanded')){setMenu(false);$('#menu').focus()}});
let dialog=$('dialog'), input=$('#query');
$('#search').onclick=()=>{
  setMenu(false);
  dialog.showModal();
  input.focus();
};
$('#close').onclick=()=>dialog.close();
dialog.addEventListener('click',e=>{if(e.target===dialog)dialog.close()});
const entries=$$('.result');
input.oninput=()=>{
  const clean=s=>s.normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLowerCase();
  let terms=clean(input.value.trim()).split(/\s+/);
  const score=a=>terms.filter(term=>clean(a.textContent).includes(term)).length;
  [...entries].sort((a,b)=>score(b)-score(a)).forEach(a=>{
    a.hidden=!terms.every(term=>clean(a.textContent+' '+a.dataset.keywords).includes(term));
    $('.results').append(a);
  });
  $('#empty').hidden=!!$('.result:not([hidden])');
};
const slides=$$('.slide');
let active=0;
function show(n){
  active=(n+slides.length)%slides.length;
  slides.forEach((s,i)=>{s.classList.toggle('active',i===active); s.setAttribute('aria-hidden',String(i!==active))});
  $$('.dot').forEach((d,i)=>d.setAttribute('aria-pressed',String(i===active)));
  $('#caption').textContent=slides[active].dataset.place;
}
if (slides.length) {
  $('#left').onclick=()=>show(active-1);
  $('#right').onclick=()=>show(active+1);
  $$('.dot').forEach((el,i)=>el.onclick=()=>show(i));
  $$('.filter').forEach(b=>b.onclick=()=>{
    $$('.filter').forEach(option=>option.setAttribute('aria-pressed',String(option===b)));
    $$('.card').forEach(c=>c.hidden=!!b.value && b.value!==c.dataset.region);
    $('#count').textContent=$$('.card:not([hidden])').length+' entries shown';
  });
  const update=()=>$$('nav a').forEach((a,i)=>{if(i<2)a.classList.toggle('here',i===Number(location.hash==='#journal'))});
  addEventListener('hashchange',update);update();
}
$('.results').addEventListener('click',e=>{if(e.target.closest('a'))dialog.close()});
