// Set a real recipient to enable the email draft action after review.
const tourEmail = '';
const get = id => document.getElementById(id);
const menu = get('nav');
const toggle = document.querySelector('.toggle');
function setMenu(open){
  menu.classList.toggle('open',open);
  toggle.setAttribute('aria-expanded',String(open));
  toggle.setAttribute('aria-label',open?'Close menu':'Open menu');
}
toggle.onclick = () => setMenu(!menu.classList.contains('open'));
document.addEventListener('click',e => {
  if(!toggle.contains(e.target)) setMenu(false);
});
document.addEventListener('keydown',e => {
  if(e.key==='Escape' && menu.classList.contains('open')){
    setMenu(false);
    toggle.focus();
  }
});

const slides = Array.from(document.querySelectorAll('.photos img'));
let current = 0;
function moveSlide(delta){
  current = (current + delta + slides.length) % slides.length;
  slides.forEach((img,i) => {
    img.classList.toggle('active',current === i);
    img.setAttribute('aria-hidden',String(i !== current));
  });
  get('number').textContent = String(current + 1).padStart(2,'0');
  document.querySelector('.progress').style.setProperty('--pos',current*100+'%');
  get('slide-status').textContent = slides[current].dataset.name+', '+(current+1)+' of '+slides.length;
}
get('prev').onclick = () => moveSlide(-1);
get('next').onclick = () => moveSlide(1);
let startX, startY;
const hero = document.querySelector('.hero');
hero.addEventListener('touchstart',e=>{
  startX=e.touches[0].clientX;
  startY=e.touches[0].clientY;
},{passive:true});
hero.addEventListener('touchend',e=>{
  const dx = e.changedTouches[0].clientX-startX;
  if(Math.abs(dx)>55 && Math.abs(e.changedTouches[0].clientY-startY)<45) moveSlide(dx<0?1:-1);
},{passive:true});

const form = get('request');
const review = get('review');
const date = form.elements.date;
const localDate = new Intl.DateTimeFormat('sv-SE',{timeZone:'America/Vancouver',year:'numeric',month:'2-digit',day:'2-digit'});
function checkDay(){
  date.min = localDate.format(new Date());
  const day = new Date(date.value+'T12:00:00').getDay();
  date.setCustomValidity(day===0 || day===6 ? 'Please choose a weekday, Monday to Friday.' : '');
}
date.addEventListener('input',checkDay);
date.addEventListener('focus',checkDay);
checkDay();
function showForm(){
  form.hidden=false;
  review.hidden=true;
}
document.querySelectorAll('[data-plan]').forEach(link=>{
  link.onclick=()=>{
    showForm();
    get('plan').value=link.dataset.plan;
  };
});
get('edit').onclick = () => {
  showForm();
  form.elements.fullName.focus();
};
if(tourEmail) get('notice').textContent='Review your details, then send the request from your email app.';
form.onsubmit = event => {
  event.preventDefault();
  checkDay();
  if(!form.reportValidity()) return;
  const data = Object.fromEntries(new FormData(form));
  const prettyDate = new Date(data.date+'T12:00:00').toLocaleDateString('en-CA',{dateStyle:'full'});
  const message = [
    'I’d like to tour Dayroom.',
    'Name: '+data.fullName.trim(),
    'Email: '+data.email.trim(),
    'Date: '+prettyDate,
    'Time: '+data.time+' (Pacific)',
    'Plan: '+data.plan,
    data.notes.trim() ? 'Notes: '+data.notes.trim() : ''
  ].filter(Boolean).join('\n');
  get('summary').textContent=message;
  get('feedback').textContent='';
  get('description').textContent=tourEmail
    ? 'Send the draft from your email app to request a visit. We’ll confirm the time by email.'
    : 'Preview only. No request has been sent and no time has been reserved.';
  if(tourEmail){
    get('email').href='mailto:'+tourEmail+'?subject=Dayroom%20tour%20request&body='+encodeURIComponent(message);
    get('email').hidden=false;
  }
  form.hidden=true;
  review.hidden=false;
  review.querySelector('h3').focus();
};
get('copy').onclick=async ()=>{
  try{
    await navigator.clipboard.writeText(get('summary').textContent);
    get('feedback').textContent='Request copied. Nothing was sent.';
  }catch{
    const range = document.createRange();
    range.selectNodeContents(get('summary'));
    const selection = window.getSelection();
    selection.removeAllRanges();
    selection.addRange(range);
    get('feedback').textContent='Your request is selected. Use your device’s Copy command.';
  }
};
