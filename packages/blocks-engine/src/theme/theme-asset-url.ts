export function themeAssetUrl(themeSlug: string, themeRel: string): string {
  const encodeSegment = (segment: string) =>
    encodeURIComponent(segment).replace(/[!'()*]/g, (char) => `%${char.charCodeAt(0).toString(16).toUpperCase()}`);
  const path = themeRel.replace(/^\/+/, '').split('/').map(encodeSegment).join('/');
  return `/wp-content/themes/${encodeSegment(themeSlug)}/${path}`;
}
