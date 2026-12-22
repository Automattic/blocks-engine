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
  check([opened.open, opened.modal, opened.closeButtons, opened.expanded], [true, true, 1, null], 'modal: an unobserved or modal presentation keeps showModal and the generated Close control');
  await page.locator('#behind').click({ timeout: 500 }).then(() => assert.fail('modal must make the page inert'), () => checks++);
  await page.locator('dialog [data-blocks-engine-dialog-close]').click();
  await page.waitForTimeout(50);
  check((await state(page)).open, false, 'modal: the generated Close control closes it');
  await page.close();
}

await browser.close();
console.log(`captured-dialog-dropdown-panel browser contract passed: ${checks} checks`);
