<?php
declare(strict_types=1);

/**
 * A transparent custom element whose sole child is a `<p>` or `<pre>` keeps
 * that child as its own text block. Retaining the phrasing-only element as a
 * layout-shell wrapper around its inline runs saves block paragraphs inside
 * the source `<p>`, which the HTML parser breaks apart: the runs are hoisted
 * under the host, split across lines, and `.host > *` author rules projected
 * through the synthetic paragraphs reach the inline `<strong>` runs (#8570).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$passes   = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $condition ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ( '' !== $detail ? ' - ' . $detail : '' ) . PHP_EOL);
};

$cssOf = static function (array $result): string {
    $css = '';
    foreach ( $result['assets'] ?? array() as $asset ) {
        if ( 'css' === ( $asset['kind'] ?? '' ) ) {
            $css .= "\n" . (string) ( $asset['content'] ?? '' );
        }
    }

    return $css;
};

$result = ( new HtmlTransformer() )->transform(
    '<style>.slide,.slide>*{font-weight:var(--slide-weight)}</style>'
    . '<x-slide class="slide" style="--slide-weight:400"><p class="slide__text">'
    . "\n  <strong>First run</strong> <strong>Second run.</strong>\n</p></x-slide>"
)->toArray();
$markup = (string) ( $result['serialized_blocks'] ?? '' );
$css    = $cssOf($result);

$assert(
    1 === substr_count($markup, '<!-- wp:paragraph')
        && 1 === preg_match('/<p class="slide__text"><strong>First run<\/strong> <strong>Second run\.<\/strong><\/p>/', $markup),
    'the sole paragraph child converts as one paragraph that keeps its class and inline runs',
    $markup
);
$assert(
    ! str_contains($markup, '"tagName":"p"') && ! str_contains($markup, 'blocks-engine-synthetic-paragraph'),
    'the paragraph is not a layout-shell wrapper around synthetic paragraphs',
    $markup
);
$assert(
    0 === preg_match('/<p\b[^>]*>(?:(?!<\/p>).)*<p\b/s', $markup),
    'no block paragraph is saved inside a source paragraph',
    $markup
);
$assert(
    ! str_contains($css, ':where(.blocks-engine-synthetic-paragraph) > *'),
    'host child rules are not projected onto the inline runs',
    $css
);

$pre = ( new HtmlTransformer() )->transform(
    '<x-code class="code"><pre class="code__body">a  b</pre></x-code>'
)->toArray();
$preMarkup = (string) ( $pre['serialized_blocks'] ?? '' );
$assert(
    str_contains($preMarkup, '<!-- wp:preformatted')
        && ! str_contains($preMarkup, '"tagName":"pre"')
        && ! str_contains($preMarkup, 'blocks-engine-synthetic-paragraph'),
    'a sole pre child stays preformatted text instead of a wrapper around a paragraph',
    $preMarkup
);

$div = ( new HtmlTransformer() )->transform(
    '<x-card class="card"><div class="card__body"><p>Body</p></div></x-card>'
)->toArray();
$divMarkup = (string) ( $div['serialized_blocks'] ?? '' );
$assert(
    str_contains($divMarkup, 'card__body') && str_contains($divMarkup, '<p>Body</p>'),
    'a structural div child still lowers as a wrapper',
    $divMarkup
);

foreach ( array( $result, $pre, $div ) as $case ) {
    $assert(
        'pass' === ( $case['source_reports']['wp_block_validity']['status'] ?? '' ),
        'the output remains editor-valid'
    );
}

if ( $failures > 0 ) {
    fwrite(STDERR, sprintf('%d failure(s), %d pass(es)' . PHP_EOL, $failures, $passes));
    exit(1);
}

echo sprintf('transparent-custom-element-paragraph-child: %d passed' . PHP_EOL, $passes);
