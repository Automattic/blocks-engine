<?php
declare(strict_types=1);

/**
 * Restyle coverage counts a colour once, where it is set.
 *
 * Inline text that takes the colour around it, by `inherit`, by
 * `currentColor`, or by a variable nothing declares whose fallback is one of
 * them, follows its block. A variable that is declared somewhere stays a
 * literal: the element's own cascade may set it.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RestyleCoverage;

$check = static function (string $case, float $share, int $elements, string $attributes, string $inline, string $css): void {
    $markup = '<!-- wp:paragraph {"textColor":"ink"} --><p class="has-ink-color has-text-color"><mark ' . $attributes . '>All of the text</mark></p><!-- /wp:paragraph -->' . $inline;
    $coverage = RestyleCoverage::measure(array($markup), array(array('kind' => 'css', 'content' => $css)), false);
    if ($share !== $coverage['share'] || $elements !== $coverage['text_elements']) {
        fwrite(STDERR, "restyle-coverage-inherited-colour: {$case}: expected {$share} of {$elements}, got " . json_encode($coverage) . "\n");
        exit(1);
    }
};

$check('inherit in the style', 1.0, 1, 'style="color:inherit"', '', '');
$check('a variable nothing declares', 1.0, 1, 'class="rich"', '', '.rich{color:var(--host-color,currentColor)}');
$check('a variable another rule declares', 0.0, 1, 'class="rich"', '', '.rich{color:var(--host-color,currentColor)}.dark{--host-color:#fff}');
$check('a variable an inline style declares', 0.0, 1, 'class="rich"', '<!-- wp:group --><div class="wp-block-group" style="--host-color:#fff"></div><!-- /wp:group -->', '.rich{color:var(--host-color,currentColor)}');
$check('a colour of its own', 0.0, 1, 'style="color:#123456"', '', '');
$check('a preset WordPress declares', 1.0, 1, 'class="rich"', '', '.rich{color:var(--wp--preset--color--ink,#123456)}');

$inherited = '<!-- wp:group {"textColor":"ink"} --><div class="wp-block-group has-ink-color has-text-color"><!-- wp:paragraph {"style":{"color":{"text":"inherit"}}} --><p class="has-text-color" style="color:inherit">Text</p><!-- /wp:paragraph --></div><!-- /wp:group -->';
$coverage = RestyleCoverage::measure(array($inherited), array(), false);
if (1.0 !== $coverage['share'] || 1 !== $coverage['text_elements']) {
    fwrite(STDERR, 'restyle-coverage-inherited-colour: a block that inherits follows the block around it, got ' . json_encode($coverage) . "\n");
    exit(1);
}

echo "restyle-coverage-inherited-colour: ok\n";
