import { parseFragment, serialize, serializeOuter, type DefaultTreeAdapterTypes } from 'parse5';
import postcss from 'postcss';

import { attr, classesOf, elementsOf, isElement, type Element, type Node } from './dom.js';
import { iconsAsFiles } from './icons.js';
import { matches } from './selectors.js';

/** A block as `wp.blocks.createBlock` takes it. */
export interface BlockSpec {
  name: string;
  attributes: Record<string, unknown>;
  innerBlocks: BlockSpec[];
}

/** A paragraph holding a run of inline markup the page had loose among blocks: it draws no box of its own. */
export const RUN = 'html-run';

/** Buttons, whose wrappers draw no box: each link stands where the page had it. */
export const BUTTONS = 'html-buttons';
/** A menu, and one whose links had no list around them. */
export const MENU = 'html-menu';
export const ROW = 'html-menu-row';

const GROUPS = new Set([
  'div',
  'section',
  'header',
  'footer',
  'main',
  'article',
  'aside',
  'nav',
  'address',
  'blockquote',
  'dl',
  'dt',
  'dd',
  'form',
  'fieldset',
  'hgroup',
  'menu',
  'search',
]);
const BLOCKS = new Set([
  ...GROUPS,
  'ul',
  'ol',
  'figure',
  'details',
  'p',
  'h1',
  'h2',
  'h3',
  'h4',
  'h5',
  'h6',
  'hr',
  'table',
  'pre',
]);

const blank = (node: Node) =>
  node.nodeName === '#text' && !(node as DefaultTreeAdapterTypes.TextNode).value.trim();
const hasText = (node: Node): boolean =>
  isElement(node) ? node.childNodes.some(hasText) : node.nodeName === '#text' && !blank(node);
const holdsBlocks = (element: Element): boolean =>
  elementsOf(element).some((child) => BLOCKS.has(child.tagName) || holdsBlocks(child));
/** Whether a list item holds more than words and further lists. */
const holdsCard = (item: Element): boolean =>
  elementsOf(item).some(
    (child) =>
      (BLOCKS.has(child.tagName) && !['ul', 'ol'].includes(child.tagName)) || holdsCard(child),
  );
const inline = (node: Node) =>
  !isElement(node) || (!BLOCKS.has(node.tagName) && !holdsBlocks(node));
/** An element's classes, with its role carried as one: blocks drop the attribute a stylesheet may read. */
const classOf = (element: Element) =>
  [attr(element, 'class') ?? '', attr(element, 'role') ? `has-role-${attr(element, 'role')}` : '']
    .join(' ')
    .trim() || undefined;
/** Rich text drops an element with no text in it, such as a bar of a menu icon: each holds a word joiner. */
const words = (html: string) =>
  html
    .replace(/\s+/gu, ' ')
    .replace(
      /<(span|i|b|em)\b((?:(?! class=)[^>])*)(?: class="([^"]*)")?([^>]*)>\s*<\/\1>/gu,
      (_, tag, before, names = '', after) =>
        `<${tag}${before} class="${`${names} html-mark`.trim()}"${after}>\u2060</${tag}>`,
    )
    .trim();
/** What a summary holds, with its classes and, for one of only icons, its label: the block keeps neither attribute. */
function summaryOf(summary: Element): string {
  const names = classOf(summary);
  const label = attr(summary, 'aria-label')?.replace(/&/gu, '&amp;').replace(/</gu, '&lt;');
  const content = words(serialize(summary));
  return (
    (names ? `<span class="${names}">${content}</span>` : content) +
    (label && !hasText(summary) ? `<b class="screen-reader-text">${label}</b>` : '')
  );
}
const empty = (element: Element) =>
  !['img', 'input', 'textarea', 'select', 'iframe', 'video'].includes(element.tagName) &&
  element.childNodes.every(blank);

/** The nodes with nothing in them that runs: no scripts, event handlers or script addresses. */
function withoutScripts(nodes: Node[]): Node[] {
  const kept = nodes.filter((node) => !isElement(node) || node.tagName !== 'script');
  for (const element of kept.filter(isElement)) {
    element.attrs = element.attrs.filter(
      ({ name, value }) =>
        !/^on/iu.test(name) && !/^javascript:/iu.test(value.replace(/[\s\p{Cc}]/gu, '')),
    );
    element.childNodes = withoutScripts(element.childNodes) as typeof element.childNodes;
  }
  return kept;
}

