import { build } from 'esbuild';
// @ts-expect-error jsdom ships no types.
import { JSDOM } from 'jsdom';
import { runInNewContext } from 'node:vm';
import { describe, expect, it } from 'vitest';
import { blocksFromHtml, blockSelectors, type BlockSpec } from '../core/index.js';

const names = (blocks: BlockSpec[]): unknown[] =>
  blocks.map((block) =>
    block.innerBlocks.length ? [block.name, names(block.innerBlocks)] : block.name,
  );

describe('blocksFromHtml', () => {
  it('keeps every element as a core block with its classes', () => {
    const icons: string[] = [];
    const blocks = blocksFromHtml(
      `<section class="s-hero ground"><div class="container"><h1 class="display">Breathe</h1><p class="lead">Classes all week.</p>
			<a class="btn" href="/classes">Book</a> <span>or call</span>
			<ul class="list"><li>Vinyasa</li><li>Yin</li></ul>
			<figure class="photo"><img src="assets/hero-photo.jpg" alt="A studio"><figcaption>Our room</figcaption></figure>
			<a class="card" href="/intro"><h3>Intro pass</h3><p>Two weeks.</p></a>
			<svg class="mark" viewBox="0 0 10 10"><path fill="currentColor" d="M0 0h10v10z"/></svg><hr></div></section>`,
      {
        css: '.mark { color: #b5532f }',
        ink: '#111111',
        saveIcon: (svg) => `icon-${icons.push(svg)}.svg`,
      },
    );
    expect(names(blocks)).toEqual([
      [
        'core/group',
        [
          [
            'core/group',
            [
              'core/heading',
              'core/paragraph',
              'core/paragraph',
              ['core/list', ['core/list-item', 'core/list-item']],
              'core/image',
              ['core/group', ['core/heading', 'core/paragraph']],
              'core/paragraph',
              'core/separator',
            ],
          ],
        ],
      ],
    ]);
    expect(blocks[0].attributes).toMatchObject({
      tagName: 'section',
      className: 's-hero ground',
    });
    const run = blocks[0].innerBlocks[0].innerBlocks[2];
    expect(run.attributes).toMatchObject({ className: 'html-run' });
    expect(run.attributes.content).toContain('<a class="btn" href="/classes">Book</a>');
    expect(blocks[0].innerBlocks[0].innerBlocks[4].attributes).toMatchObject({
      url: 'assets/hero-photo.jpg',
      caption: 'Our room',
    });
    expect(icons[0]).toContain('#b5532f');
  });

  it('lists the posts of the site live, from the markup of the first', () => {
    const [query] = blocksFromHtml(
      `<div data-posts="post:10" class="s-writing__posts"><ul class="s-writing__list">
			<li><article class="s-writing__row"><h2 data-post="title" class="h4"><a href="#">One</a></h2><div data-post="date"><time>May 1</time></div></article></li>
			<li><article class="s-writing__row"><h2 data-post="title" class="h4"><a href="#">Two</a></h2><div data-post="date"><time>May 2</time></div></article></li>
			</ul></div>`,
      { css: '', ink: '#111111', saveIcon: () => '' },
    );
    expect(names([query])).toEqual([
      [
        'core/query',
        [['core/post-template', [['core/group', ['core/post-title', 'core/post-date']]]]],
      ],
    ]);
    expect(query.attributes).toMatchObject({
      className: 's-writing__posts',
      query: { postType: 'post', perPage: 10, inherit: false },
    });
    const row = query.innerBlocks[0].innerBlocks[0];
    // The editor binds a date to its post itself, and would find the page changed without this.
    expect(row.innerBlocks[1].attributes.metadata).toEqual({
      bindings: { datetime: { source: 'core/post-data', args: { field: 'date' } } },
    });
    expect(row.innerBlocks[0].attributes).toEqual({
      className: 'h4',
      isLink: true,
      level: 2,
    });
  });

  it('marks the images of the media library', () => {
    const [figure, words] = blocksFromHtml(
      '<figure><img src="/a.jpg" alt=""></figure><p>One <img src="/a.jpg" class="loaf"></p>',
      { css: '', ink: '#111111', saveIcon: () => '', media: new Map([['/a.jpg', 7]]) },
    );
    expect(figure.attributes).toMatchObject({ id: 7, url: '/a.jpg' });
    expect(words.attributes.content).toContain('class="loaf wp-image-7"');
  });

  it('keeps styling the icons that became images', () =>
    expect(blockSelectors('.menu svg{width:20px;mask:url(a.svg)}', [])).toBe(
      '.menu :is(svg, :where(.is-icon)){width:20px;mask:url(a.svg)}',
    ));

  it('keeps a class selector matching once a block puts its own class first', () =>
    expect(blockSelectors('[class^="s-"] ul{margin:0}', [])).toBe(
      ':is([class^="s-"], [class*=" s-"]) ul{margin:0}',
    ));

  it('publishes nothing that runs', () => {
    const icons: string[] = [];
    const blocks = blocksFromHtml(
      `<div><script>steal()</script ><p>Words <script>steal()</script><a href="/a" onclick="steal()">a</a>
			<a href=" java&#10;script:steal()">b</a></p><svg onload="steal()"><script>steal()</script><path d="M0 0"/></svg></div>`,
      { css: '', ink: '#111111', saveIcon: (svg) => String(icons.push(svg)) },
    );
    expect(icons).toHaveLength(1);
    expect(JSON.stringify([blocks, icons])).not.toContain('steal');
  });

  it('keeps an icon in the text’s color, and one a stylesheet draws from empty elements', () => {
    const [menu] = blocksFromHtml(
      `<p class="menu"><svg viewBox="0 0 9 9"><path d="M0 1h9" fill="none" stroke="currentColor"/></svg><svg viewBox="0 0 9 9"><path fill="#ff8800" d="M0 1h9"/></svg><span class="bar"></span>Menu</p>`,
      { css: '', ink: '#111111', saveIcon: () => 'icon.svg' },
    );
    const content = String(menu.attributes.content);
    expect(content.match(/mask:url\(icon\.svg\)/gu)).toHaveLength(1);
    expect(content).toContain('<span class="bar html-mark">\u2060</span>');
  });

  it('keeps a menu button drawn from plain empty elements, and its label', () => {
    const [menu] = blocksFromHtml(
      `<details class="menu"><summary aria-label="Menu"><span></span><span></span></summary><p>Bread</p></details>`,
      { css: '', ink: '#111111', saveIcon: () => 'icon.svg' },
    );
    expect(menu.attributes.summary).toBe(
      '<span class="html-mark">\u2060</span>'.repeat(2) + '<b class="screen-reader-text">Menu</b>',
    );
  });

  const page = (html: string, css = '') =>
    blocksFromHtml(html, { css, ink: '#111111', saveIcon: () => 'icon.svg' });

  it('makes buttons of the links the stylesheet draws as buttons, and leaves the rest in the text', () => {
    const blocks = page(
      '<div><a class="btn" href="/a">Book</a> <a class="btn" href="/b" target="_blank">Call</a> or <a href="/c">write</a> <a class="btn" href="/d" data-x="1">Kept</a></div>',
      '.btn{padding:1rem;background:#111}',
    );
    expect(names(blocks)).toEqual([
      ['core/group', [['core/buttons', ['core/button', 'core/button']], 'core/paragraph']],
    ]);
    expect(blocks[0].innerBlocks[0].innerBlocks[1].attributes).toEqual({
      className: 'btn',
      url: '/b',
      text: 'Call',
      linkTarget: '_blank',
    });
    expect(blocks[0].innerBlocks[1].attributes.content).toContain('data-x="1"');
  });

  it.each([
    [
      'a row of links',
      '<nav class="menu"><a class="on" href="/a">A</a><a href="/b">B</a></nav>',
      true,
    ],
    [
      'a list of links',
      '<nav><ul><li><a href="/a">A</a></li><li><a href="/b">B</a></li></ul></nav>',
      true,
    ],
    ['more than links', '<nav><a href="/a">A</a><p>Words</p></nav>', false],
    ['a list with classes', '<nav><ul class="x"><li><a href="/a">A</a></li></ul></nav>', false],
    ['what the block would drop', '<nav><a href="/a" aria-current="page">A</a></nav>', false],
  ])('makes a menu of a nav with %s: %#', (_, html, menu) => {
    expect(page(html)[0].name).toBe(menu ? 'core/navigation' : 'core/group');
  });

  it('draws the link inside a button or menu item, and never its wrapper', () => {
    const css =
      '.btn{padding:1rem;background:#111}.btn:hover{color:red}nav{display:flex}nav li>a{color:blue}';
    const blocks = page(
      '<a class="btn" href="/a">Book</a><nav><ul><li><a href="/a">A</a></li></ul></nav>',
      css,
    );
    const { document } = new JSDOM(
      `<div class="wp-block-button btn"><a class="wp-block-button__link">Book</a></div>
      <nav class="wp-block-navigation"><ul class="wp-block-navigation__container"><li class="wp-block-navigation-item"><a class="wp-block-navigation-item__content">A</a></li></ul></nav>`,
    ).window;
    const drawn = (property: string) =>
      [...blockSelectors(css, blocks).matchAll(/([^{}]+)\{([^{}]*)\}/gu)]
        .filter(([, selector, body]) => body.includes(property) && !selector.includes(':hover'))
        .flatMap(([, selector]) => [...document.querySelectorAll(selector)])
        .map((element) => element.textContent + element.tagName);
    expect(new Set(drawn('padding'))).toEqual(new Set(['BookA']));
    expect(new Set(drawn('color:blue'))).toEqual(new Set(['AA']));
  });

  it('keeps the pictures, headings and buttons of a list apart, and words as a list', () => {
    const css = '.btn{padding:1rem;background:#111}';
    const [cards, plain] = page(
      `<ol class="days"><li class="day"><figure><img src="a.jpg" alt=""></figure><h3>One</h3><a class="btn" href="/a">Go</a></li></ol>
      <ul><li>Rye<ul><li>Seeded</li></ul></li></ul>`,
      css,
    );
    expect(names([cards])).toEqual([
      [
        'core/group',
        [['core/group', ['core/image', 'core/heading', ['core/buttons', ['core/button']]]]],
      ],
    ]);
    expect(cards.attributes).toMatchObject({ tagName: 'ol', className: 'days' });
    expect(cards.innerBlocks[0].attributes).toMatchObject({ tagName: 'li', className: 'day' });
    expect(plain.name).toBe('core/list');
  });

  it('keeps the space between phrases on lines of their own out of the lines between them', () => {
    const html = '<h2><span>We bake two things,</span>\n<span>and never hurry</span></h2>';
    const content = (css: string) => page(html, css)[0].attributes.content;
    expect(content('h2 span{display:block}@media (max-width:50em){h2 span{display:inline}}')).toBe(
      '<span>We bake two things, </span><span>and never hurry</span>',
    );
    expect(
      content('h2 span{display:block}@media (min-width:50em){h2 span{display:inline-block}}'),
    ).toBe('<span>We bake two things,</span> <span>and never hurry</span>');
  });

  it.each([
    // [what, css, the page's HTML, the same as WordPress draws it, what the rule is for]
    [
      'a child link, through the wrapper of a run of words',
      '.box>.cta{padding:1rem}',
      '<div class="box"><p>Hi</p><a class="cta" href="/a">Go</a></div>',
      '<div class="box"><p>Hi</p><p class="html-run"><a class="cta">Go</a></p></div>',
      ['Go A'],
    ],
    [
      'paragraphs, and not the wrapper of a run of words',
      '.box p:last-child{padding:1rem}',
      '<div class="box"><p>Hi</p><a class="cta" href="/a">Go</a></div>',
      '<div class="box"><p>Hi</p><p class="html-run"><a class="cta">Go</a></p></div>',
      [],
    ],
    [
      'a menu, and not the list WordPress repeats its classes on',
      '.panel{padding:1rem}',
      '<nav class="panel"><ul><li><a href="/a">Go</a></li></ul></nav>',
      '<nav class="panel wp-block-navigation"><ul class="wp-block-navigation__container panel wp-block-navigation"><li class="wp-block-navigation-item"><a class="wp-block-navigation-item__content">Go</a></li></ul></nav>',
      ['Go NAV'],
    ],
    [
      'the items of a menu in the editor, where they are not list items',
      'nav li{padding:1rem}',
      '<nav><ul><li><a href="/a">Go</a></li></ul></nav>',
      '<nav class="wp-block-navigation"><div class="wp-block-navigation__container"><div class="wp-block-navigation-item"><a class="wp-block-navigation-item__content">Go</a></div></div></nav>',
      ['Go DIV'],
    ],
    [
      'a button in the editor, where it is not a link',
      'a.btn{padding:1rem;background:#111}',
      '<a class="btn" href="/a">Go</a>',
      '<div class="wp-block-button btn"><div class="wp-block-button__link">Go</div></div>',
      ['Go DIV'],
    ],
  ])('draws %s', (_, css, html, drawn, expected) => {
    const { document } = new JSDOM(drawn).window;
    const [written] = blockSelectors(css, page(html, css)).split('{');
    expect(
      [...document.querySelectorAll(written)].map((el) => `${el.textContent} ${el.tagName}`),
    ).toEqual(expected);
  });

  it('runs where there is no Node', async () => {
    const { outputFiles } = await build({
      entryPoints: [new URL('../core/index.ts', import.meta.url).pathname],
      bundle: true,
      platform: 'browser',
      format: 'iife',
      globalName: 'core',
      write: false,
    });
    const names = runInNewContext(
      `${outputFiles[0].text}; core.blocksFromHtml( '<h1>Hi</h1>', { css: 'h1{color:red}', ink: '#111', saveIcon: () => '' } ).map( ( b ) => b.name ).join()`,
      { URL, atob },
    );
    expect(names).toBe('core/heading');
  });
});
