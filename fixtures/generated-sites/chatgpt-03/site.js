const menu=document.getElementById('menu');
const toggle=document.querySelector('.toggle');
function setMenu(open) {
  toggle.setAttribute('aria-expanded',String(open));
  menu.classList.toggle('open',open);
}
toggle.addEventListener('click',()=>setMenu(!menu.classList.contains('open')));
document.addEventListener('keydown',event=>{
  if(event.key==='Escape' && menu.classList.contains('open')){
    setMenu(false);
    toggle.focus();
  }
});
document.addEventListener('click',event=>{
  if(!event.target.closest('.toggle')) setMenu(false);
});
document.addEventListener('focusin',event=>{
  if(!event.target.closest('header'))setMenu(false);
});
const form=document.querySelector('#request');
if(form){
  const field=id=>document.getElementById(id);
  const review=field('review'), topic=field('topic'),draft=field('draft');
  function setTopic(value){
    if([...topic.options].some(option=>option.value===value)){
      topic.value=value;
      field('consultation').scrollIntoView({behavior:'instant'});
    }
  }
  if(!document.body.dataset.preview)setTopic(location.hash.slice(1));
  form.addEventListener('submit',event=>{
    event.preventDefault();
    draft.textContent='Consultation request — '+topic.selectedOptions[0].text+'\n\n'+field('message').value.trim()+'\n\n'+field('name').value.trim()+'\n'+field('email').value;
    form.hidden=true;
    review.hidden=false;
    field('status').textContent='';
    review.querySelector('h3').focus();
  });
  field('edit').onclick=()=>{
    review.hidden=true;
    form.hidden=false;
    field('name').focus();
  };
  field('copy').onclick=async()=>{
    try{
      await navigator.clipboard.writeText(draft.textContent);
      field('status').textContent='Request copied.';
    }catch{
      const range=document.createRange();
      range.selectNodeContents(draft);
      const selection=window.getSelection();
      selection.removeAllRanges();
      selection.addRange(range);
      field('status').textContent='Request selected. Use your device’s Copy command.';
    }
  };
}
