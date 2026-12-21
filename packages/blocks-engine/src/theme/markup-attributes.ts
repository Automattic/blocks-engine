import { parseFragment, type DefaultTreeAdapterTypes as Tree } from 'parse5';
import { escapeHtml, escapeHtmlAttr } from '../escape.js';

/** Edit parsed attribute spans without reserializing block markup or its comments. */
export function rewriteMarkupAttributes(
  input: string,
  rewrite: (name: string, value: string) => string | undefined,
  rewriteComment?: (comment: string) => string,
): string {
  const tree = parseFragment(input, { sourceCodeLocationInfo: true });
  const edits = new Map<number, { end: number; text: string }>();
  const visit = (parent: Tree.ParentNode) => {
    for (const node of parent.childNodes) {
      if (!('tagName' in node)) {
        const loc = node.sourceCodeLocation;
        if (rewriteComment && node.nodeName === '#comment' && loc) {
          const raw = input.slice(loc.startOffset, loc.endOffset);
          const text = rewriteComment(raw);
          if (text !== raw) edits.set(loc.startOffset, { end: loc.endOffset, text });
        }
        continue;
      }
      for (const attr of node.attrs) {
        const name = attr.prefix ? `${attr.prefix}:${attr.name}` : attr.name;
        const loc = node.sourceCodeLocation?.attrs?.[name];
        if (!loc) continue;
        const value = rewrite(name, attr.value);
        if (value === undefined || value === attr.value) continue;
        const raw = input.slice(loc.startOffset, loc.endOffset);
        const quote = /=\s*'/.test(raw) ? "'" : '"';
        edits.set(loc.startOffset, {
          end: loc.endOffset,
          text: `${name}=${quote}${quote === "'" ? escapeHtml(value) : escapeHtmlAttr(value)}${quote}`,
        });
      }
      visit(node);
    }
  };
  visit(tree);
  let offset = 0;
  const result: string[] = [];
  for (const [start, edit] of [...edits].sort(([a], [b]) => a - b)) {
    result.push(input.slice(offset, start), edit.text);
    offset = edit.end;
  }
  return result.join('') + input.slice(offset);
}
