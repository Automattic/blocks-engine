import { SaxesParser } from 'saxes';
import type { SectionSpec } from './section-spec.js';

/** Registered theme fontFamily token ({slug, family}); used to map a captured
 *  computed font-family to the nearest registered token (the gate wants a token,
 *  not a raw family, and the file must be self-hosted). */
export interface FontFamilyToken {
  slug: string;
  family: string;
}

/** Collapse whitespace; drop zero-width + soft-hyphen noise. Keeps copy verbatim. */
export function normalizeCopy(s: string): string {
  return s
    .replace(/­/g, '')
    .replace(/[​-‍﻿]/g, '')
    .replace(/\s+/g, ' ')
    .trim();
}

/**
 * Neutralize a value interpolated into the PHP pattern doc-comment header so a
 * crafted source-derived title/slug cannot break OUT of the doc-comment and
 * inject executable PHP. A title shaped like a comment-close + code + comment-open
 * would, in PHP, close the doc-comment early, run the code, then re-open a comment
 * that swallows the rest through the real header close — a comment-breakout RCE.
 * (`validate_artifacts` also defends this via a tempered header match, but the
 * renderer must never EMIT such a header in the first place.) The header is
 * metadata only, never rendered copy, so stripping comment/PHP-tag delimiters and
 * collapsing to one line is lossless here.
 */