/** The class WordPress knows an image of the media library by. */
const MEDIA_CLASS = /\bwp-image-(\d+)\b/u;

/** The images of the media library marked as its own. */
function markMedia(nodes: Node[], media: ReadonlyMap<string, number>): Node[] {
  for (const element of nodes.filter(isElement)) {
    const id = element.tagName === 'img' && media.get(attr(element, 'src') ?? '');
    if (id) {
      element.attrs = [
        ...element.attrs.filter(({ name }) => name !== 'class'),
        {
          name: 'class',
          value: [attr(element, 'class'), `wp-image-${id}`].filter(Boolean).join(' '),
        },
      ];
    }
    markMedia(element.childNodes, media);
  }
  return nodes;
}

const group = (element: Element, tagName: string, innerBlocks: BlockSpec[]): BlockSpec => ({
  name: 'core/group',
  attributes: {
    ...(tagName === 'div' ? {} : { tagName }),
    className: classOf(element),
    ...(attr(element, 'aria-label') && { ariaLabel: attr(element, 'aria-label') }),
    ...(attr(element, 'id') && { anchor: attr(element, 'id') }),
    layout: { type: 'default' },
  },
  innerBlocks,
});

const isPosts = (node: Node | null) =>
  !!node && isElement(node) && attr(node, 'data-posts') !== undefined;

/** A list of the site's own posts, marked up as `data-posts="<type>:<count>"`: a query loop. */
function queryOf(element: Element, css: postcss.Root): BlockSpec | undefined {
  const [, postType, perPage] = /^([\w-]+):(\d+)$/u.exec(attr(element, 'data-posts') ?? '') ?? [];
  return postType
    ? {
        name: 'core/query',
        attributes: {
          className: classOf(element),
          query: {
            postType,
            perPage: Number(perPage),
            pages: 0,
            offset: 0,
            order: 'desc',
            orderBy: 'date',
            inherit: false,
          },
        },
        innerBlocks: blocksOf(element.childNodes, css),
      }
    : undefined;
}

/** What a post shows in such a list, marked up as `data-post="<field>"`. */
function postFieldOf(element: Element): BlockSpec | undefined {
  const field = (name: string, attributes = {}) => ({
    name,
    attributes: { className: classOf(element), ...attributes },
    innerBlocks: [],
  });
  switch (attr(element, 'data-post')) {
    case 'title':
      return field('core/post-title', {
        isLink: true,
        level: Number(/^h([1-6])$/u.exec(element.tagName)?.[1] ?? 3),
      });
    case 'date':
      return field('core/post-date', {
        metadata: {
          bindings: { datetime: { source: 'core/post-data', args: { field: 'date' } } },
        },
      });
    case 'excerpt':
      return field('core/post-excerpt');
    case 'image':
      return field('core/post-featured-image');
  }
}

/** The attributes a link may have and still be a block of its own: a block drops any other. */
const onlyHas = (element: Element, names: string[]) =>
  element.attrs.every(({ name }) => names.includes(name));
const LINK_ATTRIBUTES = ['class', 'href', 'target', 'rel'];

/** What the stylesheet declares for an element at any width. */
function drawn(
  element: Element,
  css: postcss.Root,
  counts = (_selector: string) => true,
): postcss.Declaration[] {
  const found: postcss.Declaration[] = [];
  css.walkRules((rule) => {
    if (
      rule.parent?.type !== 'atrule' &&
      rule.selectors.some((selector) => counts(selector) && matches(element, selector))
    ) {
      rule.walkDecls((declaration) => void found.push(declaration));
    }
  });
  return found;
}

/**
 * Whether the stylesheet puts an element on lines of its own, at some width at least. Where it is
 * inline instead, space at its end still counts; in an `inline-block` it would be lost.
 */
