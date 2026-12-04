import { extname } from 'node:path';

import type { StaticImgRef } from './assets-static.js';
import type { AssetFile } from './types.js';

import {
  DEFAULT_REMOTE_REQUEST, HostLimitError, RemoteAssetFetcher, nonNegativeInteger,
  type RemoteAssetLimits, type RemoteAssetLookup,
} from './remote-asset-fetcher.js';

export interface RemoteImageFetchConfig {
  timeoutMs: number;
  maxBytes: number;
  allowedSchemes: readonly string[];
}

export const DEFAULT_REMOTE_IMAGE_FETCH_CONFIG = {
  ...DEFAULT_REMOTE_REQUEST,
  allowedSchemes: ['http:', 'https:'],
} as const satisfies RemoteImageFetchConfig;

export interface RemoteImageFetchSuccess {
  ok: true;
  url: string;
  contentType: string;
  bytes: Uint8Array;
  warning?: never;
}

export interface RemoteImageFetchSkipped {
  ok: false;
  warning: string;
}

export type RemoteImageFetchResult = RemoteImageFetchSuccess | RemoteImageFetchSkipped;

export interface RemoteImagePage {
  slug: string;
  relPath?: string;
  html: string;
}

export interface RemoteImageAssetCollectionResult {
  assets: AssetFile[];
  imgRefsByPage: Record<string, StaticImgRef[]>;
  warnings: string[];
}

export interface RemoteImageAssetCollectionOptions {
  remoteAssetLimits?: Partial<RemoteAssetLimits>;
  remoteAssetLookup?: RemoteAssetLookup;
  config?: Partial<RemoteImageFetchConfig>;
  occupiedRelPaths?: Iterable<string>;
}

