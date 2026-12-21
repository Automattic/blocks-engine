import { describe, expect, it } from 'vitest';

import { sanitize } from '../sanitize';

describe('sanitize', () => {
  it.each([
    ['<iframe srcdoc="&lt;p&gt;embedded&lt;/p&gt;"></iframe>', 'srcdoc'],
    ['<form action="data:text/html,unsafe"><button>Go</button></form>', 'action='],
    ['<a href="JaVa&#9;ScRiPt&colon;unsafe">Link</a>', 'href='],
    ['<svg><a xlink:href="java\nscript:unsafe">Link</a></svg>', 'href='],
    ['<img srcset="/safe.png 1x, javascript:unsafe 2x">', 'srcset='],
    ['<iframe><!-- wp:example /--></iframe>', '<!--'],
    ['<div title="<!-- wp:example /-->">Text</div>', '<!--'],
    ['<xmp><!-- wp:example /--></xmp>', '<!--'],
  ])('sanitizes %s without creating more active markup', (source, removed) => {
    const output = sanitize(source);
    expect(output).not.toContain(removed);
    expect(sanitize(output)).toBe(output);
  });
  it('strips active content and inline event handlers while preserving real content', () => {
    const dirty =
      '<section onload="track()">' +
      '<script>evil()</script>' +
      '<style>.x{color:red}</style>' +
      '<img src="/u/a.jpg" onerror="steal()"/>' +
      '<?php echo "x"; ?>' +
      '<!-- wp:html -->noise<!-- /wp:html -->' +
      '<p>Real copy</p>' +
      '</section>';
    const out = sanitize(dirty);

    expect(out).not.toMatch(/<script/i);
    expect(out).not.toMatch(/<style/i);
    expect(out).not.toMatch(/on\w+\s*=/i);
    expect(out).not.toContain('<?php');
    expect(out).not.toContain('<!--');
    expect(out).toContain('<p>Real copy</p>');
    expect(out).toContain('<img src="/u/a.jpg"');
  });

  it('handles deeply nested markup without exhausting the stack', () => {
    const nested = '<div>'.repeat(20000) + '<p>Copy</p>';
    expect(sanitize(nested)).toBe(nested);
    expect(sanitize(nested + '<img src="x" onerror="y">')).not.toContain('onerror');
  });

  it('removes residual script/style and php open tags', () => {
    expect(sanitize('<script>oops<p>copy</p><style>x')).toBe('');
    expect(sanitize('<?php echo "x"; ?><p>copy</p><?')).toBe('<p>copy</p>');
  });
});