function ownLine(element: Element, css: postcss.Root): boolean {
  const displays: string[] = [];
  css.walkRules((rule) => {
    if (rule.selectors.some((selector) => matches(element, selector))) {
      rule.walkDecls('display', ({ value }) => void displays.push(value));
    }
  });
  return (
    displays.some((value) => value !== 'inline') &&
    displays.every((value) => /^(block|flex|grid|inline)$/u.test(value))
  );
}

/**
 * Moves the space after a phrase on a line of its own to the end of that line. It draws nothing in
 * either place, but the editor keeps space as typed and would give it an empty line.
 */
function spaceInLines(nodes: Node[], css: postcss.Root): Node[] {
  for (const [index, node] of nodes.entries()) {
    if (!isElement(node)) continue;
    spaceInLines(node.childNodes, css);
    const next = nodes[index + 1];
    const space = next && 'value' in next && /^\s+/u.exec(next.value)?.[0];
    if (space && node.tagName !== 'a' && inline(node) && hasText(node) && ownLine(node, css)) {
      next.value = next.value.slice(space.length);
      const { childNodes } = parseFragment(' ');
      node.childNodes.push(...childNodes);
    }
  }
  return nodes;
}

/** Whether the page's stylesheet draws a link as a button: padding, and a ground, border or shadow. */
function isButton(element: Element, css: postcss.Root): boolean {
  if (
    element.tagName !== 'a' ||
    !attr(element, 'href') ||
    !onlyHas(element, LINK_ATTRIBUTES) ||
    !element.childNodes.every(inline)
  ) {
    return false;
  }
  const named = (selector: string) => /\.[\w-]+$/u.test(selector);
  const declares = (property: RegExp) =>
    drawn(element, css, named).some(
      ({ prop, value }) => property.test(prop) && !/^(0|none|transparent)$/u.test(value),
    );
  return (
    declares(/^padding(-|$)/u) && declares(/^(background(-color|-image)?|border|box-shadow)$/u)
  );
}

/** Whether space between an element's children draws nothing, as in a flex row or a grid. */
const spaceless = (element: Element, css: postcss.Root) =>
  drawn(element, css).some(
    ({ prop, value }) => prop === 'display' && /^(inline-)?(flex|grid)$/u.test(value),
  );

/**
 * Whether a link stands in a line with words or links next to it, with space between them or
 * without. WordPress puts space between buttons and what is next to them, and none between the
 * links of a menu.
 */
function inLine(
  element: Element,
  css: postcss.Root,
  { withSpace }: { withSpace: boolean },
): boolean {
  const parent = element.parentNode;
  if (!parent || !isElement(parent) || spaceless(parent, css)) return false;
  const at = parent.childNodes.indexOf(element);
  const text = (node?: Node) => (node && 'value' in node ? node.value : '');
  const meets = (nodes: Node[], space: RegExp) => {
    const next = nodes.find((node) => !blank(node));
    return !!next && inline(next) && space.test(text(nodes[0])) === withSpace;
  };
  return (
    meets(parent.childNodes.slice(0, at).reverse(), /\s$/u) ||
    meets(parent.childNodes.slice(at + 1), /^\s/u)
  );
}

const buttonOf = (element: Element): BlockSpec => ({
  name: 'core/button',
  attributes: {
    className: classOf(element),
    url: attr(element, 'href'),
    text: words(serialize(element)),
    ...(attr(element, 'target') && { linkTarget: attr(element, 'target') }),
    ...(attr(element, 'rel') && { rel: attr(element, 'rel') }),
  },
  innerBlocks: [],
});

/**
 * A menu: a `nav` of only links, in a row of their own or in one list. One whose list or items have
 * classes stays as it was written, as the block has nowhere to keep them.
 */
