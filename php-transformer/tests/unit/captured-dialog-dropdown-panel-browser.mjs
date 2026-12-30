// Real-browser contract for captured dialog modality. The capture records
// whether the source panel was a modal or a dropdown; a dropdown opens without
// making the page inert, its source trigger toggles it, Escape closes it and
// returns focus, and it gets no generated Close control. Modals are unchanged.
// Run `php tests/unit/captured-dialog-panels.php` first for fixtures.
import { readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import assert from 'node:assert/strict';

const playwrightPath = process.env.PLAYWRIGHT_MODULE || 'playwright';
const { chromium } = await import(playwrightPath);
const fixture = JSON.parse(readFileSync(`${tmpdir()}/captured-dialog-dropdown-panel.json`, 'utf8'));
const browser = await chromium.launch({ headless: true });
let checks = 0;
const check = (actual, expected, message) => { assert.deepEqual(actual, expected, message); checks++; };

async function load(markup) {
  const page = await browser.newPage({ viewport: { width: 390, height: 844 } });
  // A page-level control behind the panel proves the page stays interactive.
  await page.setContent(`<style>${fixture.css}</style>${markup}<p style="margin-top:600px"><button id="behind" type="button" onclick="this.dataset.clicked='yes'">Behind</button></p><script>${fixture.script}</script>`);
  return page;
}
const state = page => page.evaluate(() => {
  const dialog = document.querySelector('dialog[data-blocks-engine-triggers]');
  const trigger = document.getElementById(dialog.getAttribute('data-blocks-engine-triggers').split(' ')[0]);
  const control = trigger.matches('button') ? trigger : trigger.querySelector('button');
  const header = document.querySelector('header');
  return {
    open: dialog.open,
    modal: dialog.matches(':modal'),
    expanded: control.getAttribute('aria-expanded'),
    closeButtons: dialog.querySelectorAll('[data-blocks-engine-dialog-close]').length,
    headerClass: header.className,
    headerBackground: getComputedStyle(header).backgroundColor,
    inHeader: header.contains(dialog),
    position: getComputedStyle(dialog).position,
    focus: document.activeElement === control,
  };
});

// Native navigation keeps its authored hover/focus rules after the opened
// capture envelope is restored to resting, including style:null.
{
  const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
  await page.setContent(fixture.existingPanel);
  const panel = page.locator('#more-panel');
  check(await panel.isVisible(), false, 'existing panel is closed at desktop rest');
  await page.getByRole('link', { name: 'More', exact: true }).hover();
  check(await panel.isVisible(), true, 'trigger hover opens the existing panel');
  await page.mouse.move(1400, 850);
  check(await panel.isVisible(), false, 'leaving the trigger closes the panel');
  await page.getByRole('link', { name: 'More', exact: true }).focus();
  check(await panel.isVisible(), true, 'trigger focus opens the existing panel');
  await page.close();
}

// The Wix overflow uses an adopted panel beside the list, not a nested submenu.
{
  const page = await load(fixture.overflowPanel);
  const panel = page.locator('#comp-lb7a1wvzdropWrapper');
  const more = page.getByRole('button', { name: 'المزيد' });
  check(await panel.isVisible(), false, 'overflow stays closed at rest');
  await more.hover();
  check(await panel.getByRole('link', { name: 'تواصل معنا' }).isVisible(), true, 'hover reveals the overflow links');
  await page.mouse.move(380, 500);
  await panel.waitFor({ state: 'hidden' });
  await more.focus();
  const team = panel.getByRole('link', { name: 'Team' });
  check(await team.isVisible(), true, 'focus reveals the overflow links');
  await team.focus();
  check(await team.isVisible(), true, 'moving focus into the panel keeps its links reachable');
  await page.keyboard.press('Escape');
  check(await panel.isVisible(), false, 'Escape restores the resting presentation');
  check(await more.evaluate(node => node === document.activeElement), true, 'Escape returns focus without reopening');
  await page.close();
}

// Both bind their panel to a list item. The capture observed a modal behind the
// navigation link, so it opens by click only, native `<dialog>` or not; the
// overflow menu opens on hover.
for (const shape of ['clickOpener', 'ordinaryClickOpener']) {
  const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
  // Without a doctype, quirks mode limits a bare `:hover` to links.
  await page.setContent(`<!doctype html><style>${fixture.css}ul{margin:0}.I6KBLC{visibility:hidden;height:0}.I6KBLC.ZV7oTb{height:auto}</style>${fixture[shape]}<script>${fixture.script}</script>`);
  const link = page.getByRole('link', { name: 'Request a call' });
  const modal = page.locator(`[data-blocks-engine-triggers="${fixture[`${shape}Trigger`]}"]`);
  // The runtime dismisses in a timeout, so give any opener time to run.
  const settle = () => page.waitForTimeout(50);
  // Forced: a modal opened by the hover would cover the link and stall it.
  await link.hover({ force: true });
  await settle();
  check(await modal.isVisible(), false, 'click opener: hover does not open the modal');
  await page.mouse.move(1400, 850);
  await link.focus();
  await settle();
  check(await modal.isVisible(), false, 'click opener: focus does not open the modal');
  for (const [name, open] of [['click', () => link.click()], ['Enter', () => page.keyboard.press('Enter')]]) {
    await open();
    check(await modal.isVisible(), true, `click opener: ${name} opens the modal`);
    await page.keyboard.press('Escape');
    await settle();
    check([await modal.isVisible(), await link.evaluate(node => node === document.activeElement)], [false, true], `click opener: Escape closes the modal after ${name} and returns focus`);
  }
  const panel = page.locator('#comp-lb7a1wvzdropWrapper');
  const more = page.getByRole('button', { name: 'المزيد' });
  await more.hover();
  check(await panel.isVisible(), true, 'overflow menu: hover still opens it');
  await panel.getByRole('link', { name: 'Team' }).hover();
  await settle();
  check(await panel.isVisible(), true, 'overflow menu: it stays open while the pointer is in the panel');
  await page.mouse.move(1400, 850);
  await panel.waitFor({ state: 'hidden' });
  await more.focus();
  check(await panel.isVisible(), true, 'overflow menu: focus still opens it');
  await page.close();
}

// A menu the source opened over the whole page, its own trigger included. The
// source kept that trigger on top as the close control, so the panel has none.
for (const own of [false, true]) {
  const page = await browser.newPage({ viewport: { width: 390, height: 844 }, hasTouch: true });
  const resting = JSON.stringify({ closed: { class: null, style: null }, opened: { class: null, style: 'display:block;position:fixed;inset:0;z-index:2147483646;overflow:auto;background:#fff' }, modal: true });
  await page.setContent(`<!doctype html><style>${fixture.css}#opener{position:absolute;top:24px;left:330px;width:26px;height:26px}.drawer{position:fixed;inset:0}</style>
    <header><div id="opener" role="button" tabindex="0" aria-label="Menu"></div>
    <div id="menu" data-blocks-engine-presentation="dropdown" data-blocks-engine-placement="in-place" data-blocks-engine-triggers="opener" data-blocks-engine-resting="hidden" data-blocks-engine-resting-state='${resting}'><div class="drawer">${own ? '<button type="button" aria-label="Close menu">Close menu</button>' : '<button type="button">Sign in</button>'}<nav><a href="#about">About</a></nav></div></div></header>
    <script>${fixture.script}</script>`);
  const menu = page.locator('#menu');
  const added = menu.locator('[data-blocks-engine-dialog-close="added"]');
  check([await menu.isVisible(), await added.count()], [false, 0], 'covering menu: it rests closed with nothing added');
  for (let round = 0; round < 2; round++) {
    await page.touchscreen.tap(343, 37);
    check([await menu.isVisible(), await added.count()], [true, own ? 0 : 1], 'covering menu: a close button is added only when the menu has none');
    if (own) await menu.getByRole('button', { name: 'Close menu' }).click();
    else await page.touchscreen.tap(343, 37);
    check([await menu.isVisible(), await added.count()], [false, 0], 'covering menu: a tap where the trigger was closes it, and the added button goes');
  }
  await page.close();
}

// A panel adopted at its authored rest whose source closed rule targets a
// descendant captured open (#8255). The capture runtime hid a closed panel
// whenever its trigger was rendered, and left authored CSS in charge only
// while every trigger was concealed (the desktop nav of #6495).
{
  const sourceCss = 'body{margin:0}.menu{position:relative;display:flex;gap:16px}.mega{position:absolute;top:100%;left:0;right:0;display:flex}.mega>.mega-col:not(.e-active){display:none}';
  const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
  await page.setContent(`<style>${fixture.css}${sourceCss}</style>${fixture.restingDescendant}<main><h1>Hero</h1></main><script>${fixture.script}</script>`);
  const toggle = page.getByRole('button', { name: 'Open Services' });
  const column = page.getByRole('heading', { name: 'Airco' });
  check(await toggle.isVisible(), true, 'mega menu: the toggle is rendered at desktop');
  check(await column.isVisible(), false, 'mega menu: the panel is closed on load while its toggle is rendered');
  await toggle.click();
  check([await column.isVisible(), await toggle.getAttribute('aria-expanded')], [true, 'true'], 'mega menu: the toggle opens the panel');
  await toggle.click();
  check([await column.isVisible(), await toggle.getAttribute('aria-expanded')], [false, 'false'], 'mega menu: the toggle closes the panel again');
  await toggle.click();
  await page.keyboard.press('Escape');
  check(await column.isVisible(), false, 'mega menu: Escape closes the panel');
  // Concealing every trigger hands the closed panel back to authored CSS.
  await page.addStyleTag({ content: '#services-toggle{display:none}' });
  await page.setViewportSize({ width: 1280, height: 900 });
  check(await column.isVisible(), true, 'mega menu: with its toggle concealed, the panel keeps its authored resting presentation');
  await page.close();
}

for (const [name, markup, placement] of [['in-place', fixture.inPlace, 'static'], ['under-header', fixture.underHeader, 'fixed']]) {
  const page = await load(markup);
  const control = page.locator('dialog[data-blocks-engine-triggers]').evaluateHandle(dialog => document.getElementById(dialog.getAttribute('data-blocks-engine-triggers').split(' ')[0]).querySelector('button'));
  check((await state(page)).expanded, 'false', `${name}: the trigger starts collapsed`);
  await (await control).asElement().click();
  const opened = await state(page);
  check([opened.open, opened.modal, opened.expanded, opened.closeButtons], [true, false, 'true', 0], `${name}: the trigger opens a non-modal dropdown without a generated Close control`);
  check([opened.headerClass.includes('bg-dark'), opened.headerBackground], [true, 'rgb(2, 6, 23)'], `${name}: the recorded header open state is replayed`);
  if (name === 'in-place') {
    check([opened.inHeader, opened.position], [true, placement], `${name}: the dropdown keeps its evidence-derived placement`);
  } else {
    // The dialog travels with the shared header part. DOM containment does not
    // determine placement: fixed positioning must still resolve to the viewport,
    // not a containing block introduced by a transformed/contained ancestor.
    check(opened.position, placement, `${name}: the dropdown keeps fixed placement`);
    const checkGeometry = async () => {
      const geometry = await page.evaluate(() => {
        const panel = document.querySelector('dialog[data-blocks-engine-triggers]').getBoundingClientRect();
        const header = document.querySelector('header').getBoundingClientRect();
        return { left: panel.left, top: panel.top, width: panel.width, headerBottom: header.bottom, viewportWidth: innerWidth };
      });
      check(Math.abs(geometry.left) <= 1 && Math.abs(geometry.top - geometry.headerBottom) <= 1 && Math.abs(geometry.width - geometry.viewportWidth) <= 1, true, `${name}: the panel sits directly under the header at viewport width (${JSON.stringify(geometry)})`);
    };
    await checkGeometry();
    await page.setViewportSize({ width: 768, height: 600 });
    await checkGeometry();
    await page.evaluate(() => window.scrollTo(0, 200));
    await checkGeometry();
    await page.setViewportSize({ width: 390, height: 844 });
  }
  await page.locator('#behind').click({ timeout: 2000 });
  check(await page.evaluate(() => document.getElementById('behind').dataset.clicked), 'yes', `${name}: the page behind an open dropdown stays interactive`);
  check((await state(page)).open, true, `${name}: no outside-click dismissal is invented`);
  await (await control).asElement().click();
  await page.waitForTimeout(50);
  const toggled = await state(page);
  check([toggled.open, toggled.expanded, toggled.headerClass.includes('bg-dark')], [false, 'false', false], `${name}: the trigger toggles the dropdown closed and restores the header`);
  await (await control).asElement().click();
  await page.locator('dialog a, dialog [href]').first().focus().catch(() => {});
  await page.keyboard.press('Escape');
  await page.waitForTimeout(50);
  const escaped = await state(page);
  check([escaped.open, escaped.expanded, escaped.focus, escaped.headerClass.includes('bg-transparent')], [false, 'false', true, true], `${name}: Escape closes the dropdown and returns focus to the trigger`);
  await page.close();
}

{
  const page = await load(fixture.modal);
  await page.locator('.wp-block-button button').click();
  const opened = await state(page);
  check([opened.open, opened.modal, opened.closeButtons, opened.expanded], [true, true, 1, 'true'], 'modal: an unobserved or modal presentation keeps showModal and the generated Close control, and its opener says it is open');
  await page.locator('#behind').click({ timeout: 500 }).then(() => assert.fail('modal must make the page inert'), () => checks++);
  await page.locator('dialog [data-blocks-engine-dialog-close]').click();
  await page.waitForTimeout(50);
  check((await state(page)).open, false, 'modal: the generated Close control closes it');
  await page.close();
}

// A drawer its source script slid in from beyond the viewport edge opens on
// screen, by tap and by keyboard, and closes again.
{
  const page = await browser.newPage({ viewport: { width: 390, height: 844 }, hasTouch: true });
  await page.setContent(`<style>${fixture.css}</style>${fixture.parkedDrawer}<script>${fixture.script}</script>`);
  const opener = page.getByRole('button', { name: 'Open menu' });
  const drawer = () => page.evaluate(() => {
    const dialog = document.querySelector('dialog[data-blocks-engine-triggers]');
    const { left, right } = dialog.getBoundingClientRect();
    const link = dialog.querySelector('a').getBoundingClientRect();
    return { open: dialog.open, span: [left, right], linkHit: document.elementFromPoint(link.left + link.width / 2, link.top + link.height / 2)?.textContent.trim() ?? null };
  });
  const shown = { open: true, span: [90, 390], linkHit: 'Alpha' };
  check([(await drawer()).open, await opener.getAttribute('aria-expanded')], [false, 'false'], 'parked drawer: rests closed');
  await opener.tap();
  check(await drawer(), shown, 'parked drawer: a tap opens it inside the viewport');
  check(await page.locator('[aria-expanded]').first().getAttribute('aria-expanded'), 'true', 'parked drawer: the opener says it is open');
  await page.keyboard.press('Escape');
  await page.waitForTimeout(50);
  check([(await drawer()).open, await opener.getAttribute('aria-expanded'), await opener.evaluate(node => node === document.activeElement)], [false, 'false', true], 'parked drawer: Escape closes it and returns focus');
  await page.keyboard.press('Enter');
  check(await drawer(), shown, 'parked drawer: Enter opens it again');
  await page.getByRole('button', { name: 'Close' }).tap();
  check((await drawer()).open, false, 'parked drawer: the Close control closes it');
  await page.close();
}

// Following a link to a place in this page dismisses the open panel, as
// core/navigation's overlay does. Served from a URL, so that links resolve.
async function visit(markup, viewport = { width: 390, height: 844 }) {
  const page = await browser.newPage({ viewport });
  await page.route('**/*', route => route.fulfill({ contentType: 'text/html', body: '<!doctype html><title>Other page</title>' }));
  await page.route('https://example.test/', route => route.fulfill({ contentType: 'text/html', body: markup }));
  await page.goto('https://example.test/');
  return page;
}
{
  // Another captured dialog, opened by a link inside the menu.
  const ask = '<dialog id="ask-dialog" data-blocks-engine-triggers="ask"><p>Ask us</p></dialog>';
  const markup = fixture.sectionLinks.replace('</head>', () => `<style>${fixture.css}</style></head>`).replace('</body>', () => `${ask}<script>${fixture.script}</script></body>`);
  const menu = page => page.evaluate(() => {
    const nav = document.querySelector('#primary-navigation');
    return { open: nav.hasAttribute('open'), className: nav.className, style: nav.getAttribute('style'), visible: nav.checkVisibility(), expanded: document.querySelector('.menu-toggle').getAttribute('aria-expanded') };
  });
  const opened = { open: true, className: 'nav open', style: null, visible: true, expanded: 'true' };
  const closed = { open: false, className: 'nav', style: null, visible: false, expanded: 'false' };
  const arrived = (page, id) => page.evaluate(id => [location.hash, Math.abs(Math.round(document.getElementById(id).getBoundingClientRect().top))], id);
  const page = await visit(markup);
  const toggle = page.getByRole('button', { name: 'Menu' });
  const link = name => page.getByRole('navigation').getByRole('link', { name, exact: true });

  for (const [name, id, follow] of [['Services', 'services', () => link('Services').click()], ['About', 'about', () => link('About').press('Enter')], ['About', 'about', () => link('About').click()]]) {
    await toggle.click();
    check(await menu(page), opened, `section links: the toggle opens the menu before ${name}`);
    await follow();
    await page.waitForTimeout(50);
    check(await menu(page), closed, `section links: following ${name} closes the menu at its resting state`);
    check(await arrived(page, id), [`#${id}`, 0], `section links: following ${name} updates the address and scrolls to the section`);
    check(await toggle.evaluate(node => node === document.activeElement), false, `section links: following ${name} leaves focus with the section, not the toggle`);
  }

  await page.evaluate(() => scrollTo(0, 0));
  await toggle.click();
  for (const key of ['ctrlKey', 'metaKey', 'shiftKey']) {
    // Dispatched, so that no other tab or window opens.
    await link('Services').evaluate((node, key) => node.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, [key]: true })), key);
    check(await menu(page), opened, `section links: a click with ${key} keeps the menu open`);
  }
  await link('Services').click({ button: 'middle' });
  check(await menu(page), opened, 'section links: a middle click keeps the menu open');
  await link('Services').evaluate(node => { node.addEventListener('click', event => event.preventDefault(), { once: true }); node.click(); });
  check(await menu(page), opened, 'section links: a cancelled click keeps the menu open');
  for (const name of ['More', 'Bare', 'Missing']) {
    await link(name).click();
    check(await menu(page), opened, `section links: ${name} leads nowhere outside the menu and keeps it open`);
  }
  await link('Ask').click();
  check([await page.locator('#ask-dialog').evaluate(node => node.open), await menu(page)], [true, opened], 'section links: a link that opens another captured dialog keeps the menu open');
  await page.locator('#ask-dialog').evaluate(node => node.close());
  await link('Top').click();
  check([await menu(page), await page.evaluate(() => scrollY)], [closed, 0], 'section links: a link to the top of the page closes the menu');
  await toggle.click();
  await link('News').click();
  await page.waitForURL('https://example.test/news');
  check(await page.title(), 'Other page', 'section links: a link to another page still navigates');
  await page.close();

  const wide = await visit(markup, { width: 1200, height: 844 });
  await wide.evaluate(() => { document.querySelector('#primary-navigation').addEventListener('close', () => { document.body.dataset.closed = 'yes'; }); });
  await wide.getByRole('link', { name: 'Services', exact: true }).click();
  check([await arrived(wide, 'services'), await menu(wide), await wide.evaluate(() => document.body.dataset.closed ?? null)], [['#services', 0], { ...closed, visible: true }, null], 'section links: a menu resting in the page at desktop is unaffected');
  await wide.close();
}
{
  // A modal makes the page inert, so the place its link names is unreachable
  // until it closes.
  const page = await visit(`<!doctype html><style>${fixture.css}</style>${fixture.modal.replace('"/one"', '"#place"')}<h2 id="place" style="margin:1500px 0">Place</h2><script>${fixture.script}</script>`);
  await page.locator('.wp-block-button button').click();
  check((await state(page)).modal, true, 'modal section link: the modal is open');
  await page.locator('dialog').getByRole('link', { name: 'One' }).click();
  await page.waitForTimeout(50);
  const after = await state(page);
  check([after.open, after.focus, await page.evaluate(() => [location.hash, Math.round(document.getElementById('place').getBoundingClientRect().top)])], [false, false, ['#place', 0]], 'modal section link: following it closes the modal and shows the section');
  await page.close();
}

