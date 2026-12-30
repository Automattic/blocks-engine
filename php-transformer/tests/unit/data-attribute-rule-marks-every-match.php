<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Animate On Scroll shape: one data-attribute rule reaches a plain element and
// one with its own box geometry. Whichever form the compiled rule asks for,
// a class or the attribute, both blocks must still carry it.
$result = (new HtmlTransformer())->transform(
    '<style>[data-reveal][data-reveal][data-reveal-duration="1000"]{transition-duration:1s}.boxed{display:flex;width:400px}</style>'
    . '<main><div class="plain" data-reveal="fade" data-reveal-duration="1000"><p>One</p></div>'
    . '<section class="boxed" data-reveal="fade" data-reveal-duration="1000"><p>Two</p></section></main>',
    array()
)->toArray();
$css = implode("\n", array_column($result['assets'] ?? array(), 'content'));
if (!preg_match('/([^{}]*)\{transition-duration:1s\}/', $css, $rule)) {
    throw new RuntimeException('The authored transition duration is missing from the compiled CSS.');
}
foreach (array('plain', 'boxed') as $name) {
    preg_match('/<!-- wp:group (\{"className":"' . $name . '\b.*?\}) -->/', $result['serialized_blocks'], $block);
    $attributes = json_decode($block[1] ?? '', true, 512, JSON_THROW_ON_ERROR);
    $live = $attributes['metadata']['blocksEngineRuntimeAttributes'] ?? array();
    $reached = isset($live['data-reveal'], $live['data-reveal-duration'])
        && str_contains($rule[1], '[data-reveal-duration="1000"]');
    foreach (explode(' ', $attributes['className']) as $class) {
        $reached = $reached || preg_match('/\.' . preg_quote($class, '/') . '(?![\w-])/', $rule[1]);
    }
    if (!$reached) {
        throw new RuntimeException("The {$name} block is not reached by the compiled rule: {$rule[1]}");
    }
}
echo "data attribute rule marks every match: ok\n";
