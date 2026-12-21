import { compose } from '../compose.js';
import { BlocksEngineError } from '../errors.js';
import { scanForInjection } from '../validate.js';
import type { RawConvertResult } from '../pool/types.js';
import type { ConversionContext } from '../types.js';
import { canonicalize } from './canonicalize.js';
import { rawConvert } from './raw-convert.js';

export { bootstrap } from './bootstrap.js';
export { canonicalize } from './canonicalize.js';
export type { CanonicalizeResult } from './canonicalize.js';
export { rawConvert } from './raw-convert.js';
export type { RawConvertResult } from '../pool/types.js';

export type ConvertContext = Partial<ConversionContext>;

export function convert(html: string, ctx?: ConvertContext): string {
  const raw: RawConvertResult = rawConvert(html);
  const conversionCtx: ConversionContext = {
    url: ctx?.url ?? '',
    ...(ctx?.mediaMap ? { mediaMap: ctx.mediaMap } : {}),
  };
  const blockMarkup =
    raw.html !== null && raw.wpHtmlResidue === 0
      ? raw.html
      : compose(html, conversionCtx, {});
  const result = canonicalize(blockMarkup).html;
  const violations = scanForInjection(result, true);
  if (violations.length) {
    throw new BlocksEngineError(violations.join('; '), {
      code: 'INJECTION_VECTORS_REMAIN',
      hint: 'Check the converted markup for unsafe HTML.',
    });
  }
  return result;
}
