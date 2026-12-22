// The projected theme.json button element changes no computed value of filled,
// outline, chip, icon and form submit buttons, at rest or on hover, and each
// button rests in the source's look.
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';

const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const fixture = JSON.parse(execFileSync('php', [fileURLToPath(new URL('./inherited-font-shorthand-button-element.php', import.meta.url)), '--fixture'], {encoding: 'utf8', maxBuffer: 1 << 26}));
const presets = [
    ...(fixture.settings.color?.palette ?? []).map(({slug, color}) => `--wp--preset--color--${slug}:${color}`),
    ...(fixture.settings.typography?.fontSizes ?? []).map(({slug, size}) => `--wp--preset--font-size--${slug}:${size}`),
    ...(fixture.settings.typography?.fontFamilies ?? []).map(({slug, fontFamily}) => `--wp--preset--font-family--${slug}:${fontFamily}`),
    ...(fixture.settings.spacing?.spacingSizes ?? []).map(({slug, size}) => `--wp--preset--spacing--${slug}:${size}`),
].join(';');
// WordPress's own button rules: the block's stylesheet and core's theme.json.
const core = '.wp-block-button__link{box-sizing:border-box;cursor:pointer;display:inline-block;text-align:center;word-break:break-word}'
    + ':where(.wp-block-button__link){border-radius:9999px}'
    + ':root :where(.wp-element-button,.wp-block-button__link){background-color:#32373c;border-width:0;color:#fff;font-family:inherit;font-size:inherit;font-style:inherit;font-weight:inherit;letter-spacing:inherit;line-height:inherit;text-transform:inherit;text-decoration:none;padding:calc(.667em + 2px) calc(1.333em + 2px)}';
// The projected element as WordPress prints it, states included.
const value = text => text.replace(/^var:preset\|([\w-]+)\|([\w-]+)$/, 'var(--wp--preset--$1--$2)');
const declarations = ({color = {}, typography = {}, border = {}, spacing = {}}) => Object.entries({
    color: color.text, 'background-color': color.background, 'border-radius': border.radius,
    ...Object.fromEntries(Object.entries(typography).map(([name, text]) => [name.replace(/[A-Z]/g, letter => `-${letter.toLowerCase()}`), text])),
    ...(typeof spacing.padding === 'object' ? Object.fromEntries(Object.entries(spacing.padding).map(([side, text]) => [`padding-${side}`, text])) : {padding: spacing.padding}),
}).filter(([, text]) => text !== undefined).map(([name, text]) => `${name}:${value(text)}`).join(';');
const element = ['', ':hover'].map(state => `:root :where(.wp-element-button${state},.wp-block-button__link${state}){${declarations((state ? fixture.button?.[state] : fixture.button) ?? {})}}`).join('');
const imported = (route, elementCss) => `<!doctype html><html class="${fixture.root_classes[route]}"><head><style>:root{${presets}}${core}${elementCss}</style><style>${fixture.css}</style></head><body>${fixture.pages[route]}</body></html>`;

const all = node => Object.fromEntries([...getComputedStyle(node)].map(name => [name, getComputedStyle(node).getPropertyValue(name)]));
const paint = ['color', 'background-color', 'border-top-color', 'border-top-width', 'border-top-style', 'border-top-left-radius', 'font-family', 'font-size', 'font-weight'];
const pages = {
    'index.html': ['filled', 'a.action'],
    'about.html': ['outline', 'a.action'],
    'tools.html': ['chip', '.chips button'],
    'gallery.html': ['icon', 'button.close'],
    'contact.html': ['submit', 'button.action'],
};
const browser = await chromium.launch({executablePath: process.env.CHROME_PATH || undefined});
try {
    const page = await browser.newPage();
    const states = async (html, selector) => {
        await page.mouse.move(0, 0);
        await page.setContent(html);
        const button = page.locator(selector).first();
        const rest = await button.evaluate(all);
        await button.hover();
        return {rest, hover: await button.evaluate(all)};
    };
    for (const [route, [name, selector]] of Object.entries(pages)) {
        const source = await states(fixture.source[route], selector);
        const without = await states(imported(route, ''), '.wp-block-button__link');
        const styled = await states(imported(route, element), '.wp-block-button__link');
        assert.deepEqual(styled, without, `${name}: the button element changes nothing`);
        for (const property of paint) {
            // A border with no width paints no colour or style.
            if (/^border-top-(?:color|style)$/.test(property) && source.rest['border-top-width'] === '0px') continue;
            assert.equal(styled.rest[property], source.rest[property], `${name}: ${property} matches the source`);
        }
    }
    console.log('inherited font shorthand button element browser ok');
} finally {
    await browser.close();
}
