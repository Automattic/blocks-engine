import { decodeHTMLStrict } from 'entities';

const stripControls = (value: string): string => value.replace(/[\u0000-\u001f\u007f]/g, '').replace(/^ +| +$/g, '');

function allowsScheme(value: string): boolean {
  const scheme = /^([a-z][a-z0-9+.-]*):/i.exec(value.replace(/ /g, ''))?.[1]?.toLowerCase();
  return !scheme || (value.toLowerCase().startsWith(`${scheme}:`) && ['http', 'https', 'mailto', 'tel'].includes(scheme));
}

/** Check literal and decoded spellings without rewriting the path or query. */
export function safeLinkUrl(value: string): string | null {
  const original = stripControls(value);
  value = original;
  let previous: string;
  do {
    previous = value;
    value = stripControls(decodeHTMLStrict(value.replace(/&#(?:([0-9]+)|x([a-f0-9]+));/gi, (entity, decimal, hex) => {
      const code = hex ? parseInt(hex, 16) : Number(decimal);
      return code < 32 || code === 127 ? '' : entity;
    })));
  } while (value !== previous);

  return allowsScheme(original) && allowsScheme(value) ? original : null;
}
