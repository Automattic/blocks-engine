<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlMarkupParser;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PostBlocks;

$failures = 0;
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        ++$failures;
        fwrite(STDERR, "FAIL: {$message}\n");
    }
};

// The full-parse behavior sourceAttributes() had before its leading-comment fast path.
$reference = static function (string $slice): array {
    foreach (HtmlMarkupParser::htmlMarkupNodes($slice) as $node) {
        if ('comment' !== ($node['kind'] ?? null)) {
            continue;
        }
        $attributes = BlockAttributes::decodeComment((string) ($node['content'] ?? ''));
        return is_array($attributes) ? $attributes : array();
    }
    return array();
};

$cases = array(
    'leading block comment' => '<!-- wp:group {"className":"x","style":{"color":{"text":"red"}}} --><div class="x"><p>Hi</p></div><!-- /wp:group -->',
    'leading whitespace then comment' => "  \n\t<!-- wp:heading {\"level\":3} --><h3>T</h3><!-- /wp:heading -->",
    'leading text then comment' => 'Posted on <!-- wp:post-date {"isLink":true} /--> by',
    'tag before first comment' => '<div class="a"><!-- wp:paragraph {"align":"center"} --><p>x</p><!-- /wp:paragraph --></div>',
    'unterminated comment' => '<!-- wp:group {"className":"x"} <div>never closed</div>',
    'non-block HTML comment first' => '<!-- just a note --><!-- wp:group {"className":"later"} --><div></div>',
    'empty slice' => '',
);
foreach ($cases as $label => $slice) {
    $expected = $reference($slice);
    $actual = PostBlocks::sourceAttributes($slice);
    $assert($expected === $actual, $label . ': expected ' . json_encode($expected) . ', got ' . json_encode($actual));
}
$assert(array('className' => 'x', 'style' => array('color' => array('text' => 'red'))) === PostBlocks::sourceAttributes($cases['leading block comment']), 'leading block comment decodes its attributes');

// Cost bound: a leading comment must not tokenize the subtree behind it.
$chunk = '<div class="wp-block-group sidebar"><ul class="widget"><li><a href="/post/">A sidebar link with some text</a></li></ul><p data-x="1">Paragraph <strong>bold</strong> copy.</p></div>';
$body = '';
while (strlen($body) < 500 * 1024) {
    $body = '<section class="nest">' . $body . $chunk . '</section>';
}
$slice = '<!-- wp:group {"className":"x"} -->' . $body . '<!-- /wp:group -->';
$started = microtime(true);
for ($i = 0; $i < 2000; ++$i) {
    $result = PostBlocks::sourceAttributes($slice);
}
$elapsed = microtime(true) - $started;
$assert(array('className' => 'x') === $result, 'large slice keeps its leading attributes');
$assert($elapsed < 1.0, sprintf('2000 calls on a %d byte slice took %.3fs (bound 1s)', strlen($slice), $elapsed));

if ($failures > 0) {
    exit(1);
}
printf("source-attributes-leading-comment: ok (%.3fs for 2000 calls on %d bytes)\n", $elapsed, strlen($slice));
