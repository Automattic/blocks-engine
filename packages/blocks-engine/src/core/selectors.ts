import { classesOf, isElement, type Element } from './dom.js';

/** Pseudo-classes about an element's place among its siblings, which the block's wrapper has instead. */
export const PLACE =
  /:(?:not\(:(?:first|last)-child\)|(?:first|last|only)-child|nth-(?:last-)?child\([^()]*\))/gu;

/** A compound of only a tag and classes. */
const SIMPLE = /^(?=.)([a-z][\w-]*)?(\.[\w-]+)*$/iu;

/** A selector's compounds, with the combinator before each. */
export function compoundsOf(selector: string): { before: string; compound: string }[] {
  const parts: { before: string; compound: string }[] = [{ before: '', compound: '' }];
  let depth = 0;
  for (const [token] of selector
    .trim()
    .matchAll(/\\.|[([]|[)\]]|\s*[>+~]\s*|\s+|[^\\()[\]>+~\s]+/gu)) {
    if (/^[([]$/u.test(token)) depth += 1;
    if (/^[)\]]$/u.test(token)) depth -= 1;
    if (!depth && /^\s*[>+~]?\s*$/u.test(token)) {
      parts.push({ before: token.trim() ? ` ${token.trim()} ` : ' ', compound: '' });
    } else {
      parts[parts.length - 1].compound += token;
    }
  }
  return parts;
}

export const namesOf = (compound: string) =>
  [...compound.replace(/\([^)]*\)|\[[^\]]*\]/gu, '').matchAll(/\.([\w-]+)/gu)].map(
    ([, name]) => name,
  );
export const tagOf = (compound: string) => /^[a-z][\w-]*/iu.exec(compound)?.[0].toLowerCase();

/** Whether a selector of tags, classes and the space or `>` between them is for an element. */
export function matches(element: Element, selector: string): boolean {
  const parts = compoundsOf(selector);
  if (!parts.every(({ before, compound }) => /^( > | )?$/u.test(before) && SIMPLE.test(compound))) {
    return false;
  }
  const from = (node: Element, index: number): boolean => {
    const { before, compound } = parts[index];
    const tag = tagOf(compound);
    const own = classesOf(node);
    if ((tag && tag !== node.tagName) || !namesOf(compound).every((name) => own.includes(name))) {
      return false;
    }
    if (!index) return true;
    for (let up = node.parentNode; up && isElement(up); up = up.parentNode) {
      if (from(up, index - 1)) return true;
      if (before === ' > ') return false;
    }
    return false;
  };
  return from(element, parts.length - 1);
}
