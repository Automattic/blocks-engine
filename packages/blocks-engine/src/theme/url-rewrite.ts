import { mapSrcset, safeUrl } from '../sanitize.js';
import { serializeBlockAttrs } from '../serialize.js';
import { rewriteMarkupAttributes } from './markup-attributes.js';

export type InternalLinkMap = Map<string, string>;

export function rewriteMediaUrls(
  input: string,
  mapping: Map<string, string>,
  opts: { onMissing?: (sourceUrl: string) => void } = {},
): string {
  if (!input || mapping.size === 0) return input;

  const aliasIndex = buildMediaAliasIndex(mapping);
  const missed = new Set<string>();
  const replace = (candidate: string) => {
    const local = resolveLocalUrl(candidate, mapping, aliasIndex);
    if (!local && /^https?:\/\//i.test(candidate) && !missed.has(candidate)) {
      missed.add(candidate);
      opts.onMissing?.(candidate);
    }
    return local && safeUrl(local) ? local : undefined;
  };
  return rewriteMarkupAttributes(input, (name, value) => {
    if (name === 'srcset') return mapSrcset(value, (url) => {
      const local = replace(url);
      return local && !/[\s,]/.test(local) ? local : undefined;
    });
    if (name === 'src' || name === 'href' || name === 'poster') return replace(value);
    return undefined;
  }, (comment) => {
    const match = /^(<!--\s+wp:[\w/-]+\s+)(\{[\s\S]*\})(\s+\/?-->)$/.exec(comment);
    if (!match) return comment;
    let attrs: Record<string, unknown>;
    try {
      attrs = JSON.parse(match[2]);
    } catch {
      return comment;
    }
    let changed = false;
    const rewrite = (value: unknown) => {
      if (!value || typeof value !== 'object') return;
      for (const [key, field] of Object.entries(value)) {
        if (typeof field === 'string' && (key === 'url' || key === 'src')) {
          const local = replace(field);
          if (local && local !== field) {
            (value as Record<string, unknown>)[key] = local;
            changed = true;
          }
        } else rewrite(field);
      }
    };
    rewrite(attrs);
    return changed ? match[1] + serializeBlockAttrs(attrs) + match[3] : comment;
  });
}

interface MediaAliasRecord {
  local: string;
  score: number;
}

function buildMediaAliasIndex(mapping: Map<string, string>): Map<string, MediaAliasRecord> {
  const out = new Map<string, MediaAliasRecord>();
  for (const [source, local] of mapping.entries()) {
    const score = mediaVariantScore(source);
    for (const key of mediaAliasKeys(source)) {
      const existing = out.get(key);
      if (!existing || score > existing.score) {
        out.set(key, { local, score });
      }
    }
  }
  return out;
}

function resolveLocalUrl(
  source: string,
  mapping: Map<string, string>,
  aliasIndex: Map<string, MediaAliasRecord>,
): string | undefined {
  const exact = mapping.get(source);
  if (exact) return exact;

  for (const key of mediaAliasKeys(source)) {
    const aliased = aliasIndex.get(key);
    if (aliased) return aliased.local;
  }

  return undefined;
}

function mediaAliasKeys(source: string): string[] {
  const keys: string[] = [];
  const parsed = parseHttpUrl(source);
  if (!parsed) return keys;

  if (parsed.hostname === 'static.wixstatic.com') {
    const asset = wixMediaAssetId(parsed);
    if (asset) keys.push(`wix:${asset}`);
  }

  return keys;
}

function wixMediaAssetId(url: URL): string | undefined {
  const parts = url.pathname.split('/').filter(Boolean);
  const mediaIndex = parts.indexOf('media');
  if (mediaIndex === -1 || mediaIndex + 1 >= parts.length) return undefined;
  try {
    return decodeURIComponent(parts[mediaIndex + 1]);
  } catch {
    return undefined;
  }
}

function mediaVariantScore(source: string): number {
  const match = source.match(/\bw_(\d+),h_(\d+)/i);
  if (!match) return 0;
  return Number(match[1]) * Number(match[2]);
}

function parseHttpUrl(source: string): URL | undefined {
  try {
    const parsed = new URL(source);
    if (!/^https?:$/i.test(parsed.protocol)) return undefined;
    return parsed;
  } catch {
    return undefined;
  }
}

const SKIP_SCHEME = /^(?:mailto:|tel:|javascript:|data:|sms:|geo:|callto:)/i;

interface Candidate {
  key: string | null;
  fragment: string;
  internalRelative: boolean;
}

function normalizePath(pathname: string): string {
  let p = pathname;
  try {
    p = decodeURIComponent(p);
  } catch {
    // Leave malformed percent sequences as-is.
  }
  p = p.replace(/\.html?$/i, '');
  if (!p.startsWith('/')) p = '/' + p;
  if (p !== '/') p = p.replace(/\/+$/, '');
  if (p === '') p = '/';
  return p.toLowerCase();
}

function normalizeHost(host: string): string {
  return host.toLowerCase().replace(/^www\./, '');
}

function analyzeHref(rawHref: string): Candidate {
  const href = rawHref.trim();
  const none: Candidate = { key: null, fragment: '', internalRelative: false };
  if (!href || SKIP_SCHEME.test(href)) return none;
  if (href.startsWith('#')) return none;

  if (/^https?:\/\//i.test(href) || href.startsWith('//')) {
    let url: URL;
    try {
      url = new URL(href.startsWith('//') ? `https:${href}` : href);
    } catch {
      return none;
    }
    const key = `${normalizeHost(url.hostname)}${normalizePath(url.pathname)}`;
    return { key, fragment: url.hash, internalRelative: false };
  }

  const hashIdx = href.indexOf('#');
  const fragment = hashIdx >= 0 ? href.slice(hashIdx) : '';
  let pathPart = hashIdx >= 0 ? href.slice(0, hashIdx) : href;
  const queryIdx = pathPart.indexOf('?');
  if (queryIdx >= 0) pathPart = pathPart.slice(0, queryIdx);
  pathPart = pathPart.replace(/^(?:\.\.?\/)+/, '');
  return { key: normalizePath(pathPart), fragment, internalRelative: true };
}

export function rewriteInternalLinks(
  input: string,
  map: InternalLinkMap,
  opts: { onMissing?: (href: string) => void } = {},
): string {
  if (!input || map.size === 0) return input;

  const warned = new Set<string>();
  return rewriteMarkupAttributes(input, (name, value) => {
    if (name !== 'href') return undefined;
    const { key, fragment, internalRelative } = analyzeHref(value);
    if (key === null) return undefined;
    const target = map.get(key);
    if (target) {
      return safeUrl(target + fragment) ? target + fragment : undefined;
    }
    if (internalRelative && opts.onMissing && !warned.has(value)) {
      warned.add(value);
      opts.onMissing(value);
    }
    return undefined;
  });
}
