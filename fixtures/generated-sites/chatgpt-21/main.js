const panels = [...document.querySelectorAll('dialog')];
for (const opener of document.querySelectorAll('[data-open]')) {
  opener.addEventListener('click', () => document.getElementById(opener.dataset.open).showModal());
}
for (const panel of panels) {
  panel.querySelector('.close').onclick = () => panel.close();
  panel.addEventListener('click', event => {
    if (event.clientX < panel.getBoundingClientRect().left) panel.close();
  });
}

const stage = document.querySelector('.stage');
if (stage) {
  const slides = [...stage.querySelectorAll('.slide')];
  const thumbs = [...document.querySelectorAll('.choice')];
  let active = 0;
  const show = index => {
    active = (index + slides.length) % slides.length;
    slides.forEach((slide, i) => {
      slide.hidden = i !== active;
      thumbs[i].setAttribute('aria-pressed', String(i === active));
    });
    stage.querySelector('.number').textContent = String(active + 1).padStart(2, '0');
  };
  thumbs.forEach((thumb, i) => {
    thumb.addEventListener('click', () => {
      show(i);
      if (stage.getBoundingClientRect().top < 0) window.scrollTo(0,0);
    });
  });
  stage.querySelector('.prev').onclick = () => show(active - 1);
  stage.querySelector('.forward').onclick = () => show(active + 1);
  document.addEventListener('keydown', e => {
    if (e.altKey || e.ctrlKey || e.metaKey || stage.closest('[hidden]') || document.querySelector('dialog[open]')) return;
    if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
      const onThumb = thumbs.includes(document.activeElement);
      const onLink = slides.includes(document.activeElement);
      show(active + (e.key === 'ArrowLeft' ? -1 : 1));
      if (onThumb) thumbs[active].focus();
      if (onLink) slides[active].focus();
    }
  });
  let origin;
  stage.addEventListener('touchstart',e => {origin = e.touches.length === 1 ? e.touches[0] : null}, {passive:true});
  stage.addEventListener('touchend',e => {
    if (!origin) return;
    const dx = e.changedTouches[0].clientX - origin.clientX;
    const dy = e.changedTouches[0].clientY - origin.clientY;
    if (Math.abs(dx)>50 && Math.abs(dx)>Math.abs(dy)*1.4) show(active + (dx>0 ? -1 : 1));
    origin = null;
  }, {passive:true});
  const fromHash = () => {
    const idx = slides.findIndex(s => s.dataset.slug === location.hash.slice(1).replace('show-', ''));
    if (idx >= 0) show(idx);
  };
  fromHash();
  window.addEventListener('hashchange', fromHash);
}