const IMG_DIR = 'assets/img';
const IMG_TAG_RE = /<img\b[^>]*>/gi;
const FIRST_SRC_ATTR_RE = /(\s+src\s*=\s*)(["'])([\s\S]*?)\2/i;

export async function fetchRemoteImage(
  rawUrl: string,
  opts: Omit<RemoteImageAssetCollectionOptions, 'occupiedRelPaths'> = {}
): Promise<RemoteImageFetchResult> {
  const fetcher = new RemoteAssetFetcher(opts.remoteAssetLimits, opts.remoteAssetLookup);
  try {
    return await downloadImage(rawUrl, fetcher, opts.config);
  } catch (err) {
    return { ok: false, warning: `remote image fetch skipped for ${quote(rawUrl)}: ${errorMessage(err)}` };
  }
}

async function downloadImage(
  rawUrl: string, fetcher: RemoteAssetFetcher, config?: Partial<RemoteImageFetchConfig>
): Promise<RemoteImageFetchSuccess> {
  const url = new URL(rawUrl);
  const { bytes, contentType } = await fetcher.get(url, {
    timeoutMs: nonNegativeInteger(config?.timeoutMs, DEFAULT_REMOTE_REQUEST.timeoutMs),
    maxBytes: nonNegativeInteger(config?.maxBytes, DEFAULT_REMOTE_REQUEST.maxBytes),
    allowedSchemes: config?.allowedSchemes?.map((scheme) => `${scheme.toLowerCase().replace(/:$/, '')}:`),
    accept(type) {
      if (!type.startsWith('image/') || type === 'image/svg+xml') {
        throw new Error('content-type is not a supported image');
      }
    },
  });
  return { ok: true, url: url.toString(), contentType, bytes };
}

export async function collectRemoteImageAssets(
  pages: RemoteImagePage[], opts: RemoteImageAssetCollectionOptions = {}
): Promise<RemoteImageAssetCollectionResult> {
  return collectImages(pages, opts, new RemoteAssetFetcher(opts.remoteAssetLimits, opts.remoteAssetLookup));
}

export async function collectImages(
  pages: RemoteImagePage[], opts: RemoteImageAssetCollectionOptions, fetcher: RemoteAssetFetcher,
  store: (asset: AssetFile) => Promise<AssetFile> = async (asset) => asset
): Promise<RemoteImageAssetCollectionResult> {
  const assets: AssetFile[] = [];
  const warnings: string[] = [];
  const imgRefsByPage: Record<string, StaticImgRef[]> = {};
  const relPathOwners = new Map<string, string>();
  const relPathByUrl = new Map<string, string>();
  const failedUrls = new Set<string>();
  const hostWarnings = new Set<string>();
  let budgetWarned = false;

  for (const relPath of opts.occupiedRelPaths ?? []) {
    relPathOwners.set(relPath, '<occupied>');
  }

  for (const page of sortedPages(pages)) {
    const refs: StaticImgRef[] = [];
    const seenOnPage = new Set<string>();

    for (const ref of extractRemoteImgSrcRefs(page.html)) {
      const resolved = normalizeRemoteImageRef(ref);
      if (!resolved) continue;

      let themeRel = relPathByUrl.get(resolved);
      if (!themeRel && !failedUrls.has(resolved)) {
        const exhausted = fetcher.exhausted;
        if (exhausted) {
          if (!budgetWarned) warnings.push(`remaining remote images skipped: ${exhausted}`);
          budgetWarned = true;
          continue;
        }
        let fetched: RemoteImageFetchSuccess;
        try {
          fetched = await downloadImage(resolved, fetcher, opts.config);
        } catch (err) {
          const message = errorMessage(err);
          if (!(err instanceof HostLimitError) || !hostWarnings.has(message)) {
            warnings.push(`skipped remote image ${quote(resolved)}: ${message}`);
          }
          if (err instanceof HostLimitError) hostWarnings.add(message);
          else failedUrls.add(resolved);
          continue;
        }
        themeRel = allocateThemeRel(
          preferredImageFilename(new URL(fetched.url), fetched.contentType), fetched.url, relPathOwners
        );
        relPathByUrl.set(fetched.url, themeRel);
        assets.push(await store({ relPath: themeRel, bytes: fetched.bytes }));
      }

      if (!themeRel) continue;

      const pageRefKey = `${ref}\0${themeRel}`;
      if (seenOnPage.has(pageRefKey)) continue;
      seenOnPage.add(pageRefKey);
      refs.push({
        ref,
        themeRel,
        sourcePath: resolved,
      });
    }

    if (refs.length > 0) {
      imgRefsByPage[page.slug] = refs;
    }
  }

  return {
    assets: sortAssetFiles(assets),
    imgRefsByPage,
    warnings,
  };
}

function sortedPages<T extends RemoteImagePage>(pages: T[]): T[] {
  return [...pages].sort((a, b) => {
    const rel = (a.relPath ?? '').localeCompare(b.relPath ?? '');
    if (rel !== 0) return rel;
    return a.slug.localeCompare(b.slug);
  });
}

function* extractRemoteImgSrcRefs(html: string): Iterable<string> {
  for (const tagMatch of html.matchAll(IMG_TAG_RE)) {
    const ref = FIRST_SRC_ATTR_RE.exec(tagMatch[0])?.[3];
    if (ref) yield ref;
  }
}

function normalizeRemoteImageRef(ref: string): string | null {
  const decoded = decodeHtmlRef(ref).trim();
  if (!/^https?:\/\//i.test(decoded)) return null;

  try {
    const url = new URL(decoded);
    url.hash = '';
    return url.toString();
  } catch {
    return null;
  }
}

function preferredImageFilename(url: URL, contentType: string): string {
  const basename = sanitizedUrlBasename(url);
  if (basename) return basename;

  const ext = imageExtension(contentType);
  return `image.${ext}`;
}

function sanitizedUrlBasename(url: URL): string | null {
  const raw = url.pathname.split('/').pop() ?? '';
  const decoded = safeDecodeURIComponent(raw);
  const sanitized = decoded.replace(/[^A-Za-z0-9._-]+/g, '');
  return hasExtension(sanitized) ? sanitized : null;
}

function hasExtension(filename: string): boolean {
  const dot = filename.lastIndexOf('.');
  return dot > 0 && dot < filename.length - 1 && /^[A-Za-z0-9]+$/.test(filename.slice(dot + 1));
}

function imageExtension(contentType: string): string {
  const subtype = contentType.split('/', 2)[1] ?? '';
  switch (subtype) {
    case 'jpeg':
    case 'pjpeg':
      return 'jpg';
    case 'svg+xml':
      return 'svg';
    case 'x-icon':
    case 'vnd.microsoft.icon':
      return 'ico';
    case 'tiff':
      return 'tif';
    default: {
      const clean = subtype.replace(/\+xml$/, '').replace(/[^A-Za-z0-9]+/g, '');
      return clean || 'bin';
    }
  }
}

function allocateThemeRel(
  preferredFilename: string,
  sourceUrl: string,
  relPathOwners: Map<string, string>
): string {
  const preferred = `${IMG_DIR}/${preferredFilename}`;
  const existing = relPathOwners.get(preferred);
  if (!existing) {
    relPathOwners.set(preferred, sourceUrl);
    return preferred;
  }
  if (existing === sourceUrl) return preferred;

  const ext = extname(preferred);
  const base = ext ? preferred.slice(0, -ext.length) : preferred;
  for (let index = 2; ; index++) {
    const candidate = `${base}-${index}${ext}`;
    const owner = relPathOwners.get(candidate);
    if (!owner) {
      relPathOwners.set(candidate, sourceUrl);
      return candidate;
    }
    if (owner === sourceUrl) return candidate;
  }
}

function sortAssetFiles(files: AssetFile[]): AssetFile[] {
  return [...files].sort((a, b) => a.relPath.localeCompare(b.relPath));
}

function decodeHtmlRef(ref: string): string {
  return ref
    .replace(/&amp;/gi, '&')
    .replace(/&#38;/g, '&')
    .replace(/&#x26;/gi, '&');
}

function safeDecodeURIComponent(value: string): string {
  try {
    return decodeURIComponent(value);
  } catch {
    return value;
  }
}

function quote(value: string): string {
  return `"${truncate(value)}"`;
}

function truncate(value: string): string {
  return value.length > 200 ? `${value.slice(0, 200)}...` : value;
}

function errorMessage(err: unknown): string {
  return err instanceof Error ? err.message : String(err);
}