function navigationOf(element: Element, css: postcss.Root): BlockSpec | undefined {
  if (element.tagName !== 'nav' || !onlyHas(element, ['class', 'aria-label'])) {
    return undefined;
  }
  const solid = (parent: Element) => parent.childNodes.filter((node) => !blank(node));
  const list = solid(element)[0];
  const listed =
    solid(element).length === 1 &&
    isElement(list) &&
    ['ul', 'ol'].includes(list.tagName) &&
    !list.attrs.length;
  const links = listed
    ? solid(list).map((item) =>
        isElement(item) && !item.attrs.length && solid(item).length === 1 ? solid(item)[0] : item,
      )
    : solid(element);
  const plain = (node: Node): node is Element =>
    isElement(node) &&
    node.tagName === 'a' &&
    !!attr(node, 'href') &&
    hasText(node) &&
    onlyHas(node, LINK_ATTRIBUTES) &&
    [undefined, '_blank'].includes(attr(node, 'target')) &&
    node.childNodes.every(inline);
  if (
    !links.length ||
    !links.every(plain) ||
    (!listed && links.some((link) => inLine(link, css, { withSpace: true })))
  ) {
    return undefined;
  }
  return {
    name: 'core/navigation',
    attributes: {
      className: [classOf(element), listed ? MENU : `${MENU} ${ROW}`].filter(Boolean).join(' '),
      ...(attr(element, 'aria-label') && { ariaLabel: attr(element, 'aria-label') }),
      overlayMenu: 'never',
    },
    innerBlocks: links.map((link) => ({
      name: 'core/navigation-link',
      attributes: {
        className: classOf(link),
        label: words(serialize(link)),
        url: attr(link, 'href'),
        kind: 'custom',
        ...(attr(link, 'target') && { opensInNewTab: true }),
        ...(attr(link, 'rel') && { rel: attr(link, 'rel') }),
      },
      innerBlocks: [],
    })),
  };
}

