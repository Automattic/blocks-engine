"use strict";
const $ = selector => document.querySelector(selector);
const menu = $('#menu'), nav = $('#nav');
function expand(open) {
  nav.classList.toggle('open',open);
  menu.setAttribute('aria-expanded', String(open));
}
menu.onclick = () => expand(!nav.classList.contains('open'));
document.addEventListener('click', e => { if (!menu.contains(e.target)) expand(false); });
document.addEventListener('keydown', e => {
  if (e.key === 'Escape' && nav.classList.contains('open')) {expand(false); menu.focus();}
});
document.querySelectorAll('dialog').forEach(dialog => {
  dialog.querySelector('.close').onclick = () => dialog.close();
  dialog.addEventListener('click',e => {if(e.target === dialog) dialog.close();});
});

// Reuse the images already present in the page.
const photos = [...document.images].filter(img=>img.hasAttribute('src')).map(img=>({src:img.src,alt:img.alt}));
const names = ['The house and pool','The sitting room','The main bedroom','The terrace','Tavira'];
let active = 0, slide = 0;
const viewer = $('#viewer');
function setPhoto(img,idx) {
  img.src = photos[idx].src;
  img.alt = photos[idx].alt;
}
function showCover(offset) {
  active = (active + offset + photos.length)%photos.length;
  setPhoto($('#cover'),active);
  $('#current span').textContent = String(active+1).padStart(2,'0');
  $('#current').style.setProperty('--progress',(active+1)/photos.length*100+'%');
}
function showPhoto(index) {
  slide = (index+photos.length)%photos.length;
  setPhoto($('#large'),slide);
  $('.caption span').textContent = (slide+1)+' / '+photos.length+'   ·   '+names[slide];
  if(!viewer.open) viewer.showModal();
}
$('#gallery').onclick = () => showPhoto(active);
document.querySelectorAll('[data-index]').forEach(btn => btn.onclick = () => showPhoto(Number(btn.dataset.index)));
$('.hero .prev').onclick = () => showCover(-1);
$('.hero .next').onclick = () => showCover(1);
$('#viewer .prev').onclick = () => showPhoto(slide-1);
$('#viewer .next').onclick = () => showPhoto(slide+1);
viewer.addEventListener('keydown', e => {
  if(e.key==='ArrowLeft') showPhoto(slide-1);
  if(e.key==='ArrowRight') showPhoto(slide+1);
});
for(const area of [viewer,$('.hero')]) {
  let x, y;
  area.addEventListener('touchstart', e => {
    x=e.touches[0].clientX; y=e.touches[0].clientY;
  }, {passive:true});
  area.addEventListener('touchend',e=>{
    const dx=e.changedTouches[0].clientX-x, dy=e.changedTouches[0].clientY-y;
    if(Math.abs(dx)>55 && Math.abs(dx)>2*Math.abs(dy)) {
      const step=dx<0?1:-1;
      if(area===viewer) showPhoto(slide+step); else showCover(step);
    }
  },{passive:true});
}

// Use whole UTC days for arithmetic so daylight saving never changes a night count.
const DAY=86400000, now=new Date();
const today=Date.UTC(now.getFullYear(),now.getMonth(),now.getDate());
const makeDate = (m,d) => Date.UTC(now.getFullYear(),now.getMonth()+m,d);
const format = (t,opts) => new Date(t).toLocaleDateString('en-GB',{timeZone:'UTC',...opts});
const full = t => format(t,{day:'numeric',month:'long',year:'numeric'});
const short = t => format(t,{day:'numeric',month:'short'});
// Preview dates only. Replace with verified bookings before going live.
const unavailable = new Set();
for(let m=0;m<24;m++){
  const first=5+(m*5)%14;
  for(let d=first;d<first+4+m%3;d++) unavailable.add(makeDate(m,d));
}
let month=now.getDate()>24?1:0, arrival=null, departure=null;
const grid=$('#grid'), statusText=$('#stay'), draft=$('#draft');
function render(message,focusDate) {
  const start=makeDate(month,1);
  $('#month').textContent=format(start,{month:'long',year:'numeric'});
  $('.planner .prev').disabled=month===0;
  $('.planner .next').disabled=month===23;
  grid.replaceChildren();
  for(let t=start; t<makeDate(month+1,1); t+=DAY) {
    const date = new Date(t), btn=document.createElement('button');
    if(t===start) btn.style.gridColumnStart = (date.getUTCDay()+6)%7+1;
    btn.textContent=date.getUTCDate();
    btn.disabled=t<today||unavailable.has(t);
    const state=t<today?'past':unavailable.has(t)?'booked':t===arrival?'arrival':t===departure?'departure':t>arrival&&t<departure?'range':'available';
    btn.className=state;
    btn.setAttribute('aria-label',full(t)+', '+state);
    if(t===arrival||t===departure) btn.classList.add('selected');
    btn.onclick=()=>pick(t);
    grid.append(btn);
    if(t===focusDate) btn.focus({preventScroll:true});
  }
  $('#clear').disabled=arrival===null;
  draft.hidden=!departure;
  const n=(departure-arrival)/DAY;
  statusText.textContent=message||(!arrival?'Choose your arrival date':!departure?short(arrival)+' arrival · Choose departure':short(arrival)+' – '+short(departure)+' · '+n+(n===1?' night':' nights'));
}
function pick(t) {
  if(!arrival||departure||t<=arrival){arrival=t;departure=null;}
  else {
    for(let day=arrival+DAY;day<t;day+=DAY) {
      if(unavailable.has(day)) {
        render('Your stay crosses a booked date. Choose an earlier departure or clear the dates.',t);
        return;
      }
    }
    departure=t;
  }
  render('',t);
}
$('.planner .prev').onclick=()=>{month--;render();};
$('.planner .next').onclick=()=>{month++;render();};
$('#clear').onclick=()=>{arrival=departure=null;render();grid.querySelector('button:enabled')?.focus({preventScroll:true});};
render();
const message=$('#enquiry textarea');
draft.onclick=()=>{
  message.value='Hello,\n\nIs Casa do Sol available from '+full(arrival)+' to '+full(departure)+'? Could you let me know the total price for our stay?\n\nThank you!';
  $('#copied').textContent='';
  $('#enquiry').showModal();
};
$('#copy').onclick=async()=>{
  message.select();
  let copied=false;
  try {await navigator.clipboard.writeText(message.value);copied=true;}
  catch {try {copied=document.execCommand('copy');} catch {}}
  $('#copied').textContent=copied?'Copied to clipboard.':'Select Copy to copy the highlighted text.';
};
