import { describe, expect, it } from 'vitest';

import { compose } from '../compose';

const ctx = { url: 'https://x.test/' };

describe('compose default htmlFallback injection guard', () => {
  it('removes a quote-adjacent event handler before preserving fallback HTML', () => {
    const output = compose('<img src="x"onerror="run()">', ctx, {});
    expect(output).toContain('<img src="x">');
    expect(output).not.toContain('onerror');
  });

  it('keeps clean unconvertible html in the coverage island', () => {
    const out = compose('<section><h2>Clean</h2><p>ok</p></section>', ctx, {});

    expect(out).toContain('metadata":{"name":"lib-coverage-island"}');
    expect(out).toContain('<section><h2>Clean</h2><p>ok</p></section>');
    expect(out).toContain('<!-- /wp:html -->');
  });
});
