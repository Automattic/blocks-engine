import { parseFontFaces, type ParsedFontFace } from './font-faces.js';
import { DEFAULT_REMOTE_REQUEST, HostLimitError, RemoteAssetFetcher } from './remote-asset-fetcher.js';
import type { AssetFile } from './types.js';

export interface FontSelfHostResult {
  assets: AssetFile[];
  localizedCss: string;
  warnings: string[];
}

const FONTS_DIR = 'assets/fonts';
const WOFF2_USER_AGENT =
  'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';

const FONT_REQUEST = { ...DEFAULT_REMOTE_REQUEST, headers: { 'User-Agent': WOFF2_USER_AGENT } };

export async function selfHostFonts(
  cssUrls: string[],
  parsed: ParsedFontFace[],
  fetcher: RemoteAssetFetcher,
  store: (asset: AssetFile) => Promise<AssetFile> = async (asset) => asset
): Promise<FontSelfHostResult> {
  const assets: AssetFile[] = [];
  const warnings: string[] = [];
  const downloaded = new Map<string, string>();
  const failed = new Set<string>();
  const usedFilenames = new Map<string, string>();
  const localizedParts: string[] = [];
  const noted = new Set<string>();
  const warn = (message: string, error?: unknown) => {
    const reason = fetcher.exhausted ?? (error instanceof HostLimitError ? error.message : undefined);
    if (reason) {
      if (!noted.has(reason)) warnings.push(`remote fonts skipped: ${reason}`);
      noted.add(reason);
    } else warnings.push(message);
  };

  for (const cssUrl of cssUrls) {
    const css = await fetchFontCss(cssUrl, fetcher, warn);
    if (!css) continue;

    let localized = css.text;
    for (const face of parseFontFaces(css.text)) {
      const relPath = await downloadFontFace(face, {
        baseUrl: css.url,
        fetcher,
        store,
        assets,
        downloaded,
        failed,
        usedFilenames,
        warn,
      });

      if (relPath) {
        localized = localized.split(face.src).join(relPath);
      }
    }

    localizedParts.push(localized);
  }

  for (const face of parsed) {
    const relPath = await downloadFontFace(face, {
      fetcher,
      store,
      assets,
      downloaded,
      failed,
      usedFilenames,
      warn,
    });
    localizedParts.push(fontFaceCss(face, relPath ?? face.src));
  }

  return {
    assets,
    localizedCss: localizedParts.join('\n\n'),
    warnings,
  };
}

async function fetchFontCss(
  rawUrl: string,
  fetcher: RemoteAssetFetcher,
  warn: (message: string, error?: unknown) => void
): Promise<{ url: string; text: string } | null> {
  try {
    const { url, bytes } = await fetcher.get(new URL(rawUrl), FONT_REQUEST);
    const text = new TextDecoder().decode(bytes);
    if (!text) throw new Error('empty response body');
    return { url: url.toString(), text };
  } catch (err) {
    warn(`skipped font CSS ${quote(rawUrl)}: ${errorMessage(err)}`, err);
    return null;
  }
}

interface DownloadFontFaceCtx {
  baseUrl?: string;
  fetcher: RemoteAssetFetcher;
  store: (asset: AssetFile) => Promise<AssetFile>;
  assets: AssetFile[];
  downloaded: Map<string, string>;
  failed: Set<string>;
  usedFilenames: Map<string, string>;
  warn: (message: string, error?: unknown) => void;
}

async function downloadFontFace(face: ParsedFontFace, ctx: DownloadFontFaceCtx): Promise<string | null> {
  let fontUrl: URL;
  try {
    fontUrl = new URL(face.src, ctx.baseUrl);
  } catch (err) {
    ctx.warn(`skipped font ${describeFace(face)}: ${errorMessage(err)}`);
    return null;
  }

  const absolute = fontUrl.toString();
  const existing = ctx.downloaded.get(absolute);
  if (existing) return existing;
  if (ctx.failed.has(absolute)) return null;

  let bytes: Uint8Array;
  try {
    ({ bytes } = await ctx.fetcher.get(fontUrl, FONT_REQUEST));
    if (bytes.byteLength === 0) throw new Error('empty response body');
  } catch (err) {
    ctx.failed.add(absolute);
    ctx.warn(`skipped font ${describeFace(face, absolute)}: ${errorMessage(err)}`, err);
    return null;
  }

  const filename = allocateFilename(fontFilename(face, fontUrl), absolute, ctx.usedFilenames);
  const relPath = `${FONTS_DIR}/${filename}`;
  ctx.assets.push(await ctx.store({ relPath, bytes }));
  ctx.downloaded.set(absolute, relPath);
  return relPath;
}

function fontFilename(face: ParsedFontFace, url: URL): string {
  const basename = sanitizedUrlBasename(url);
  if (basename) return basename;

  const family = sanitizeFilenamePart(face.family) || 'font';
  const weight = sanitizeFilenamePart(face.weight ?? '400') || '400';
  const italic = face.style === 'italic' ? '-italic' : '';
  const ext = face.format === 'woff' ? 'woff' : 'woff2';
  return `${family}-${weight}${italic}.${ext}`;
}

function fontFaceCss(face: ParsedFontFace, src: string): string {
  const lines = [
    '@font-face {',
    `  font-family: ${cssString(face.family)};`,
    `  src: url(${cssString(src)})${face.format ? ` format(${cssString(face.format)})` : ''};`,
  ];

  if (face.weight) {
    lines.push(`  font-weight: ${face.weight};`);
  }
  if (face.style) {
    lines.push(`  font-style: ${face.style};`);
  }

  lines.push('}');
  return lines.join('\n');
}

function cssString(value: string): string {
  return `"${value.replace(/\\/g, '\\\\').replace(/"/g, '\\"')}"`;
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

function sanitizeFilenamePart(value: string): string {
  return value.replace(/[^A-Za-z0-9_-]+/g, '');
}

function allocateFilename(preferred: string, absoluteUrl: string, used: Map<string, string>): string {
  const existing = used.get(preferred);
  if (!existing) {
    used.set(preferred, absoluteUrl);
    return preferred;
  }
  if (existing === absoluteUrl) return preferred;

  const { stem, ext } = splitExtension(preferred);
  for (let index = 2; ; index++) {
    const candidate = `${stem}-${index}${ext}`;
    const owner = used.get(candidate);
    if (!owner) {
      used.set(candidate, absoluteUrl);
      return candidate;
    }
    if (owner === absoluteUrl) return candidate;
  }
}

function splitExtension(filename: string): { stem: string; ext: string } {
  const dot = filename.lastIndexOf('.');
  if (dot <= 0) return { stem: filename, ext: '' };
  return { stem: filename.slice(0, dot), ext: filename.slice(dot) };
}

function safeDecodeURIComponent(value: string): string {
  try {
    return decodeURIComponent(value);
  } catch {
    return value;
  }
}

function describeFace(face: ParsedFontFace, url?: string): string {
  const suffix = url ? ` ${quote(url)}` : ` ${quote(face.src)}`;
  return `${quote(face.family)}${suffix}`;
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
