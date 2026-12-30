(() => {
  const one = (s, root=document) => root.querySelector(s);
  const all = s => [...document.querySelectorAll(s)];
  const stock = JSON.parse(one('#stock').textContent);
  const panel = one('#panel'), content = one('.contents'), main = one('main');
  const dropdown = one('#dropdown'), shop = one('#shopbtn');
  const heart = one('.heart').outerHTML, arrow = one('.right').outerHTML;
  const email = 'hello@stillwood.example';
  const key = 'stillwood-saved-v1';
  const embedded = !!one('#page-index');
  const images = new Map();
  if (embedded) all('main img').forEach(img => images.set(img.dataset.image, img.src));
  const imageURL = k => images.get(k) || 'images/'+k+'.webp';
  const url = k => embedded ? '#'+k : k+'.html';
  let saved = new Set();
  function readSaved() {
    try {saved = new Set(JSON.parse(localStorage.getItem(key) || '[]').filter(i => stock[i]));} catch {}
  }
  function sync() {
    one('.count').textContent = saved.size;
    one('[data-open=saved]').setAttribute('aria-label','Saved pieces ('+saved.size+')');
    all('[data-save]').forEach(el => {
      const i = Number(el.dataset.save), active = saved.has(i);
      el.setAttribute('aria-pressed', active);
      el.setAttribute('aria-label', (active?'Unsave ':'Save ')+stock[i][1]);
    });
  }
  function showList() {
    const q = (one('#query')?.value || '').trim().toLowerCase();
    const isSaved = panel.dataset.mode === 'saved';
    const rows = stock.map(([k,n,c,p,o,e,m],i) => {
      if (isSaved ? !saved.has(i) : ![n,c,o,e,m].join(' ').toLowerCase().includes(q)) return '';
      return '<div class="row"><a href="'+url(k)+'"><img src="'+imageURL(k)+'" alt=""><span>'+n+'<small>$'+p+' CAD</small></span></a><button class="save" data-save="'+i+'">'+heart+'</button></div>';
    });
    one('#list').innerHTML = rows.join('') || (isSaved ? '<p>Tap the heart on a piece to save it here.</p>' : '<p>No matches. Try a material, decade or piece name.</p>');
    sync();
  }
  function display(mode,i) {
    panel.classList.toggle('zoom',mode==='zoom');
    panel.dataset.mode=mode;
    if (mode==='saved'||mode==='search') {
      content.innerHTML='<h2 id="panel-title">'+(mode==='saved'?'Saved pieces':'Search')+'</h2>'+
       (mode==='search'?'<input type="search" id="query" aria-label="Search pieces" placeholder="Try teak, seating or 1970s">':'')+'<div id="list" aria-live="polite"></div>';
      showList();
    } else if (mode==='zoom'||mode==='enquire') {
      const [k,n,c,p]=stock[i];
      const pic='<img src="'+imageURL(k)+'" alt="'+n+'">';
      const draft='Hi Stillwood,\n\nIs the '+n+' ($'+p+' CAD) still available?\n\n';
      content.innerHTML = mode==='zoom'? '<div id="panel-title">'+pic+'</div>' :
        '<h2 id="panel-title">Piece enquiry</h2><div class="row">'+pic+'<span>'+n+'<small>$'+p+' CAD</small></span></div><p>Ask about availability, arrange a viewing or request a delivery quote. For delivery, please include your postal code.</p><a class="primary" href="mailto:'+email+'?subject='+encodeURIComponent(n+' enquiry')+'&amp;body='+encodeURIComponent(draft)+'">Open email draft '+arrow+'</a><p class="note">Preview only. The sample address '+email+' does not receive mail. No piece will be reserved.</p>';
    } else content.replaceChildren(one('#'+mode).content.cloneNode(true));
    if(!panel.open)panel.showModal();
    panel.scrollTop=0;
    (one('#query') || one('.closeBtn')).focus({preventScroll:true});
  }
  function menu(open) {
    dropdown.hidden=!open;
    shop.setAttribute('aria-expanded',open);
  }
  const groups={all:'All pieces',seating:'Seating',tables:'Tables',storage:'Storage',lighting:'Lighting'};
  const slug = cat => cat.split(' ')[0].toLowerCase();
  function filter(cat) {
    if(!one('.collection'))return;
    let n=0;
    all('[data-group]').forEach(card=>{
      card.hidden=cat!=='All pieces' && card.dataset.group!==cat;
      if(!card.hidden)n++;
    });
    all('[data-filter]').forEach(b=>b.setAttribute('aria-pressed',b.dataset.filter===cat));
    one('sup').textContent=String(n).padStart(2,'0');
  }
  function route() {
    panel.close();
    menu(false);
    const hash=location.hash.slice(1);
    if(hash==='main'){main.focus();return;}
    if(embedded){
      const k=stock.some(([s])=>s===hash)?hash:'index';
      const tpl=one('#page-'+k);
      if(main.dataset.page!==k){
        main.replaceChildren(tpl.content.cloneNode(true));
        main.dataset.page=k;
        document.title=tpl.dataset.title;
        all('main img[data-image]').forEach(img=>img.src=imageURL(img.dataset.image));
        sync();
      }
    }
    const cat=Object.hasOwn(groups,hash)?groups[hash]:null;
    filter(cat || 'All pieces');
    if(cat)one('.collection')?.scrollIntoView();
    else if(embedded)window.scrollTo(0,0);
  }
  document.addEventListener('click',ev=>{
    const el=ev.target.closest('button,a');
    if(!ev.target.closest('.shop'))menu(false);
    if(ev.target===panel){
      const r=panel.getBoundingClientRect();
      if(ev.clientX<r.left||ev.clientX>r.right||ev.clientY<r.top||ev.clientY>r.bottom)panel.close();
    }
    if(!el)return;
    const d=el.dataset;
    if(el===shop){menu(dropdown.hidden);return;}
    menu(false);
    if(el.matches('.closeBtn'))panel.close();
    else if(d.open)display(d.open);
    else if(d.zoom)display('zoom',Number(d.zoom));
    else if(d.enquire)display('enquire',Number(d.enquire));
    else if(d.save){
      const i=Number(d.save);
      if(saved.has(i))saved.delete(i);else saved.add(i);
      try{localStorage.setItem(key,JSON.stringify([...saved]));}catch{}
      if(panel.open && panel.dataset.mode==='saved'){showList();one('.closeBtn').focus();}
      else sync();
    }else if(d.filter){
      filter(d.filter);
      try{history.replaceState(null,'','#'+slug(d.filter));}catch{}
    }else if(el.tagName==='A'&&!ev.ctrlKey&&!ev.metaKey&&!ev.shiftKey){
      panel.close();
      if(d.cat && one('.collection')){
        ev.preventDefault();
        filter(d.cat);
        try{history.replaceState(null,'','#'+slug(d.cat));}catch{}
        one('.collection').scrollIntoView({behavior:matchMedia('(prefers-reduced-motion:reduce)').matches?'instant':'smooth'});
      }else if(embedded&&el.hash===location.hash)route();
    }
  });
  document.addEventListener('input',e=>{if(e.target.id==='query')showList()});
  document.addEventListener('keydown',e=>{if(e.key==='Escape'&&!dropdown.hidden){menu(false);shop.focus();}});
  document.addEventListener('focusin',e=>{if(!e.target.closest('.shop'))menu(false)});
  addEventListener('hashchange',route);
  addEventListener('pageshow',()=>{readSaved();sync()});
  addEventListener('storage',()=>{readSaved();sync();if(panel.open&&panel.dataset.mode==='saved')showList()});
  readSaved();sync();route();
})();
