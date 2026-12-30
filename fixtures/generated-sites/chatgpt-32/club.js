const menu=document.querySelector('.toggle'), nav=document.querySelector('#navigation');
function setMenu(open){
  menu.setAttribute('aria-expanded',String(open));
  nav.classList.toggle('open',open);
}
menu.onclick=()=>setMenu(!nav.classList.contains('open'));
document.addEventListener('click',e=>{if(!menu.contains(e.target))setMenu(false)});
document.addEventListener('keydown',e=>{
  if(e.key==='Escape'&&nav.classList.contains('open')){setMenu(false);menu.focus()}
});
function initialise(params){
 const slides=document.querySelector('.slides');
 if(slides){
  let n=0;
  function show(i){
   n=(i+3)%3;
   slides.dataset.show=n;
   [...slides.children].forEach((el,j)=>el.setAttribute('aria-hidden',String(j!==n)));
   document.querySelector('.steps span').textContent='0'+(n+1);
   document.querySelector('.steps i').style.setProperty('--offset',100*n+'%');
  }
  show(0);
  document.querySelectorAll('.arrows button').forEach((b,i)=>b.onclick=()=>show(n+(i?1:-1)));
 }
 const choices=document.querySelectorAll('.filters button');
 choices.forEach(button=>button.onclick=()=>{
  choices.forEach(b=>b.setAttribute('aria-pressed',String(b===button)));
  document.querySelectorAll('.match').forEach(row=>row.hidden=button.textContent!=='All'&&row.dataset.side!==button.textContent);
 });
 // Sample fixtures are in Bristol during January and February, when local time is UTC.
 document.querySelectorAll('.add').forEach(b=>b.onclick=()=>{
  const {start,title,venue}=b.dataset;
  const stamp=t=>t.toISOString().replace(/[:-]|\.\d{3}/g,'');
  const date=new Date(start+':00Z');
  const lines=['BEGIN:VCALENDAR','VERSION:2.0','PRODID:-//Alderwick TC//Fixtures//EN','BEGIN:VEVENT',
   'UID:'+stamp(date)+'@alderwick.example','DTSTAMP:'+stamp(new Date()),'DTSTART:'+stamp(date),
   'DTEND:'+stamp(new Date(+date+7200000)),'SUMMARY:'+title,'LOCATION:'+venue.replaceAll(',', '\\,'),
   'END:VEVENT','END:VCALENDAR',''];
  const a=document.createElement('a');
  a.href=URL.createObjectURL(new Blob([lines.join('\r\n')],{type:'text/calendar;charset=utf-8'}));
  a.download='Alderwick-'+start.slice(0,10)+'.ics';
  a.click();setTimeout(()=>URL.revokeObjectURL(a.href),3000);
 });
 const form=document.querySelector('form');
 if(form){
  const select=form.elements.topic, draft=form.querySelector('.draft');
  if([...select.options].some(o=>o.value===params.get('topic')))select.value=params.get('topic');
  form.oninput=()=>draft.hidden=true;
  form.onsubmit=e=>{
   e.preventDefault();
   const subject=select.selectedOptions[0].textContent;
   const body=form.elements.message.value.trim()+'\n\n'+form.elements.sender.value.trim()+'\n'+form.elements.email.value.trim();
   draft.querySelector('pre').textContent=subject+'\n\n'+body;
   draft.querySelector('a').href='mailto:hello@alderwick.example?subject='+encodeURIComponent(subject)+'&body='+encodeURIComponent(body);
   draft.hidden=false;draft.scrollIntoView({block:'nearest'});
  };
 }
}
initialise(new URLSearchParams(location.search));
