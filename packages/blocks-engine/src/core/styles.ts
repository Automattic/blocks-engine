import postcss from 'postcss';

import { BUTTONS, MENU, ROW, RUN, type BlockSpec } from './blocks.js';
import { PLACE, compoundsOf, namesOf, tagOf } from './selectors.js';

const BUTTON = '.wp-block-button__link';
const LINK = '.wp-block-navigation-item__content';
const ITEM = '.wp-block-navigation-item';
const LIST = '.wp-block-navigation__container';

/** The rules the blocks made here need to draw as the elements they replace. It goes before the page's own. */
export function adapterCss(scope = 'body'): string {
  return `${scope} .${RUN} { display: contents; }
${scope} .html-mark { line-height: 0; }
${scope} .is-ink { background-color: currentColor; object-position: -9999px 0; }
${scope} .${BUTTONS}, ${scope} .${BUTTONS} > .wp-block-button { display: contents !important; }
${scope} .${BUTTONS} ${BUTTON} { display: inline; width: auto; height: auto; padding: 0; border: 0; border-radius: 0; background: none; color: inherit; font: inherit; letter-spacing: inherit; text-align: inherit; text-decoration: underline; text-transform: inherit; overflow-wrap: inherit; word-break: normal; }
${scope} nav.${MENU} { display: block; flex-wrap: nowrap; align-items: normal; justify-content: normal; gap: normal; font: inherit; }
${scope} .${MENU} > ${LIST} { display: block; flex-wrap: nowrap; align-items: normal; justify-content: normal; gap: normal; margin: 1em 0; padding-left: 40px; list-style: disc; }
${scope} .${MENU} ${ITEM} { display: list-item; background: none; list-style: inherit; }
${scope} .${MENU} ${LINK} { display: inline; text-decoration: underline; }
${scope} .${MENU} .wp-block-navigation-item__label { overflow-wrap: inherit; }
${scope} .${ROW} > ${LIST}, ${scope} .${ROW} > ${LIST} > ${ITEM} { display: contents !important; }
${scope} .${ROW} ${ITEM} > .block-editor-block-list__layout:empty { display: none; }
`;
}

/** The classes blocks of a kind carry, at any depth. */
function classNames(blocks: BlockSpec[], name: string, found = new Set<string>()): Set<string> {
  for (const block of blocks) {
    if (block.name === name) {
      String(block.attributes.className ?? '')
        .split(/\s+/u)
        .filter(Boolean)
        .forEach((each) => found.add(each));
    }
    classNames(block.innerBlocks, name, found);
  }
  return found;
}

/**
 * The editor draws a menu's list and items, and a button's link, each as a `div`. The `div` counts
 * as the tag it stands for, so the page's rules keep their order.
 */
const inEditor = (selector: string): string =>
  compoundsOf(selector)
    .map(({ before, compound }) => {
      const tag = tagOf(compound) ?? '';
      const drawn = { ul: LIST, ol: LIST, li: ITEM, a: compound.includes(BUTTON) && BUTTON }[tag];
      return (
        before +
        (drawn ? `:is(${tag}, div:where(${drawn}))${compound.slice(tag.length)}` : compound)
      );
    })
    .join('');

const has = (blocks: BlockSpec[], name: string): boolean =>
  blocks.some((block) => block.name === name || has(block.innerBlocks, name));

/** The tags and classes of the elements in the page's runs of words. */
function inRuns(blocks: BlockSpec[], found = new Set<string>()): Set<string> {
  for (const { attributes, innerBlocks } of blocks) {
    if (attributes.className === RUN) {
      for (const [, tag, rest] of String(attributes.content).matchAll(/<([a-z][\w-]*)([^>]*)>/gu)) {
        found.add(tag);
        const names = /\sclass="([^"]*)"/u.exec(rest)?.[1] ?? '';
        names.split(/\s+/u).forEach((name) => found.add(`.${name}`));
      }
    }
    inRuns(innerBlocks, found);
  }
  return found;
}

/**
 * A run of words sits in a paragraph the page did not have: rules for paragraphs are not for it, and
 * the elements in it are still children of what is around it.
 */
function runRewriter(blocks: BlockSpec[]): (selector: string) => string[] {
  const held = inRuns(blocks);
  const inside = (compound: string) => {
    const tag = tagOf(compound);
    return (
      (!tag || held.has(tag)) &&
      (tag || compound.startsWith('*') || namesOf(compound).length > 0) &&
      namesOf(compound).every((name) => held.has(`.${name}`))
    );
  };
  return (selector) => {
    const parts = compoundsOf(selector).map(({ before, compound }) => ({
      before,
      compound:
        tagOf(compound) === 'p' && !namesOf(compound).length
          ? `p:where(:not(.${RUN}))${compound.slice(1)}`
          : compound,
    }));
    const write = (through = -1) =>
      parts
        .map(({ before, compound }, index) =>
          index === through ? ` > :where(.${RUN}) > ${compound}` : before + compound,
        )
        .join('');
    return [
      write(),
      ...parts.flatMap(({ before, compound }, index) =>
        before === ' > ' && inside(compound) ? [write(index)] : [],
      ),
    ];
  };
}

/**
 * A rule's selectors for the buttons and menus in the page. Both blocks put a link's classes on a
 * wrapper around it, so a selector for the link is written again to go through the wrapper.
 *
 * WordPress styles both with more specific selectors than a page would. Every selector written again
 * gains the same three classes, so the page's rules win over those and keep their own order.
 */
