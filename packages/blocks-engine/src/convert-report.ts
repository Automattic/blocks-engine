import { performance } from 'node:perf_hooks';

import { compose } from './compose.js';
import { BlocksEngineError } from './errors.js';
import { sanitize } from './sanitize.js';
import { scanForInjection } from './validate.js';
import { createWorker } from './pool/pool.js';
import { buildReport } from './report/findings.js';
import type { ConvertReport } from './report/schema.js';
import type { ConvertOptions } from './convert.js';
import type { ConversionContext } from './types.js';

function normalizeContext(ctx?: Partial<ConversionContext>): ConversionContext {
  return ctx?.mediaMap === undefined
    ? { url: ctx?.url ?? '' }
    : { url: ctx?.url ?? '', mediaMap: ctx.mediaMap };
}

/** Preserve attribute-free static groups without interpreting arbitrary source block directives. */
function isStaticGroupMarkup(html: string): boolean {
  if (!html.includes('<!-- wp:group -->')) return false;
  let depth = 0;
  let groups = 0;
  for (const [comment] of html.matchAll(/<!--[\s\S]*?-->/g)) {
    if (comment === '<!-- wp:group -->') {
      depth++;
      groups++;
    } else if (comment !== '<!-- /wp:group -->' || --depth < 0) {
      return false;
    }
  }
  return groups > 0 && depth === 0 && !scanForInjection(html, true).length;
}

export async function convertReport(
  html: string,
  ctx?: Partial<ConversionContext>,
  opts?: ConvertOptions,
): Promise<ConvertReport> {
  const fullCtx = normalizeContext(ctx);
  const injectedPool = opts?.pool;
  const ownsPool = injectedPool === undefined;
  const pool = injectedPool ?? createWorker();
  const startedAt = performance.now();

  try {
    const staticGroupMarkup = isStaticGroupMarkup(html);
    const source = staticGroupMarkup ? html : sanitize(html);
    const [raw] = staticGroupMarkup
      ? [{ html: source, wpHtmlResidue: 0 }]
      : await pool.rawConvert([source]);
    const rawConversionDegraded = raw.html === null && !Number.isFinite(raw.wpHtmlResidue);
    const blockMarkup =
      raw.html !== null && raw.wpHtmlResidue === 0 && !scanForInjection(raw.html, true).length
        ? raw.html
        : compose(source, fullCtx, {
            converters: opts?.converters,
            htmlFallback: opts?.htmlFallback,
          });
    const [fixed] = await pool.canonicalize([blockMarkup]);
    const violations = scanForInjection(fixed.html, true);
    if (violations.length) {
      throw new BlocksEngineError(violations.join('; '), {
        code: 'INJECTION_VECTORS_REMAIN',
        hint: 'Check the conversion callbacks for unsafe markup.',
      });
    }
    const fixResult = rawConversionDegraded ? { ...fixed, degraded: true } : fixed;
    const transformDurationMs = performance.now() - startedAt;

    return buildReport({
      inputHtml: html,
      blockMarkup: fixResult.html,
      fixResult,
      transformDurationMs,
    });
  } finally {
    if (ownsPool) {
      await pool.stop();
    }
  }
}
