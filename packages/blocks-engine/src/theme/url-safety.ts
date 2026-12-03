import { decodeHTMLStrict } from 'entities';

/** Return the canonical URL, or null for a destination with an unsupported scheme. */
export function safeLinkUrl(value: string): string | null {
  let previous: string;
  do {
    previous = value;
    value = decodeHTMLStrict(value.replace(/&#(?:([0-9]+)|x([a-f0-9]+));/gi, (entity, decimal, hex) => {
      const code = hex ? parseInt(hex, 16) : Number(decimal);
      return code < 32 || code === 127 ? '' : entity;
    })).replace(/[\u0000-\u001f\u007f]/g, '').replace(/^ +| +$/g, '');
  } while (value !== previous);

  const scheme = /^([a-z][a-z0-9+.-]*):/i.exec(value.replace(/ /g, ''))?.[1]?.toLowerCase();
  if (scheme && (!value.toLowerCase().startsWith(`${scheme}:`) || !['http', 'https', 'mailto', 'tel'].includes(scheme))) return null;
  return value;
}
