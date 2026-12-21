import { readFileSync } from 'node:fs';
import { basename, extname } from 'node:path';
import { createRequire } from 'node:module';
import { localReference, safeAssetName, sourceFile } from './asset-paths.js';

const requireFromHere = createRequire(import.meta.url);

const rasterTypes: Record<string, readonly string[]> = {
  png: ['image/png'], jpg: ['image/jpeg', 'image/pjpeg'], gif: ['image/gif'],
  webp: ['image/webp'], avif: ['image/avif'], bmp: ['image/bmp', 'image/x-ms-bmp'],
  ico: ['image/x-icon', 'image/vnd.microsoft.icon'],
};

export function rasterExtension(bytes: Uint8Array, mime?: string): string | undefined {
  const data = Buffer.from(bytes.buffer, bytes.byteOffset, bytes.byteLength);
  const text = (start: number, end: number) => data.toString('latin1', start, end);
  const type = text(0, 8) === '\x89PNG\r\n\x1a\n' ? 'png'
    : text(0, 3) === '\xff\xd8\xff' ? 'jpg'
    : ['GIF87a', 'GIF89a'].includes(text(0, 6)) ? 'gif'
    : text(0, 4) === 'RIFF' && text(8, 12) === 'WEBP' ? 'webp'
    : text(4, 8) === 'ftyp' && ['avif', 'avis'].includes(text(8, 12)) ? 'avif'
    : text(0, 2) === 'BM' && data.length >= 26 && data.readUInt32LE(2) === data.length ? 'bmp'
    : text(0, 4) === '\0\0\x01\0' && data.length >= 22 && data.readUInt16LE(4) > 0 ? 'ico'
    : undefined;
  return type && (mime === undefined || rasterTypes[type].includes(mime)) ? type : undefined;
}

function matchesRasterName(name: string, type: string): boolean {
  const ext = extname(name).slice(1).toLowerCase();
  return ext === type || (type === 'jpg' && ext === 'jpeg');
}

export function localImage(root: string, ref: string, baseDir: string, warn?: (message: string) => void): string | undefined {
  const cleaned = localReference(ref);
  if (!cleaned) return;
  if (!safeAssetName(cleaned) || !/\.(?:png|jpe?g|gif|webp|avif|bmp|ico|svg)$/i.test(cleaned)) {
    warn?.(`skipped local image ${JSON.stringify(ref)}: unsupported asset name or type`);
    return;
  }
  const file = sourceFile(root, cleaned, baseDir);
  if (!file || !safeAssetName(file)) return;
  try {
    if (matchesLocalImage(readFileSync(file), file)) return file;
  } catch {
    // Invalid image markup and files that cannot be read are not carried.
  }
  warn?.(`skipped local image ${JSON.stringify(ref)}: invalid or mismatched image content`);
}

export function matchesLocalImage(bytes: Uint8Array, name: string): boolean {
  if (!safeAssetName(name)) return false;
  if (extname(name).toLowerCase() === '.svg') return passiveSvg(bytes);
  const type = rasterExtension(bytes);
  return type !== undefined && matchesRasterName(name, type);
}

function passiveSvg(bytes: Uint8Array): boolean {
  const markup = new TextDecoder('utf-8', { fatal: true }).decode(bytes);
  const body = markup.replace(/^<\?xml\s+[^?]*\?>/, '');
  if (/\0|<!DOCTYPE|<!ENTITY|<\?/i.test(body)) return false;
  // XML parsing validates the root and decodes attribute values. No scripts
  // or resources are loaded; this is only a structural check on copied bytes.
  const { JSDOM } = requireFromHere('jsdom') as {
    JSDOM: new (markup: string, options: { contentType: string }) => {
      window: { document: Document; close(): void };
    };
  };
  const dom = new JSDOM(markup, { contentType: 'image/svg+xml' });
  try {
    const { document } = dom.window;
    if (document.documentElement.localName !== 'svg') return false;
    return Array.from(document.querySelectorAll('*')).every((element) =>
      (!element.namespaceURI || element.namespaceURI === 'http://www.w3.org/2000/svg')
      && !/^(?:script|foreignObject|animate.*|set|discard|handler|listener)$/i.test(element.localName)
      && Array.from(element.attributes).every((attr) =>
        !/^on/i.test(attr.localName) && (attr.localName.toLowerCase() !== 'href' || attr.value.trim().startsWith('#'))),
    );
  } finally {
    dom.window.close();
  }
}

export function fontExtension(bytes: Uint8Array): string | undefined {
  const signature = Buffer.from(bytes.subarray(0, 4)).toString('latin1');
  switch (signature) {
    case 'wOFF': return 'woff';
    case 'wOF2': return 'woff2';
    case 'OTTO': return 'otf';
    case '\0\x01\0\0': case 'true': return 'ttf';
  }
}

/** Images must match their raster or passive-SVG name; fonts their font suffix. */
export function matchesCarriedAsset(bytes: Uint8Array, name: string): boolean {
  const ext = extname(name).slice(1).toLowerCase();
  if (['woff', 'woff2', 'otf', 'ttf'].includes(ext)) return safeAssetName(name) && fontExtension(bytes) === ext;
  return matchesLocalImage(bytes, name);
}

/** Keep ordinary URLs stable, but derive the written suffix from the bytes. */
export function downloadedFilename(url: URL, type: string, fallback: string): string {
  let raw = basename(url.pathname);
  try { raw = decodeURIComponent(raw); } catch { /* use the encoded name */ }
  const name = raw.replace(/[^A-Za-z0-9._-]+/g, '');
  if (safeAssetName(name) && matchesRasterName(name, type)) return name;
  const stem = (extname(name) ? name.replace(/\.[^.]*$/, '') : fallback).replace(/^\.+/, '').replace(/\./g, '-');
  const candidate = `${stem || fallback}.${type}`;
  return safeAssetName(candidate) ? candidate : `${fallback}.${type}`;
}
