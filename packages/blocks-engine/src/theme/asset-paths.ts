import { lstatSync, realpathSync } from 'node:fs';
import { basename, isAbsolute, relative, resolve, sep } from 'node:path';

export function isInside(root: string, path: string): boolean {
  const rel = relative(root, path);
  return !isAbsolute(rel) && rel !== '..' && !rel.startsWith(`..${sep}`);
}

/** A single leading slash is site-relative, not a filesystem absolute path.
 * Decode once; do not hand backslashes, network paths or drive names to Node. */
export function localReference(ref: string | undefined): string | undefined {
  const raw = ref?.trim().split(/[?#]/, 1)[0];
  if (!raw || raw.startsWith('//') || /[\\:\0]/.test(raw)) return;
  try {
    const decoded = decodeURIComponent(raw);
    if (!decoded || decoded.startsWith('//') || /[\\:\0]/.test(decoded)) return;
    return decoded;
  } catch {
    return;
  }
}

export function sourceFile(root: string, ref: string, baseDir = '.'): string | undefined {
  if (!ref || /[\\:\0]/.test(ref) || ref.startsWith('//') || isAbsolute(baseDir)) return;
  const abs = ref.startsWith('/') ? resolve(root, `.${ref}`) : resolve(root, baseDir, ref);
  const rel = relative(root, abs);
  if (!rel || !isInside(root, abs)) return;
  try {
    const realRoot = realpathSync(root);
    let current = realRoot;
    const segments = rel.split(sep);
    // Check each component before probing the next, including on Windows where
    // a link can lead to a network share rather than a local directory.
    for (const [index, segment] of segments.entries()) {
      if (unsafeSegment(segment)) return;
      current = resolve(current, segment);
      const stat = lstatSync(current);
      if (index === segments.length - 1 ? !stat.isFile() : !stat.isDirectory()) return;
    }
    const file = realpathSync(current);
    return isInside(realRoot, file) ? file : undefined;
  } catch {
    return;
  }
}

export function sourceStylesheet(root: string, href: string | undefined, baseDir = '.'): string | undefined {
  const ref = localReference(href);
  if (ref && /\.css$/i.test(ref) && safeAssetName(ref)) return sourceFile(root, ref, baseDir);
}

export function unsafeSegment(segment: string): boolean {
  return /[\\/:\x00-\x1f<>"|?*]|[. ]$/.test(segment)
    || /^(?:(?:con|prn|aux|nul|com[1-9¹²³]|lpt[1-9¹²³])(?:\.|$)|web\.config$)/i.test(segment);
}

export function safeAssetName(path: string): boolean {
  const name = basename(path);
  return !unsafeSegment(name) && !name.startsWith('.')
    && !/\.(?:php[a-z\d]*|phtml|pht|phps|phar|cgi|fcgi|pl|asp|aspx|asa|ashx|asmx|jsp|jspx|shtml|shtm|stm)(?:\.|$)/i.test(name);
}
