import { parseFragment, serialize } from 'parse5';
import postcss from 'postcss';

import { attr, classesOf, elementsOf, isElement, type Element, type Node } from './dom.js';

function customProperties(root: postcss.Root) {
  const properties = new Map<string, string>();
  root.walkDecls(/^--/u, (decl) => {
    if (!properties.has(decl.prop)) {
      properties.set(decl.prop, decl.value);
    }
  });
  const resolve = (value: string, depth = 0): string =>
    depth > 8
      ? value
      : value.replace(/var\((--[\w-]+)(?:,\s*([^)]+))?\)/gu, (_, name: string, other?: string) =>
          resolve(properties.get(name) ?? other ?? '', depth + 1),
        );
  return resolve;
}

/**
 * The colour an icon's currentColor takes: the nearest `color` the stylesheet gives the icon or an
 * element around it by one of its classes, its custom properties followed, or the page's ink.
 */
function colourOf(icon: Element, root: postcss.Root, fallback: string) {
  const resolve = customProperties(root);
  for (
    let element: Node | null = icon;
    element && isElement(element);
    element = element.parentNode as Node | null
  ) {
    for (const name of (attr(element, 'class') ?? '').split(/\s+/u).filter(Boolean)) {
      let found: string | undefined;
      root.walkRules((rule) => {
        if (found || rule.parent?.type === 'atrule') {
          return;
        }
        const named = new RegExp(`\\.${name.replace(/[^\w-]/gu, '')}$`, 'u');
        if (!rule.selectors.some((selector) => named.test(selector.trim()))) {
          return;
        }
        rule.walkDecls('color', (decl) => {
          found = resolve(decl.value);
        });
      });
      if (found && !/currentcolor|inherit/iu.test(found)) {
        return found;
      }
    }
  }
  return fallback;
}

const PAINT =
  /^(fill|fill-opacity|fill-rule|stroke|stroke-width|stroke-linecap|stroke-linejoin|stroke-dasharray|stroke-dashoffset|stroke-opacity|stop-color|stop-opacity|opacity|paint-order|vector-effect)$/u;
/**
 * The paint the stylesheet gives an icon and its shapes, written on them: a picture of its own
 * takes none from the page. A rule counts where its last part names the shape (by tag and classes)
 * and every other class it names is on an element around it.
 */
function paintInline(icon: Element, root: postcss.Root, colour: string) {
  const resolveProperty = customProperties(root);
  const resolve = (value: string) => resolveProperty(value).replace(/currentcolor/giu, colour);
  const shapes: Element[] = [];
  const walk = (element: Element) => {
    shapes.push(element);
    elementsOf(element).forEach(walk);
  };
  walk(icon);
  const around = (element: Element) => {
    const names = new Set<string>();
    for (let up: Node | null = element; up && isElement(up); up = up.parentNode as Node | null) {
      classesOf(up).forEach((name) => names.add(name));
    }
    return names;
  };
  root.walkRules((rule) => {
    if (rule.parent?.type === 'atrule') {
      return;
    }
    const paint = rule.nodes.filter(
      (node): node is postcss.Declaration => node.type === 'decl' && PAINT.test(node.prop),
    );
    if (!paint.length) {
      return;
    }
    for (const selector of rule.selectors) {
      if (/[:[]/u.test(selector)) {
        continue;
      }
      const parts = selector.trim().split(/\s*[\s>+~]\s*/u);
      const last = /^([a-z]+)?((?:\.[\w-]+)*)$/iu.exec(parts[parts.length - 1] ?? '');
      if (!last) {
        continue;
      }
      const tag = last[1]?.toLowerCase();
      const own = last[2].split('.').filter(Boolean);
      const others =
        parts
          .slice(0, -1)
          .join(' ')
          .match(/\.[\w-]+/gu)
          ?.map((name) => name.slice(1)) ?? [];
      for (const shape of shapes) {
        if (
          (tag && shape.tagName !== tag) ||
          !own.every((name) => classesOf(shape).includes(name)) ||
          (!tag && !own.length)
        ) {
          continue;
        }
        const names = around(shape.parentNode as Element);
        if (!own.length && !others.some((name) => names.has(name))) {
          continue;
        }
        const style = [
          attr(shape, 'style') ?? '',
          ...paint.map((decl) => `${decl.prop}: ${resolve(decl.value)}`),
        ]
          .filter(Boolean)
          .join('; ');
        shape.attrs = [
          ...shape.attrs.filter((each) => each.name !== 'style'),
          { name: 'style', value: style },
        ];
      }
    }
  });
}

/** Whether an icon is drawn in the text's colour alone, so a mask can keep it following that colour. */
const drawnInInk = (svg: string) =>
  [...svg.matchAll(/(?:fill|stroke|stop-color)(?:="|:\s*)([^";]+)/gu)].every(([, paint]) =>
    /^(none|transparent|currentcolor)$/iu.test(paint.trim()),
  ) && /currentcolor/iu.test(svg);

/**
 * Each inline SVG as a file of its own and an image in its place: a mask over the text's colour
 * where it is drawn in that alone, or else drawn in the colour it took on the page.
 */
export function iconsAsFiles(
  nodes: Node[],
  css: string,
  fallback: string,
  save: (svg: string) => string,
) {
  const root = postcss.parse(css);
  const visit = (node: Node) => {
    if (!('childNodes' in node)) {
      return;
    }
    node.childNodes.forEach((child, index) => {
      if (isElement(child) && child.tagName === 'svg') {
        const colour = colourOf(child, root, fallback);
        paintInline(child, root, colour);
        const kept = child.attrs.filter(
          (each) => !['class', 'aria-hidden', 'focusable', 'role'].includes(each.name),
        );
        const drawn = `<svg xmlns="http://www.w3.org/2000/svg"${kept
          .map((each) => ` ${each.name}="${each.value}"`)
          .join('')}>${serialize(child)}</svg>\n`;
        const ink = drawnInInk(drawn);
        const src = save(drawn.replace(/currentColor/gu, colour));
        const img = parseFragment(
          `<img class="${attr(child, 'class') ?? ''} is-icon${ink ? ' is-ink' : ''}"${
            ink ? ` style="mask:url(${src}) center/contain no-repeat"` : ''
          } src="${src}" alt="">`,
        ).childNodes[0] as Element;
        img.parentNode = node as Element;
        node.childNodes[index] = img;
      } else {
        visit(child);
      }
    });
  };
  const holder = parseFragment('');
  holder.childNodes = nodes as typeof holder.childNodes;
  nodes.forEach((node) => {
    (node as Element).parentNode = holder as never;
  });
  visit(holder as unknown as Node);
  return holder.childNodes as Node[];
}