/** The blocks markup is made of: groups, lists, images, details, headings, paragraphs and runs of words, each keeping its classes. */
function blocksOf(nodes: Node[], css: postcss.Root): BlockSpec[] {
  const blocks: BlockSpec[] = [];
  let run: Node[] = [];
  let buttons: BlockSpec[] = [];
  const flushButtons = () => {
    if (buttons.length) {
      blocks.push({
        name: 'core/buttons',
        attributes: { className: BUTTONS },
        innerBlocks: buttons,
      });
    }
    buttons = [];
  };
  const flushRun = () => {
    if (run.some((node) => !blank(node))) {
      blocks.push({
        name: 'core/paragraph',
        attributes: {
          className: RUN,
          content: words(run.map((node) => serializeOuter(node)).join('')),
        },
        innerBlocks: [],
      });
    }
    run = [];
  };
  const flush = () => {
    flushButtons();
    flushRun();
  };
  for (const node of nodes) {
    if (node.nodeName === '#comment') {
      continue;
    }
    const live = isElement(node) && (queryOf(node, css) ?? postFieldOf(node));
    if (live) {
      flush();
      blocks.push(live);
      continue;
    }
    if (isElement(node) && empty(node) && !['hr', 'br'].includes(node.tagName)) {
      flush();
      blocks.push(group(node, GROUPS.has(node.tagName) ? node.tagName : 'div', []));
      continue;
    }
    if (isElement(node) && isButton(node, css) && !inLine(node, css, { withSpace: false })) {
      flushRun();
      buttons.push(buttonOf(node));
      continue;
    }
    if (inline(node)) {
      if (!blank(node)) {
        flushButtons();
      }
      run.push(node);
      continue;
    }
    flush();
    const element = node as Element;
    const tag = element.tagName;
    const children = elementsOf(element);
    const menu = navigationOf(element, css);
    if (menu) {
      blocks.push(menu);
    } else if (GROUPS.has(tag)) {
      blocks.push(group(element, tag, blocksOf(element.childNodes, css)));
    } else if (!BLOCKS.has(tag)) {
      // An inline element around blocks (a card that is one link) can't stay inline: its box is kept as a group.
      blocks.push(group(element, 'div', blocksOf(element.childNodes, css)));
    } else if (tag === 'ul' && isPosts(element.parentNode)) {
      blocks.push({
        name: 'core/post-template',
        attributes: { className: classOf(element) },
        innerBlocks: blocksOf(children[0]?.childNodes ?? [], css),
      });
    } else if ((tag === 'ul' || tag === 'ol') && children.some(holdsCard)) {
      // A list item's words are one field. What more it holds stays apart, in groups of the same tags.
      blocks.push(
        group(
          element,
          tag,
          children.map((item) => group(item, 'li', blocksOf(item.childNodes, css))),
        ),
      );
    } else if (tag === 'ul' || tag === 'ol') {
      blocks.push({
        name: 'core/list',
        attributes: { ordered: tag === 'ol', className: classOf(element) },
        innerBlocks: children.map((item) => ({
          name: 'core/list-item',
          attributes: { className: classOf(item), content: words(serialize(item)) },
          innerBlocks: [],
        })),
      });
    } else if (tag === 'figure' && children[0]?.tagName === 'img' && children.length <= 2) {
      const [img, caption] = children;
      if (caption && caption.tagName !== 'figcaption') {
        blocks.push(group(element, 'div', blocksOf(element.childNodes, css)));
        continue;
      }
      const id = MEDIA_CLASS.exec(attr(img, 'class') ?? '')?.[1];
      blocks.push({
        name: 'core/image',
        attributes: {
          ...(id && { id: Number(id), sizeSlug: 'full' }),
          url: attr(img, 'src'),
          alt: attr(img, 'alt') ?? '',
          className: classOf(element),
          ...(caption && { caption: words(serialize(caption)) }),
        },
        innerBlocks: [],
      });
    } else if (tag === 'figure') {
      blocks.push(group(element, 'div', blocksOf(element.childNodes, css)));
    } else if (tag === 'details') {
      const summary = children.find((child) => child.tagName === 'summary');
      blocks.push({
        name: 'core/details',
        attributes: {
          className: classOf(element),
          summary: summary ? summaryOf(summary) : '',
          showContent: attr(element, 'open') !== undefined,
        },
        innerBlocks: blocksOf(
          element.childNodes.filter((child) => child !== summary),
          css,
        ),
      });
    } else if (tag === 'hr') {
      blocks.push({
        name: 'core/separator',
        attributes: { className: classOf(element) },
        innerBlocks: [],
      });
    } else if (tag === 'pre') {
      blocks.push({
        name: 'core/preformatted',
        attributes: { className: classOf(element), content: serialize(element) },
        innerBlocks: [],
      });
    } else if (tag === 'table') {
      const rows = (within: Element) =>
        elementsOf(within)
          .flatMap((child) =>
            child.tagName === 'tr'
              ? [child]
              : child.tagName.startsWith('t')
              ? elementsOf(child)
              : [],
          )
          .filter((row) => row.tagName === 'tr')
          .map((row) => ({
            cells: elementsOf(row).map((cell) => ({
              content: words(serialize(cell)),
              tag: cell.tagName,
            })),
          }));
      const head = children.find((child) => child.tagName === 'thead');
      blocks.push({
        name: 'core/table',
        attributes: {
          className: classOf(element),
          head: head ? rows(head) : [],
          body: rows({
            ...element,
            childNodes: element.childNodes.filter((child) => child !== head),
          } as Element),
        },
        innerBlocks: [],
      });
    } else {
      const heading = /^h[1-6]$/u.test(tag);
      blocks.push({
        name: heading ? 'core/heading' : 'core/paragraph',
        attributes: {
          ...(heading ? { level: Number(tag.slice(1)) } : {}),
          className: classOf(element),
          content: words(serialize(element)),
        },
        innerBlocks: [],
      });
    }
  }
  flush();
  return blocks;
}

/**
 * The blocks a page's markup is made of, every element keeping its classes so its stylesheet still
 * draws it. Inline SVGs become files (`saveIcon` returns each one's address), painted as they were.
 */
export function blocksFromHtml(
  html: string,
  options: {
    css: string;
    ink: string;
    saveIcon: (svg: string) => string;
    /** The ids of the page's images in the media library, by their address. */
    media?: ReadonlyMap<string, number>;
  },
): BlockSpec[] {
  const css = postcss.parse(options.css);
  return blocksOf(
    spaceInLines(
      iconsAsFiles(
        markMedia(withoutScripts(parseFragment(html).childNodes), options.media ?? new Map()),
        options.css,
        options.ink,
        options.saveIcon,
      ),
      css,
    ),
    css,
  );
}
