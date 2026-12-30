'use strict';
const preview=document.querySelector('#preview');
const one=selector=>document.querySelector(selector);
let closeMenu=()=>{};
function init(search){
  const toggle=one('.mobile-toggle');
  const menu=one('#menu');
  function setMenu(open){
    toggle.setAttribute('aria-expanded',String(open));
    menu.classList.toggle('open',open);
  }
  toggle.onclick=()=>setMenu(!menu.classList.contains('open'));
  closeMenu=()=>{if(menu.classList.contains('open')){setMenu(false);toggle.focus()}};
  const gallery=one('.gallery');
  if(gallery){
    let current=0;
    const photos=gallery.querySelectorAll('img');
    function show(offset){
      current=(current+offset+photos.length)%photos.length;
      photos.forEach((p,i)=>p.hidden=i!==current);
      gallery.querySelector('b').textContent=String(current+1).padStart(2,'0');
    }
    gallery.querySelectorAll('button').forEach((button,i)=>button.onclick=()=>show(i?1:-1));
  }
  const form=one('#booking-form');
  if(!form)return;
  form.querySelector("button[type=submit]").disabled=false;
  const params=new URLSearchParams(search);
  for(const key of ['lesson','instructor','package']){
    const field=form.elements[key];
    if([...field.options].some(o=>o.value===params.get(key)))field.value=params.get(key);
  }
  const tomorrow=new Date();
  tomorrow.setDate(tomorrow.getDate()+1);
  form.elements.date.min=[tomorrow.getFullYear(),String(tomorrow.getMonth()+1).padStart(2,'0'),String(tomorrow.getDate()).padStart(2,'0')].join('-');
  const review=one('.review');
  form.onsubmit=e=>{
    e.preventDefault();
    const summary=review.querySelector('dl');
    summary.replaceChildren();
    for(const field of form.querySelectorAll('input,select')){
      const term=document.createElement('dt'),value=document.createElement('dd');
      term.textContent=field.labels[0].firstChild.textContent;
      value.textContent=field.options?field.selectedOptions[0].textContent:field.value.trim();
      if(field.type==='date')value.textContent=new Date(field.value+'T12:00:00').toLocaleDateString('en-CA',{dateStyle:'long'});
      summary.append(term,value);
    }
    form.hidden=true; review.hidden=false;
    review.querySelector('h2').focus({preventScroll:true});
    review.scrollIntoView({block:'start'});
  };
  function back(reset){
    if(reset)form.reset();
    review.hidden=true; form.hidden=false;
    review.querySelector('dl').replaceChildren();
    form.elements.lesson.focus({preventScroll:true});
    form.scrollIntoView({block:'start'});
  }
  one('#edit').onclick=()=>back(false);
  one('#reset').onclick=()=>back(true);
}
document.addEventListener('keydown',e=>{if(e.key==='Escape')closeMenu()});
if(preview){
  function route(){
    const [url,id]=location.hash.slice(1).split('#');
    const [key,search]=url.split('?');
    const template=document.getElementById('page-'+(key||'index'))||one('#page-index');
    preview.replaceChildren(template.content.cloneNode(true));
    preview.querySelectorAll('a[href*=".html"]').forEach(a=>a.setAttribute('href','#'+a.getAttribute('href').replace('.html','')));
    document.title=(key?key.toUpperCase():'Home')+' | Shift Driving School';
    init(search);
    if(id&&document.getElementById(id))document.getElementById(id).scrollIntoView();
    else window.scrollTo(0,0);
  }
  preview.addEventListener("click",e=>{const a=e.target.closest("a");if(a&&a.hash===location.hash){closeMenu();window.scrollTo(0,0)}});
  window.addEventListener('hashchange',route);
  one('.skip').onclick=e=>{e.preventDefault();one('main').tabIndex=-1;one('main').focus()};
  route();
}else init(location.search);
