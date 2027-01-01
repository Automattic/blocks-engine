// A class only one captured device gives a button has to style it there like
// any other class: every property, on both core/button shapes, both ways round.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';
import { wordpressButtonCss } from './wordpress-button-css.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..');
const attribute = 'data-blocks-engine-capture-device-class';
// Each property's value for the shared class and for the device's own class.
const properties = {
    padding: ['14px 16px', '10px 24px'], 'padding-top': ['14px', '4px'], margin: ['0', '9px 7px'], border: ['0 solid red', '3px solid red'],
    'border-radius': ['0', '12px'], background: ['#234930', '#a03'], 'box-shadow': ['none', '0 0 0 4px red'], opacity: ['1', '0.5'],
    color: ['white', '#ff0'], 'font-size': ['14px', '20px'], 'line-height': ['20px', '30px'], 'font-weight': ['400', '700'], 'letter-spacing': ['0', '3px'],
    'text-align': ['left', 'right'], 'justify-content': ['flex-start', 'flex-end'],
    width: ['auto', '260px'], height: ['auto', '70px'], 'min-height': ['0', '66px'], display: ['inline-flex', 'none'],
};
const parents = { block: '', row: 'display:flex;align-items:flex-start;gap:8px', column: 'display:flex;flex-direction:column', grid: 'display:grid' };
const cases = [];
const add = (name, parent, tag, device, display, shared, own) => {
    const classes = { desktop: 'cta', mobile: 'cta', [device]: 'cta cta--own' };
    const css = `*{box-sizing:border-box}body{margin:0;font:16px/24px sans-serif}.box{width:400px;${parents[parent]}}`
        + `.cta{${display && `display:${display};`}vertical-align:top;padding:14px 16px;font:14px/20px sans-serif;border:0 solid red;background:#234930;color:white;text-decoration:none;${shared}}.cta.cta--own{${own}}`;
    cases.push({ name: `${name}, ${device} only, ${display || 'default'} <${tag}> in a ${parent} parent`, html: `<!doctype html><html lang="en"><head><title>Order</title><style>${css}</style></head><body><main><div class="box">`
        + `${'row' === parent ? '<p>Side</p>' : ''}<${tag} class="${classes.desktop}"${'a' === tag ? ' href="/order"' : ' type="button"'} ${attribute}='${JSON.stringify(classes)}'>Choose</${tag}></div><p>after</p></main></body></html>` });
};
for (const device of ['mobile', 'desktop']) for (const tag of ['button', 'a']) {
    for (const [property, [shared, own]] of Object.entries(properties)) for (const parent of ['block', 'row']) add(property, parent, tag, device, 'inline-flex', `${property}:${shared}`, `${property}:${own}`);
    for (const parent of Object.keys(parents)) for (const display of ['flex', 'inline-flex', 'inline-block', 'block', '']) {
        add('padding', parent, tag, device, display, '', 'padding:24px 32px');
    }
}
// The class can also sit on an element around the button.
const around = {
    size: ['width:120px;height:50px', 'width:90px;height:30px'], padding: ['padding:14px 16px', 'padding:4px 6px'], font: ['font-size:14px', 'font-size:22px'],
    paint: ['background:#234930;border-radius:0', 'background:#a03;border-radius:9px'],
};
for (const device of ['mobile', 'desktop']) for (const tag of ['button', 'a']) for (const [name, [shared, own]] of Object.entries(around)) {
    for (const layout of ['', 'display:flex;align-items:center;justify-content:center']) for (const inner of [false, true]) {
        const classes = { desktop: 'cover', mobile: 'cover', [device]: 'cover cover--own' };
        const css = `*{box-sizing:border-box}body{margin:0;font:16px/24px sans-serif}.cover,.inner{width:300px;height:200px}.${inner ? 'inner' : 'cover'}{${layout}}`
            + `.cta{padding:2px 3px;border:0 solid red;font:14px/20px sans-serif;background:#234930;color:white;text-decoration:none;${shared}}.cover--own .cta{${own}}`;
        const control = `<${tag} class="cta"${'a' === tag ? ' href="/order"' : ' type="button"'}>Choose</${tag}>`;
        cases.push({ name: `${name} by a class around it, ${device} only, <${tag}>, ${layout ? 'flex' : 'block'}${inner ? ', inner box' : ''}`, html: `<!doctype html><html lang="en"><head><title>Order</title><style>${css}</style></head><body><main>`
            + `<div class="${classes.desktop}" ${attribute}='${JSON.stringify(classes)}'>${inner ? `<div class="inner">${control}</div>` : control}</div><p>after</p></main></body></html>` });
    }
}
// Restores the recorded classes on each block's root, as the theme does.
const php = `
require $argv[1] . '/vendor/autoload.php';
$output = array();
foreach (json_decode(stream_get_contents(STDIN), true) as $html) {
    $result = (new \\Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform($html)->toArray();
    $css = array_filter($result['assets'] ?? array(), static fn(array $asset): bool => 'css' === ($asset['kind'] ?? ''));
    $blocks = preg_replace_callback('/<!-- wp:\\S+ (\\{(?:(?! -->)[^\\n])*\\}) -->\\s*<([a-z]+)([^>]*)>/', static function (array $match): string {
        $classes = json_decode($match[1], true)['metadata']['blocksEngineRuntimeAttributes']['${attribute}'] ?? null;
        return '<' . $match[2] . $match[3] . (null === $classes ? '' : ' ${attribute}="' . htmlspecialchars($classes, ENT_QUOTES) . '"') . '>';
    }, $result['serialized_blocks']);
    $output[] = '<style>' . implode("\\n", array_column($css, 'content')) . '</style>' . $blocks;
}
echo json_encode($output);`;
const outputs = JSON.parse(execFileSync('php', ['-r', php, root], { input: JSON.stringify(cases.map(({ html }) => html)), encoding: 'utf8', maxBuffer: 1 << 28 }));
const browser = await chromium.launch({ headless: true });
try {
    const page = await browser.newPage({ viewport: { width: 900, height: 500 } });
    const measure = async (html, device) => {
        await page.setContent(html);
        return page.evaluate(([attribute, device]) => {
            for (const node of document.querySelectorAll(`[${attribute}]`)) {
                const classes = JSON.parse(node.getAttribute(attribute));
                node.classList.remove(...Object.values(classes).flatMap(value => value.split(/\s+/)));
                node.classList.add(...classes[device].split(/\s+/));
            }
            const texts = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
            const found = {};
            for (let text; (text = texts.nextNode());) found[text.data.trim()] = text;
            const box = node => { const range = document.createRange(); range.selectNode(node); const { left, top, width, height } = range.getBoundingClientRect(); return [left, top, width, height].map(Math.round); };
            const control = found.Choose.parentElement.closest('a,button');
            const label = getComputedStyle(found.Choose.parentElement), style = getComputedStyle(control);
            const shown = box(found.Choose)[2] > 0;
            let opacity = 1, wrapperPaint = false;
            for (let node = control; node && !node.matches('.box'); node = node.parentElement) {
                const own = getComputedStyle(node);
                opacity *= Number(own.opacity);
                if (node !== control && 'contents' !== own.display && ('rgba(0, 0, 0, 0)' !== own.backgroundColor || parseFloat(own.borderTopWidth) || 'none' !== own.boxShadow)) wrapperPaint = true;
            }
            return { label: box(found.Choose).slice(0, 3), control: box(control), after: box(found.after)[1],
                font: [label.fontSize, label.lineHeight, label.fontWeight, label.letterSpacing, label.color],
                paint: shown && [style.backgroundColor, style.borderTopWidth, style.borderTopLeftRadius, style.boxShadow, opacity], wrapperPaint: shown && wrapperPaint };
        }, [attribute, device]);
    };
    for (const [index, { name, html }] of cases.entries()) for (const device of ['desktop', 'mobile']) {
        const imported = await measure(`<!doctype html><style>${wordpressButtonCss}</style>${outputs[index]}`, device);
        assert.deepEqual(imported, await measure(html, device), `${name}: ${device}`);
    }
    console.log(`Device class buttons: ${cases.length * 2} views match`);
} finally {
    await browser.close();
}
