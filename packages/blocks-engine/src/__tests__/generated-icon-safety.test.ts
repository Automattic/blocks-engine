import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';

type EditorWindow = Window & { wp: object; eval: (script: string) => void };
const { JSDOM } = createRequire(import.meta.url)('jsdom') as {
  JSDOM: new (html: string, options: { runScripts: string }) => { window: EditorWindow };
};
const phpRoot = fileURLToPath(new URL('../../../../php-transformer/', import.meta.url));

const icons = [
  ['linked artwork', '<svg xmlns:xlink="http://www.w3.org/1999/xlink"><a xlink:href="/details"><path d="M0 0"/></a></svg>', false],
  ['encoded linked artwork', '<svg xmlns:xlink="http://www.w3.org/1999/xlink"><a xlink:href="F&#9;TP&#58;//example.test/details"><path d="M0 0"/></a></svg>', false],
  ['animated target', '<svg><set attributeName="href" to="#details"/><path d="M0 0"/></svg>', false],
  ['external paint', '<svg><path fill="url(https://example.test/paint.svg#paint)" d="M0 0"/></svg>', false],
  ['local paint', '<svg><path fill="url(#paint)" d="M0 0"/></svg>', true],
] as const;

describe.each(['CopyToClipboard', 'ThemeToggle'])('%s generated editor icons', (generator) => {
  it.each(icons)('applies the passive SVG policy to %s in edit and save', (_label, icon, allowed) => {
    const script = execFileSync('php', ['-r', `require 'vendor/autoload.php'; echo (new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\Generators\\${generator}BlockGenerator())->definition('custom')['assets']['index.js'];`], { cwd: phpRoot, encoding: 'utf8' });
    const dom = new JSDOM('', { runScripts: 'outside-only' });
    try {
      type Render = (props: { attributes: object }) => unknown;
      let settings!: { edit: Render; save: Render };
      const RichText = { Content: 'RichText.Content' };
      dom.window.wp = {
        blocks: { registerBlockType: (_name: string, block: typeof settings) => { settings = block; } },
        blockEditor: { RichText, InspectorControls: 'InspectorControls', useBlockProps: (props: object) => props },
        components: {},
        element: { createElement: (type: unknown, props: unknown, ...children: unknown[]) => ({ type, props, children }), RawHTML: 'RawHTML' },
      };
      dom.window.eval(script);
      const variants = generator === 'CopyToClipboard'
        ? [{ iconHtml: icon }]
        : [{ lightIcon: icon }, { defaultTheme: 'light', darkIcon: icon }, { selectionButtons: [{ mode: 'light', icon }] }];
      for (const attributes of variants) {
        for (const render of [settings.edit, settings.save]) {
          expect(JSON.stringify(render({ attributes })).includes('<svg')).toBe(allowed);
        }
      }
    } finally {
      dom.window.close();
    }
  });
});
