<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$failures = array();
$assert = static function (bool $condition, string $message) use (&$failures): void { if (! $condition) $failures[] = $message; };

// Core renders `<nav><ol><li><a>` with no source class below its wrapper, so
// the rules written for a trail's items must address Core's own parts.
$compile = static function (string $html): array {
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => '<main><h1>Home</h1></main>',
        'goods/lamps/index.html' => $html,
    )))->toArray()['source_reports']['wordpress_site_plan'];
    WordPressSitePlan::assertValid($plan);
    $page = array_column($plan['pages'], null, 'source_path')['goods/lamps/index.html'];
    $collect = static function (array $blocks) use (&$collect): array {
        $found = array();
        foreach ($blocks as $block) {
            if ('core/breadcrumbs' === ($block['blockName'] ?? '')) $found[] = $block['attrs'];
            $found = array_merge($found, $collect($block['innerBlocks'] ?? array()));
        }
        return $found;
    };
    $css = '';
    foreach ($plan['writes'] as $write) {
        if (str_ends_with($write['target_path'], '.css') && ! str_contains($write['target_path'], 'editor')) $css .= "\n" . ($write['payload']['data'] ?? '');
    }
    return array($page, $collect((new Runtime())->parseBlocks($page['canonical_block_markup'])), $css);
};
// Whether a rule for one of Core's parts carries a declaration.
$paints = static fn (string $css, string $part, string $declaration): bool =>
    1 === preg_match('/' . preg_quote('.wp-block-breadcrumbs ' . $part, '/') . '(?![>\w])(?::where\(:not\([^)]*\)\))?(?::not\([^)]*\))*(?:,[^{}]*)?\{[^}]*' . $declaration . '/', $css);

$html = (string) file_get_contents(dirname(__DIR__) . '/fixtures/breadcrumb-item-rules/index.html');
[$page, $trails, $css] = $compile($html);
$middle = 'li:not(:first-child):not(:last-child)';

$assert(2 === count($trails), 'Each source trail stays one editable core/breadcrumbs block.');
foreach (array('li:first-child', $middle, 'li:last-child') as $part) {
    $assert($paints($css, $part, 'font-size:[^;}]*(?:12px|\.75rem)'), "The item typography addresses Core's {$part}.");
}
$assert($paints($css, 'li:first-child>a', 'color:'), "The link rule addresses Core's link.");
$assert($paints($css, 'li:last-child', 'color:[^;}]*#8a8a8a'), "The current item's rule addresses Core's last item.");
$assert(1 === preg_match('/\.wp-block-breadcrumbs li:last-child[^{},]*::before[^{}]*\{[^}]*background:#ccc/', $css), 'The separator the source paints is drawn on Core\'s item.');
foreach ($trails as $attributes) {
    $assert(! isset($attributes['separator']), 'A separator character the author overrode is not restored as text.');
    $assert(! isset($attributes['style']['spacing']), "The list's padding is painted once, on Core's list.");
    $assert(! in_array('breadcrumb', explode(' ', (string) ($attributes['className'] ?? '')), true), "The list's class stays off Core's wrapper, where its box would paint again.");
}
$assert(1 === preg_match('/blocks-engine-breadcrumb-source-separator ol li::after\{content:none/', $css), "Core's own separator character is off when the source paints its own.");
$assert(array('Home', 'Goods', 'Lamps') === array_column($page['metadata']['commerce_breadcrumb_trail'] ?? array(), 'label'), 'A trail drawn once per viewport is still one trail.');

// A separator character maps to Core's attribute and is not also generated.
[, $trails, $css] = $compile(str_replace('content:"";width:20px;height:16px;background:#ccc', 'content:">"', $html));
$assert('>' === ($trails[0]['separator'] ?? null), 'The separator character that wins the cascade maps to the block attribute.');
$assert(! str_contains((string) ($trails[0]['className'] ?? ''), 'blocks-engine-breadcrumb-source-separator')
    && str_contains($css, '.wp-block-breadcrumbs:not(.blocks-engine-breadcrumb-source-separator) ol li::before{content:none!important}'), 'A separator the block attribute draws is not generated a second time.');

if (array() !== $failures) {
    fwrite(STDERR, "FAIL breadcrumb-item-rules:\n - " . implode("\n - ", array_unique($failures)) . "\n");
    exit(1);
}
echo "breadcrumb-item-rules: ok\n";
