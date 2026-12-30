(() => {
  const buttons = document.querySelectorAll('.filters button');
  function selectCategory(selected) {
    buttons.forEach(button => {
      const active = button === selected;
      button.setAttribute('aria-pressed', String(active));
      document.getElementById(button.getAttribute('aria-controls')).hidden = !active;
    });
  }
  buttons.forEach(button => button.addEventListener('click', () => selectCategory(button)));
  selectCategory(buttons[0]);
  document.body.classList.add('enhanced');

  const toggle = document.querySelector('.mobile-nav');
  const navigation = document.getElementById('navigation');
  function setNavigation(open) {
    toggle.setAttribute('aria-expanded', String(open));
    navigation.classList.toggle('open', open);
  }
  toggle.addEventListener('click', () => setNavigation(!navigation.classList.contains('open')));
  document.addEventListener('click', event => {
    if (!toggle.contains(event.target)) setNavigation(false);
  });
  document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && navigation.classList.contains('open')) {
      setNavigation(false);
      toggle.focus();
    }
  });
  document.addEventListener('focusin', event => {
    if (!event.target.closest('header')) setNavigation(false);
  });
})();
