import { realpathSync } from 'node:fs';
import { dirname, extname, relative, sep } from 'node:path';
import { escapeHtmlAttr } from '../escape.js';
import { localImage } from './asset-types.js';
import { themeAssetUrl } from './theme-asset-url.js';
import type { AssetFile, SiteModel, SitePage } from './types.js';

export interface StaticImgRef {
  ref: string;
  themeRel: string;
  sourcePath: string;
}

export interface StaticAssetResult {
  assets: AssetFile[];
  imgRefsByPage: Record<string, StaticImgRef[]>;
}

const IMG_TAG_RE = /<img\b[^>]*>/gi;
const SRC_ATTR_RE = /(\s+src\s*=\s*)(["'])([\s\S]*?)\2/gi;
const FIRST_SRC_ATTR_RE = /(\s+src\s*=\s*)(["'])([\s\S]*?)\2/i;

export function collectStaticAssets(site: SiteModel, themeSlug: string): StaticAssetResult {
  void themeSlug;

  const root = realpathSync(site.root);
  const sourceToThemeRel = new Map<string, string>();
  const themeRelToSource = new Map<string, string>();
  const assetsByThemeRel = new Map<string, AssetFile>();
  const imgRefsByPage: Record<string, StaticImgRef[]> = {};

  for (const page of sortedPages(site.pages)) {
    const refs: StaticImgRef[] = [];
    const refsSeenOnPage = new Set<string>();

    for (const ref of extractImgSrcRefs(page.html)) {
      const sourcePath = localImage(root, ref, dirname(page.relPath));
      if (!sourcePath) continue;

      const themeRel = themeRelForSource(
        root,
        sourcePath,
        sourceToThemeRel,
        themeRelToSource
      );
      const pageRefKey = `${ref}\0${themeRel}\0${sourcePath}`;
      if (refsSeenOnPage.has(pageRefKey)) continue;

      refsSeenOnPage.add(pageRefKey);
      refs.push({ ref, themeRel, sourcePath });

      if (!assetsByThemeRel.has(themeRel)) {
        assetsByThemeRel.set(themeRel, {
          relPath: themeRel,
          sourcePath,
        });
      }
    }

    if (refs.length > 0) {
      imgRefsByPage[page.slug] = refs;
    }
  }

  const assets = [...assetsByThemeRel.values()].sort(compareAssetFiles);
  return { assets, imgRefsByPage };
}

export function rewriteHtmlImageSrcs(
  html: string,
  refs: StaticImgRef[],
  themeSlug: string
): string {
  const replacements = new Map<string, string>();
  for (const ref of refs) {
    if (!replacements.has(ref.ref)) {
      replacements.set(ref.ref, escapeHtmlAttr(themeAssetUrl(themeSlug, ref.themeRel)));
    }
  }

  if (replacements.size === 0) return html;

  return html.replace(IMG_TAG_RE, (tag) =>
    tag.replace(SRC_ATTR_RE, (match, prefix: string, quote: string, ref: string) => {
      const replacement = replacements.get(ref);
      return replacement ? `${prefix}${quote}${replacement}${quote}` : match;
    })
  );
}

function sortedPages(pages: SitePage[]): SitePage[] {
  return [...pages].sort((a, b) => {
    const rel = a.relPath.localeCompare(b.relPath);
    if (rel !== 0) return rel;
    return a.slug.localeCompare(b.slug);
  });
}

function extractImgSrcRefs(html: string): string[] {
  const refs: string[] = [];
  for (const tagMatch of html.matchAll(IMG_TAG_RE)) {
    const srcAttr = FIRST_SRC_ATTR_RE.exec(tagMatch[0]);
    if (srcAttr?.[3] !== undefined) {
      refs.push(srcAttr[3]);
    }
  }
  return refs;
}

function themeRelForSource(
  root: string,
  sourcePath: string,
  sourceToThemeRel: Map<string, string>,
  themeRelToSource: Map<string, string>
): string {
  const existing = sourceToThemeRel.get(sourcePath);
  if (existing) return existing;

  const preferred = preferredThemeRel(root, sourcePath);
  const themeRel = uniqueThemeRel(preferred, sourcePath, themeRelToSource);
  sourceToThemeRel.set(sourcePath, themeRel);
  themeRelToSource.set(themeRel, sourcePath);
  return themeRel;
}

function preferredThemeRel(root: string, sourcePath: string): string {
  const sourceRel = toPosixPath(relative(root, sourcePath));
  return sourceRel === 'assets' || sourceRel.startsWith('assets/')
    ? sourceRel
    : `assets/${sourceRel}`;
}

function uniqueThemeRel(
  preferred: string,
  sourcePath: string,
  themeRelToSource: Map<string, string>
): string {
  if (!themeRelToSource.has(preferred) || themeRelToSource.get(preferred) === sourcePath) {
    return preferred;
  }

  const ext = extname(preferred);
  const base = ext ? preferred.slice(0, -ext.length) : preferred;
  let suffix = 2;
  let candidate = `${base}-${suffix}${ext}`;

  while (themeRelToSource.has(candidate) && themeRelToSource.get(candidate) !== sourcePath) {
    suffix += 1;
    candidate = `${base}-${suffix}${ext}`;
  }

  return candidate;
}

function compareAssetFiles(a: AssetFile, b: AssetFile): number {
  const rel = a.relPath.localeCompare(b.relPath);
  if (rel !== 0) return rel;
  return (a.sourcePath ?? '').localeCompare(b.sourcePath ?? '');
}

function toPosixPath(path: string): string {
  return path.split(sep).join('/');
}
