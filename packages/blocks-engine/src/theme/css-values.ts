const NUMBER = '[+-]?(?:[0-9]*\\.[0-9]+|[0-9]+)(?:e[+-]?[0-9]+)?';
const SPACE = '[\\t\\n\\f\\r ]';
const WS = `${SPACE}*`;
const PERCENT = `${NUMBER}%`;
const CHANNEL = `${NUMBER}%?`;
const COMMA = `${WS},${WS}`;

function legacyTriple(channel: string): string {
  return `${channel}${COMMA}${channel}${COMMA}${channel}`;
}

function functionalArgs(legacy: string, modern: string): string {
  return `(?:${legacy}(?:${COMMA}${CHANNEL})?|${modern}(?:${WS}/${WS}${CHANNEL})?)`;
}

const RGB = functionalArgs(
  `(?:${legacyTriple(NUMBER)}|${legacyTriple(PERCENT)})`,
  `${CHANNEL}${SPACE}+${CHANNEL}${SPACE}+${CHANNEL}`
);
const HUE = `${NUMBER}(?:deg|grad|rad|turn)?`;
const HSL = functionalArgs(
  `${HUE}${COMMA}${PERCENT}${COMMA}${PERCENT}`,
  `${HUE}${SPACE}+${PERCENT}${SPACE}+${PERCENT}`
);
const COLOR = new RegExp(
  `^(?:#(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})|rgba?\\(${WS}${RGB}${WS}\\)|hsla?\\(${WS}${HSL}${WS}\\))$`,
  'i'
);

export function parsePaletteColor(value: string): string | null {
  const color = value.replace(/^[\t\n\f\r ]+|[\t\n\f\r ]+$/g, '');
  if (!COLOR.test(color)) return null;
  return color.startsWith('#') ? color.toLowerCase() : color.replace(/[\t\n\f\r ]+/g, ' ');
}

export function quoteCssString(value: string): string {
  return `"${value.replace(/[\x00-\x1f\x7f-\x9f<>"\\]/g, (char) =>
    char === '"' || char === '\\' ? `\\${char}` : `\\${char.charCodeAt(0).toString(16)} `
  )}"`;
}

// A font stack is a comma-separated list of strings or identifier sequences.
const ESCAPE = String.raw`\\(?:[0-9a-fA-F]{1,6} ?|[^0-9a-fA-F])`;
const IDENT_START = String.raw`(?:[a-zA-Z_\u0080-\uFFFF]|${ESCAPE})`;
const IDENT = String.raw`(?:--|-?${IDENT_START})(?:[a-zA-Z0-9_\-\u0080-\uFFFF]|${ESCAPE})*`;
const QUOTED = String.raw`"(?:[^"\\]|${ESCAPE})*"|'(?:[^'\\]|${ESCAPE})*'`;
const FONT_TOKEN = new RegExp(`(${QUOTED})|(${IDENT})|( +)|(,)`, 'y');

export function isFontFamilyStack(value: string): boolean {
  if (/[\x00-\x1f\x7f-\x9f<>]/.test(value)) return false;
  let family: 'string' | 'ident' | undefined;
  let space = false;
  for (let offset = 0; offset < value.length;) {
    FONT_TOKEN.lastIndex = offset;
    const token = FONT_TOKEN.exec(value);
    if (!token) return false;
    offset = FONT_TOKEN.lastIndex;
    if (token[3]) {
      space = true;
    } else if (token[4]) {
      if (!family) return false;
      family = undefined;
    } else {
      if (family && (family !== 'ident' || !space || !token[2])) return false;
      family = token[1] ? 'string' : 'ident';
      space = false;
    }
  }
  return family !== undefined;
}