export function sanitizePatternHeaderField(s: string): string {
  return s
    .replace(/\*\//g, '') // cannot close the doc-comment early
    .replace(/\/\*/g, '') // cannot open a nested comment
    .replace(/<\?/g, '') // no PHP open tag
    .replace(/\?>/g, '') // no PHP close tag
    .replace(/[\r\n]+/g, ' ') // single line
    .trim();
}

/** Footer/nav chrome detection — the sitewide footer leaks into every page
 *  capture as trailing sections. We render page body only; header + footer come
 *  from the theme parts, so a captured footer section must be stripped or the
 *  page shows TWO footers (the reconstructed one + the theme footer part). */
function isChromeSection(s: SectionSpec): boolean {
  if (s.interactionModel === 'footer' || s.interactionModel === 'nav') return true;
  const heads = s.headings.map((h) => normalizeCopy(h).toLowerCase());
  const body = (s.bodyText ?? []).map((b) => normalizeCopy(b));
  const buttons = (s.buttonLabels ?? []).map((b) => normalizeCopy(b));
  const allText = [...heads, ...body, ...buttons];
  // GENERIC footer signal: a copyright / attribution line. Only footers carry
  // "© <year>", "all rights reserved", "website by", "powered by" — and
  // stripChrome only removes TRAILING sections, so a stray mid-page mention
  // can't be falsely stripped. (This is what swiftlumber's footer carries:
  // "© 2026 Website by Tokuda Technology".)
  const hasCopyright = allText.some((t) =>
    /(?:©|\(c\)\s|copyright\b|all rights reserved|website by|powered by)/i.test(t),
  );
  // getsnooz's footer nav + newsletter (kept for back-compat).
  const hasFooterNav = heads.includes('shop') && heads.includes('support') && heads.includes('company');
  const hasNewsletter = body.some((b) => /get some good snooz/i.test(b));
  return hasCopyright || hasFooterNav || hasNewsletter;
}

/** Leading site-header chrome: a SHORT top-of-page band dominated by nav links
 *  (+ logo), with no real prose. When the section detector captures the whole
 *  page as <section> tiles (flat Wix pages), the header tile arrives as a
 *  `static` section rather than model `nav`, so the nav-model check alone misses
 *  it and the page renders the menu/contact block above its content. The theme
 *  supplies its own header part, so a leading header band is always redundant.
 *  Guarded by height so a tall hero or content band can never match. */
function isHeaderChrome(s: SectionSpec): boolean {
  if (s.interactionModel === 'nav') return true;
  if (s.height > 200) return false; // headers are thin; heroes/content are tall
  const body = (s.bodyText ?? []).map((b) => normalizeCopy(b)).filter(Boolean);
  const heads = s.headings.map((h) => normalizeCopy(h)).filter(Boolean);
  const shortLinkish = body.filter((b) => b.length <= 30).length;
  const hasLongProse = [...body, ...heads].some((t) => t.length > 80);
  return shortLinkish >= 3 && !hasLongProse;
}

/**
 * Drop trailing sitewide chrome (footer + newsletter) and leading header/nav.
 * Only strips from the ends — a dark-bg content band in the page middle (e.g.
 * the "100 Night Happiness Guarantee" block) is preserved.
 */
export function stripChrome(sections: SectionSpec[]): SectionSpec[] {
  let start = 0;
  let end = sections.length;
  while (start < end && isHeaderChrome(sections[start])) start++;
  while (end > start && isChromeSection(sections[end - 1])) end--;
  return sections.slice(start, end);
}

/**
 * Sanitize a source-captured inline SVG before it's written as a theme asset and
 * referenced from a `core/image`. Loading SVG via `<img src>` already prevents
 * script execution in browsers, but strip active content defensively (the SVG is
 * source-derived = attacker-controlled per the project trust boundary): no
 * <script>, <foreignObject>, event-handler attributes, or javascript: URLs.
 */
export function sanitizeSvgAsset(svg: string): string {
  const input = svg.trim();
  const root = svgRootStartTag(input);
  if (!root) return '';
  const namespaces = root.attributes.filter((attribute) => attribute.name === 'xmlns');
  let normalized = input;
  if (namespaces.length) {
    const [namespace, ...duplicates] = namespaces;
    for (const duplicate of duplicates.reverse()) {
      normalized = `${normalized.slice(0, duplicate.leadingStart)}${normalized.slice(duplicate.end)}`;
    }
    normalized = `${normalized.slice(0, namespace.start)}xmlns="${SVG_NS}"${normalized.slice(namespace.end)}`;
  } else {
    normalized = `${input.slice(0, root.nameEnd)} xmlns="${SVG_NS}"${input.slice(root.nameEnd)}`;
  }

  // Captured HTML often omits the implicit xlink binding. Explicit
  // namespace declarations still take precedence during XML parsing.
  const parser = new SaxesParser({ xmlns: true, additionalNamespaces: { xlink: XLINK_NS } });
  let skip = 0;
  let depth = 0;
  let localXlink = false;
  let rootTagIndex = 0;
  let previous = 0;
  const output: string[] = [];
  const reject = () => { throw new Error('Unsupported SVG document'); };
  parser.on('doctype', reject);
  parser.on('processinginstruction', reject);
  parser.on('xmldecl', ({ encoding }) => {
    if (encoding && !/^utf-8$/i.test(encoding)) reject();
  });
  parser.on('opentag', (tag) => {
    if (depth++ === 0) {
      const start = normalized.lastIndexOf('<', parser.position - 1);
      output.push(normalized.slice(0, start)); // XML declaration and comments only.
      rootTagIndex = output.length;
    }
    if (skip || tag.uri !== SVG_NS || !SVG_ELEMENTS.has(tag.local)) {
      skip++;
      return;
    }
    const attrs: string[] = [];
    for (const attr of Object.values(tag.attributes)) {
      if (attr.name === 'xmlns' && depth === 1) {
        attrs.push(` xmlns="${SVG_NS}"`);
        continue;
      }
      const name = attr.uri === XLINK_NS && attr.local === 'href' ? 'xlink:href' : !attr.uri ? attr.name : '';
      if (!SVG_ATTRIBUTES.has(name) && !/^(?:aria-|data-(?!wp-))[a-z0-9_.-]+$/.test(name)) continue;
      const value = attr.value;
      if (name === 'href' || name === 'xlink:href') {
        if (!/^#[-\w:.]+$/.test(value.trim()) &&
            !(tag.local === 'image' && /^data:image\/(?:png|jpeg|gif|webp|avif);base64,[a-z0-9+/=\s]+$/i.test(value))) continue;
        if (name === 'xlink:href') localXlink = true;
      }
      if (SVG_PAINT.has(name) && !safeSvgPaint(value)) continue;
      if (!attrs.some((item) => item.startsWith(` ${name}=`))) attrs.push(` ${name}="${escapeSvg(value, true)}"`);
    }
    output.push(`<${tag.local}${attrs.join('')}${tag.isSelfClosing ? '/>' : '>'}`);
  });
  parser.on('closetag', (tag) => {
    depth--;
    if (skip) skip--;
    else if (!tag.isSelfClosing) output.push(`</${tag.local}>`);
    previous = parser.position;
  });
  parser.on('text', (text) => { if (!skip && depth > 0) output.push(escapeSvg(text)); });
  parser.on('cdata', (text) => { if (!skip && depth > 0) output.push(escapeSvg(text)); });
  parser.on('comment', (text) => { if (!skip && depth > 0) output.push(`<!--${text}-->`); });
  try {
    parser.write(normalized).close();
  } catch {
    return '';
  }
  if (localXlink) {
    output[rootTagIndex] = output[rootTagIndex].replace(` xmlns="${SVG_NS}"`, ` xmlns="${SVG_NS}" xmlns:xlink="${XLINK_NS}"`);
  }
  return output.join('') + normalized.slice(previous);
}

const SVG_NS = 'http://www.w3.org/2000/svg';
const XLINK_NS = 'http://www.w3.org/1999/xlink';
const SVG_ELEMENTS = new Set('svg a g defs symbol use image path circle ellipse rect line polyline polygon text tspan textPath title desc linearGradient radialGradient stop clipPath mask pattern marker filter feBlend feColorMatrix feComponentTransfer feComposite feConvolveMatrix feDiffuseLighting feDisplacementMap feDistantLight feDropShadow feFlood feFuncA feFuncB feFuncG feFuncR feGaussianBlur feMerge feMergeNode feMorphology feOffset fePointLight feSpecularLighting feSpotLight feTile feTurbulence'.split(' '));
const SVG_ATTRIBUTES = new Set('XMLNS href xlink:href id class style role focusable tabindex title width height x y x1 x2 y1 y2 cx cy r rx ry d points pathLength viewBox preserveAspectRatio transform transform-origin color fill fill-rule fill-opacity opacity stroke stroke-width stroke-opacity stroke-linecap stroke-linejoin stroke-miterlimit stroke-dasharray stroke-dashoffset paint-order vector-effect clip-path clip-rule clipPathUnits mask maskUnits maskContentUnits patternUnits patternContentUnits patternTransform marker-start marker-mid marker-end markerUnits markerWidth markerHeight refX refY orient gradientUnits gradientTransform spreadMethod fx fy fr offset stop-color stop-opacity filter filterUnits primitiveUnits in in2 result mode type values operator stdDeviation dx dy flood-color flood-opacity text-anchor dominant-baseline startOffset font-family font-weight font-size letter-spacing overflow display visibility pointer-events'.split(' '));
const SVG_PAINT = new Set('style fill stroke filter clip-path mask marker-start marker-mid marker-end'.split(' '));

function safeSvgPaint(value: string): boolean {
  if (/[<@\\]|\/\*|(?:image(?:-set)?|src|expression)\s*\(/i.test(value)) return false;
  return !/\burl\s*\((?!\s*(?:"#[-\w:.]+"|'#[-\w:.]+'|#[-\w:.]+)\s*\))/i.test(value);
}

function escapeSvg(value: string, attribute = false): string {
  const escaped = value.replace(/&/g, '&amp;').replace(/</g, '&lt;');
  return attribute ? escaped.replace(/"/g, '&quot;') : escaped.replace(/>/g, '&gt;');
}

interface SvgRootAttribute {
  name: string;
  leadingStart: number;
  start: number;
  end: number;
  value: string | null;
}

function svgRootStartTag(svg: string): { nameEnd: number; attributes: SvgRootAttribute[] } | null {
  let cursor = 0;
  while (cursor < svg.length) {
    while (/\s/.test(svg[cursor] ?? '')) cursor++;
    if (svg.startsWith('<?', cursor)) {
      cursor = endOfPreamble(svg, cursor, '?>');
      if (cursor < 0) return null;
      continue;
    }
    if (svg.startsWith('<!--', cursor)) {
      const end = svg.indexOf('-->', cursor + 4);
      if (end < 0) return null;
      cursor = end + 3;
      continue;
    }
    break;
  }
  if (!svg.startsWith('<svg', cursor) || !/[\s/>]/.test(svg[cursor + 4] ?? '')) return null;

  const attributes: SvgRootAttribute[] = [];
  const nameEnd = cursor + 4;
  cursor = nameEnd;
  while (cursor < svg.length) {
    const leadingStart = cursor;
    while (/\s/.test(svg[cursor] ?? '')) cursor++;
    if (svg[cursor] === '>') return { nameEnd, attributes };
    if (svg[cursor] === '/' && svg[cursor + 1] === '>') return { nameEnd, attributes };
    if (!svg[cursor]) return null;

    const start = cursor;
    while (cursor < svg.length && !/[\s=/>]/.test(svg[cursor])) cursor++;
    const name = svg.slice(start, cursor);
    if (!name) return null;
    while (/\s/.test(svg[cursor] ?? '')) cursor++;

    let value: string | null = null;
    if (svg[cursor] === '=') {
      cursor++;
      while (/\s/.test(svg[cursor] ?? '')) cursor++;
      const quote = svg[cursor];
      if (quote === '"' || quote === "'") {
        const valueStart = ++cursor;
        while (cursor < svg.length && svg[cursor] !== quote) cursor++;
        if (cursor === svg.length) return null;
        value = svg.slice(valueStart, cursor++);
      } else {
        const valueStart = cursor;
        while (cursor < svg.length && !/[\s>]/.test(svg[cursor])) cursor++;
        value = svg.slice(valueStart, cursor);
      }
    }
    attributes.push({ name, leadingStart, start, end: cursor, value });
  }
  return null;
}

function endOfPreamble(svg: string, start: number, terminator: string): number {
  let quote = '';
  for (let cursor = start + 2; cursor < svg.length; cursor++) {
    const char = svg[cursor];
    if (quote) {
      if (char === quote) quote = '';
      continue;
    }
    if (char === '"' || char === "'") {
      quote = char;
      continue;
    }
    if (svg.startsWith(terminator, cursor)) return cursor + terminator.length;
  }
  return -1;
}
