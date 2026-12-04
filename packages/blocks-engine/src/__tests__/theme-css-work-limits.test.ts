import { mkdtempSync, rmSync, truncateSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { buildAdminBarAccommodationCss } from '../theme/admin-bar-accommodation.js';
import { detectLayoutOffsetWrapper } from '../theme/layout-offset-wrapper.js';
import { buildRevealNeutralizerCss } from '../theme/reveal-neutralizer.js';
import { buildNavigationAnchorCompatCss, collectSourceAssets } from '../theme/source-assets.js';
import { collectCssSelectorTokens } from '../theme/source-css-signal.js';

describe('carried CSS work limits', () => {
  const scan: Array<[string, (css: string) => unknown]> = [
    ['admin bar', buildAdminBarAccommodationCss],
    ['layout offset', (css) => detectLayoutOffsetWrapper('<main class="wrapper">Text</main>', css)],
    ['reveal', (css) => buildRevealNeutralizerCss(css, ['<main class="wrapper">Text</main>'], 'querySelector(".wrapper")')],
    ['navigation', buildNavigationAnchorCompatCss],
    ['selector signals', collectCssSelectorTokens],
  ];
  it.each(scan)('ignores a long brace-free run in the %s scanner', (_label, visit) => {
    expect(visit('x'.repeat(2 * 1024 * 1024) + '}')).toEqual(visit(''));
  });

  it('omits a linked stylesheet over the byte limit without carrying stale fallback CSS', () => {
    const dir = mkdtempSync(join(tmpdir(), 'blocks-css-'));
    try {
      const large = join(dir, 'large.css');
      writeFileSync(large, '.not-carried { color: red }');
      truncateSync(large, 17 * 1024 * 1024);
      writeFileSync(join(dir, 'fallback.css'), '.stale { color: red }');
      const result = collectSourceAssets(dir, [{ relPath: 'index.html', html: '<link rel="stylesheet" href="large.css"><style>.kept{color:blue}</style>' }]);
      expect(result.cssFiles).toEqual([]);
      expect(result.css).toContain('.kept{color:blue}');
      expect(result.css).not.toContain('.not-carried');
      expect(result.css).not.toContain('.stale');
    } finally {
      rmSync(dir, { recursive: true, force: true });
    }
  });
});