function selectorRewriter(blocks: BlockSpec[]): (selector: string) => string[] {
  const kinds = [
    {
      links: classNames(blocks, 'core/button'),
      used: has(blocks, 'core/button'),
      wrapper: '.wp-block-button',
      link: BUTTON,
    },
    {
      links: classNames(blocks, 'core/navigation-link'),
      used: has(blocks, 'core/navigation'),
      wrapper: ITEM,
      link: LINK,
    },
  ].filter(({ used }) => used);
  const menus = classNames(blocks, 'core/navigation');
  const hasMenu = has(blocks, 'core/navigation');
  const names = (compound: string, set: Set<string>) =>
    namesOf(compound).some((name) => set.has(name));
  const add = (compound: string, more: string, before: RegExp) => {
    const at = compound.search(before);
    return at < 0 ? compound + more : compound.slice(0, at) + more + compound.slice(at);
  };

  /** Through the wrapper: classes and place are the wrapper's; states and pseudo-elements the link's. */
  const through = (compound: string, wrapper: string, link: string) => {
    const tag = tagOf(compound) ?? '';
    const own = namesOf(compound);
    const place = (compound.match(PLACE) ?? []).join('');
    const rest = own.reduce(
      (left, name) => left.replace(new RegExp(`\\.${name}(?![\\w-])`, 'u'), ''),
      compound.slice(compound.startsWith('*') ? 1 : tag.length).replace(PLACE, ''),
    );
    return `:where(${wrapper})${own
      .map((name) => `.${name}`)
      .join('')}${place} > ${tag}${link}${rest}`;
  };

  return (selector) => {
    const parts = compoundsOf(selector);
    // The selector as written, kept off the wrappers that carry its classes.
    const written = parts
      .map(({ before, compound }) => {
        const bare = !namesOf(compound).length;
        const off = [
          ...kinds.flatMap(({ links, wrapper, link }) => [
            names(compound, links) && wrapper,
            tagOf(compound) === 'a' && compound.match(PLACE) && link,
          ]),
          names(compound, menus) && LIST,
          hasMenu && bare && ['ul', 'ol', 'li'].includes(tagOf(compound) ?? '') && `.${ROW} *`,
        ].filter(Boolean);
        return (
          before + (off.length ? add(compound, `:where(:not(${off.join(', ')}))`, /::/u) : compound)
        );
      })
      .join('');

    const last = parts[parts.length - 1];
    const variants = kinds.flatMap(({ links, wrapper, link }) => {
      let changed = false;
      const text = parts
        .map(({ before, compound }, index) => {
          const bare = !namesOf(compound).length;
          const any = compound.startsWith('*') && index === parts.length - 1;
          if (!names(compound, links) && !(bare && (tagOf(compound) === 'a' || any))) {
            return before + compound;
          }
          changed = true;
          const next = parts[index + 1]?.before;
          const beside = /[+~]/u.test(before);
          const inItem = link === LINK && tagOf(parts[index - 1]?.compound ?? '') === 'li';
          // Next to another link, it is the wrappers that are next to each other.
          if (next && /[+~]/u.test(next)) {
            return `${before === ' > ' ? ' ' : before}:where(${wrapper})${
              bare ? '' : compound.slice(tagOf(compound)?.length ?? 0)
            }`;
          }
          const to = next ? `:where(${link})` : link.repeat(3);
          if (bare && !beside && !compound.match(PLACE)) {
            const tag = compound.startsWith('*') ? '' : 'a';
            const inside = before === ' > ' && !inItem ? ' ' : before;
            return inside + tag + to + compound.slice(1);
          }
          const inside = inItem && !beside ? '' : before === ' > ' ? ' ' : before;
          return inside + through(compound, wrapper, to);
        })
        .join('');
      return changed ? [text] : [];
    });

    if (hasMenu) {
      const bare = !namesOf(last.compound).length;
      const tag = tagOf(last.compound) ?? '';
      const own =
        last.compound === '*'
          ? `:is(.wp-block-navigation, ${LIST}, ${ITEM})`.repeat(3)
          : names(last.compound, menus) || (bare && tag === 'nav')
          ? // WordPress repeats the menu's classes on the list inside it.
            `${'.wp-block-navigation'.repeat(3)}:where(:not(${LIST}))`
          : bare && ['ul', 'ol'].includes(tag)
          ? `${LIST.repeat(3)}:where(:not(.${ROW} *))`
          : bare && tag === 'li'
          ? `${ITEM.repeat(3)}:where(:not(.${ROW} *))`
          : undefined;
      if (own) {
        variants.push(
          parts
            .map(({ before, compound }, index) =>
              index === parts.length - 1
                ? before + add(compound === '*' ? '' : compound, own, /:/u)
                : before + compound,
            )
            .join(''),
        );
      }
    }
    return [written, ...variants.map(inEditor)];
  };
}

/**
 * A page's stylesheet, with its selectors widened to what the blocks made of the page carry: a
 * `role` attribute's class, a class that no longer comes first, the image an inline SVG becomes,
 * and the wrappers of buttons and menu links. `blocks` are all the blocks the stylesheet draws.
 */
export function blockSelectors(css: string, blocks: BlockSpec[]): string {
  const root = postcss.parse(css);
  const rewrite = selectorRewriter(blocks);
  const throughRuns = runRewriter(blocks);
  root.walkRules((rule) => {
    if (
      rule.parent?.type === 'atrule' &&
      /keyframes$/u.test((rule.parent as postcss.AtRule).name)
    ) {
      return;
    }
    rule.selector = rule.selectors
      .flatMap(rewrite)
      .flatMap(throughRuns)
      .join(', ')
      .replace(/\[role="([\w-]+)"\]/gu, ':is([role="$1"], .has-role-$1)')
      .replace(/\[class\^=(["'])([\w-]+)\1\]/gu, ':is([class^="$2"], [class*=" $2"])')
      .replace(/(?<![\w.#-])svg(?![\w-])/gu, ':is(svg, :where(.is-icon))');
  });
  return root.toString();
}
