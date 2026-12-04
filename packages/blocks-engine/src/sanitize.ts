import { parse, parseFragment, serialize, type DefaultTreeAdapterTypes as Tree } from 'parse5';

const blockedTags = new Set([
  'script', 'style', 'base', 'meta', 'link', 'object', 'embed', 'applet', 'frame', 'frameset',
  'template', 'noscript', 'xmp', 'noembed', 'noframes', 'plaintext', 'animate', 'animatemotion',
  'animatetransform', 'set', 'discard', 'foreignobject',
]);
const urlAttrs = new Set([
  'href', 'src', 'action', 'formaction', 'data', 'poster', 'background', 'cite', 'longdesc',
  'archive', 'codebase', 'manifest', 'profile', 'usemap', 'ping', 'xlink:href',
]);

export function safeUrl(value: string, image = false): boolean {
  const normalized = value.replace(/[\x00-\x20\x7f]/g, '');
  return !/^[a-z][a-z\d+.-]*:/i.test(normalized) || /^(?:https?|mailto|tel):/i.test(normalized) ||
    (image && (/^data:image\/(?:avif|gif|jpeg|png|webp);base64,[a-z\d+/=]+$/i.test(normalized) ||
      /^data:image\/svg\+xml(?:;[a-z\d_.=+-]+)*,/i.test(normalized)));
}

// Follow srcset's URL token boundaries: commas inside a URL are not separators.
export function mapSrcset(value: string, map: (url: string) => string | undefined): string {
  const space = /[\t\n\f\r ]/;
  const edits: string[] = [];
  let offset = 0;
  let written = 0;
  while (offset < value.length) {
    const char = value[offset];
    if (char === ',' || space.test(char)) { offset++; continue; }
    const start = offset;
    while (offset < value.length && !space.test(value[offset])) offset++;
    let end = offset;
    while (end > start && value[end - 1] === ',') end--;
    const replacement = map(value.slice(start, end));
    if (replacement !== undefined) {
      edits.push(value.slice(written, start), replacement);
      written = end;
    }
    if (end !== offset) continue;
    // Descriptors may contain commas in parentheses.
    let parens = false;
    while (offset < value.length) {
      const descriptor = value[offset++];
      if (descriptor === '(') parens = true;
      else if (descriptor === ')') parens = false;
      else if (descriptor === ',' && !parens) break;
    }
  }
  return edits.join('') + value.slice(written);
}

type Violation = 'script' | 'element' | 'event' | 'attribute' | 'url' | 'comment';

function inspect(html: string, allowBlockComments: boolean) {
  const tree = parseFragment(html, { sourceCodeLocationInfo: true });
  const violations = new Set<Violation>();
  const allowedComments = new Set<number>();
  // Walk with an explicit stack: deeply nested input must not exhaust the call stack.
  const visit = (root: Tree.ParentNode) => {
    const pending: Tree.ParentNode[] = [root];
    for (let parent = pending.pop(); parent; parent = pending.pop()) {
      const current = parent;
      current.childNodes = current.childNodes.filter((node) => {
        if (node.nodeName === '#comment') {
          const comment = node as Tree.CommentNode;
          const loc = comment.sourceCodeLocation;
          if (allowBlockComments && loc && /^<!--\s+\/?wp:(?:[a-z][\w-]*\/)?[a-z][\w-]*\s+(?:\{[\s\S]*\}\s+)?\/?-->$/.test(html.slice(loc.startOffset, loc.endOffset))) {
            allowedComments.add(loc.startOffset);
          } else {
            violations.add('comment');
          }
          return false;
        }
        if (!('tagName' in node)) return true;
        const tag = node.tagName.toLowerCase();
        if (blockedTags.has(tag)) {
          violations.add(tag === 'script' ? 'script' : 'element');
          return false;
        }
        node.attrs = node.attrs.filter(({ name: localName, prefix, value }) => {
          const name = prefix ? `${prefix}:${localName}` : localName;
          const image = tag === 'img' || (tag === 'source' && 'tagName' in current && current.tagName === 'picture');
          if (name.startsWith('on')) violations.add('event');
          else if (name === 'srcdoc' || name.startsWith('data-wp-')) violations.add('attribute');
          else if (name === 'srcset' || name === 'imagesrcset') {
            let safe = true;
            mapSrcset(value, (url) => { safe &&= safeUrl(url, image); return undefined; });
            if (safe) return true;
            violations.add('url');
          } else if (urlAttrs.has(name) && !safeUrl(value, image && name === 'src')) violations.add('url');
          else return true;
          return false;
        });
        pending.push(node);
        return true;
      });
    }
  };
  visit(tree);
  // A fragment parse ignores document-wrapper tags and their attributes.
  // Check those in document context too, without changing fragment output.
  if (/<(?:html|head|body|frameset|frame)[\s/>]/i.test(html)) {
    visit(parse(html, { sourceCodeLocationInfo: true }));
  }
  if ((html.match(/<!--/g)?.length ?? 0) > allowedComments.size) violations.add('comment');
  return { tree, violations };
}

export function htmlViolations(html: string, allowBlockComments = false): string[] {
  const { violations } = inspect(html, allowBlockComments);
  const messages: Record<Violation, string> = {
    script: 'raw <script> tag in markup (not allowed)',
    element: 'active element in markup (not allowed)',
    event: 'inline event handler attribute (on*=) in markup (not allowed)',
    attribute: 'active attribute in markup (not allowed)',
    url: 'unsafe URL in markup (not allowed)',
    comment: 'unexpected comment or block delimiter in markup (not allowed)',
  };
  return (Object.keys(messages) as Violation[]).filter((key) => violations.has(key)).map((key) => messages[key]);
}

/** Parse untrusted HTML before removing nodes. Preserve the original bytes when safe. */
export function sanitize(html: string): string {
  const { tree, violations } = inspect(html, false);
  if (!violations.size && !html.includes('<?')) return html;
  // Fail closed if parser repair/serialization changed the interpretation,
  // or if the tree is too deep for the serializer.
  try {
    const output = serialize(tree).replace(/<(?=!--|\?)/g, '&lt;');
    return htmlViolations(output).length ? '' : output;
  } catch (error) {
    if (error instanceof RangeError) return '';
    throw error;
  }
}