// Simulate rendered Query Loop cards: the first keeps its ids, the second
// repeats them, and the third drops them. All still carry aria-controls.
for (const [device, width] of [['desktop', 1000], ['tablet', 700], ['mobile', 390]]) {
  const page = await browser.newPage({ viewport: { width, height: 844 } });
  await page.setContent(`<!doctype html><style>${fixture.css}
    main { position: relative; }
    article { height: 140px; }
    article:nth-child(2) { padding-left: 40px; }
    article:nth-child(3) { padding-left: 80px; }
    article .wp-block-button:not(.${device}) { display: none; }
    .action-menu { position: absolute; top: 30px; left: 8px; margin: 0; }
    </style>${fixture.deviceCopies}`);
  await page.locator('article').evaluate(card => {
    card.after(card.cloneNode(true));
    const withoutIds = card.cloneNode(true);
    withoutIds.querySelectorAll('[id]').forEach(node => node.removeAttribute('id'));
    card.parentElement.children[1].after(withoutIds);
  });
  await page.addScriptTag({ content: fixture.script });
  const buttons = page.locator(`article .wp-block-button.${device} button`);
  const opened = page.locator('[data-blocks-engine-triggers][open]');
  for (const card of [0, 1, 2]) {
    const button = buttons.nth(card);
    await button.click();
    check(await opened.count(), 1, `${device}: only one panel opens`);
    check((await opened.textContent()).trim(), device === 'tablet' ? 'Tablet action' : 'Shared action', `${device}: opens the intended panel`);
    check(await buttons.evaluateAll(nodes => nodes.map(node => node.getAttribute('aria-expanded'))), [0, 1, 2].map(index => String(index === card)), `${device}: only the clicked card expands`);
    const triggerBox = await button.boundingBox();
    const menuBox = await opened.boundingBox();
    check([Math.round(menuBox.x - triggerBox.x), Math.round(menuBox.y - triggerBox.y)], [0, 30], `${device}: the panel is anchored to the clicked card`);
  }
  await page.keyboard.press('Escape');
  check(await opened.count(), 0, `${device}: Escape closes the panel`);
  check(await buttons.nth(2).evaluate(node => node === document.activeElement), true, `${device}: Escape restores focus to the clicked button`);
  await page.close();
}

await browser.close();
console.log(`captured-dialog-dropdown-panel browser contract passed: ${checks} checks`);
