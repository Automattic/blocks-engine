(() => {
  const cityClock = new Intl.DateTimeFormat('en-CA', {timeZone:'America/Vancouver', weekday:'short'});
  function showHours() {
    const day = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'].indexOf(cityClock.format(new Date()));
    document.querySelectorAll('tr[data-days]').forEach(row => {
      const match = row.dataset.days.split(' ').includes(String(day));
      row.classList.toggle('current', match);
      if (match) {
        const time = row.querySelector('td').textContent;
        document.querySelector('.today span').textContent = time === 'Closed' ? 'Closed today' : 'Today: ' + time;
      }
    });
  }
  showHours();
  setInterval(showHours, 60000);

  const group = document.querySelector('.filters');
  group.hidden = false;
  const beers = document.querySelectorAll('.board details');
  group.querySelectorAll('button').forEach(button => {
    button.addEventListener('click', () => {
      const filter = button.dataset.filter;
      group.querySelector('[aria-pressed=true]').setAttribute('aria-pressed','false');
      button.setAttribute('aria-pressed','true');
      beers.forEach(beer => {
        beer.hidden = filter !== 'all' && filter !== beer.dataset.kind;
        if (beer.hidden) beer.open = false;
      });
      document.querySelector('#result').textContent = document.querySelectorAll('.board details:not([hidden])').length + ' beers shown';
    });
  });

  const menu = document.querySelector('.burger');
  const links = document.querySelector('nav');
  const small = window.matchMedia('(max-width:700px)');
  function setMenu(open) {
    menu.hidden = !small.matches;
    menu.setAttribute('aria-expanded', String(open));
    menu.setAttribute('aria-label', open ? 'Close menu' : 'Open menu');
    links.hidden = small.matches && !open;
  }
  setMenu(false);
  small.addEventListener('change', () => setMenu(false));
  menu.addEventListener('click', () => setMenu(links.hidden));
  document.addEventListener('click', e => {if (!menu.contains(e.target)) setMenu(false)});
  document.addEventListener('keydown', e => {
    if (e.key === 'Escape' && menu.getAttribute('aria-expanded') === 'true') {
      setMenu(false);
      menu.focus();
    }
  });
})();
