import { scanForInjection as scanHtml } from '../validate.js';

const ASSET_PHP = /<\?php\s+echo\s+esc_url\(\s*get_theme_file_uri\(\s*'([a-z0-9_.-]+(?:\/[a-z0-9_.-]+)*)'\s*\)\s*\);\s*\?>/gi;
const HEADER_PHP = /<\?php\s*\/\*\*(?:(?!\*\/)[\s\S])*\*\/\s*\?>/g;
const RAW_PHP = 'raw PHP tag in markup (only the pattern-header doc-comment and esc_url(get_theme_file_uri()) are allowed)';

export function scanForInjection(markup: string): string[] {
  const html = markup.replace(HEADER_PHP, '').replace(ASSET_PHP,
    (tag, path: string) => path.split('/').some((part) => part === '.' || part === '..') ? tag : 'asset');
  return scanHtml(html, true).map((violation) =>
    violation.startsWith('raw PHP tag') ? RAW_PHP : violation,
  );
}

/** True when markup carries an un-migrated remote asset — a remote <img src> or
 *  CSS url() that is NOT a /wp-content/uploads/ media-library URL. Shared with the
 *  blocks reconstructor so it can reject a conversion that would fail this gate. */
export function hasUnmigratedRemoteAsset(markup: string): boolean {
  const isMediaLibraryUrl = (u: string): boolean => /\/wp-content\/uploads\//i.test(u);
  const imgRemote = [...markup.matchAll(/<img\b[^>]*?\bsrc=["']?(https?:\/\/[^"'\s>]+)/gi)].some((m) => !isMediaLibraryUrl(m[1]));
  const cssRemote = [...markup.matchAll(/url\(\s*['"]?(https?:\/\/[^)'"]+)/gi)].some((m) => !isMediaLibraryUrl(m[1]));
  return imgRemote || cssRemote;
}
