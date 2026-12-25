<?php
declare(strict_types=1);

/**
 * A source that writes one paused entrance rule per element gets one repair
 * rule per element, each repeating the guard that leaves replayed entrances
 * alone. The guard quotes JSON, so its braces stand inside the selector; a
 * page with many entrances shipped the whole guard with each of them
 * (Automattic/blocks-engine#8416, theme_css_weight). The delivered sheet
 * spells it once per animation, and still selects the same elements with the
 * same weight.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$count = 12;
$css = '@keyframes rise{from{opacity:0}}';
$main = '';
$evidence = htmlspecialchars((string) json_encode(array('attributes' => array('data-motion-enter' => array(null, 'done')), 'threshold' => array(0), 'cssAnimations' => array(array('name' => 'rise')))), ENT_QUOTES);
for ($i = 0; $i < $count; ++$i) {
    $css .= '#loaf-' . $i . ':not([data-motion-enter="done"]){animation:rise 1s paused both}';
    $main .= '<div id="loaf-' . $i . '" data-blocks-engine-capture-viewport-entrance="' . $evidence . '"><p>Loaf ' . $i . '</p></div>';
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<!doctype html><html><head><title>Loaves</title><link rel="stylesheet" href="site.css"></head><body><main>' . $main . '</main></body></html>',
    'site.css' => $css,
)))->toWordPressSitePlanView()['wordpress_site_plan'];

$guards = $repairs = 0;
$settled = $weights = array();
foreach ($plan['assets'] as $asset) {
    if ('css' !== $asset['kind'] || 'editor' === ($asset['stylesheet_target'] ?? 'both')) continue;
    $guards += substr_count((string) $asset['content'], '"cssAnimations":');
    (new CssStylesheetTransformer())->visitStyleRules((string) $asset['content'], static function (string $prelude, string $body) use (&$settled, &$weights, &$repairs, $count): void {
        if (!str_contains($prelude, '"cssAnimations":')) return;
        ++$repairs;
        foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm) {
            $parsed = CssSelectorMatcher::parse(trim($arm));
            $weights[implode(',', CssSelectorMatcher::specificityCounts($parsed))] = true;
            for ($i = 0; $i < $count; ++$i) if (preg_match('/#loaf-' . $i . '(?!\d)/', $arm)) $settled[$i] = $body;
        }
    });
}
$assert($count === count($settled), 'Every paused entrance keeps its repair: ' . json_encode($settled));
$assert(1 === count(array_unique($settled)) && str_contains((string) reset($settled), 'animation:none!important'), 'The repair is unchanged: ' . json_encode($settled));
$assert(1 === count($weights) && str_starts_with((string) array_key_first($weights), '1,'), 'Every repair weighs what its own rule weighed: ' . json_encode($weights));
$assert(1 === $repairs && 1 === $guards, "Subjects of one animation share its guard; {$guards} guards in {$repairs} rules for {$count} elements.");

// Only neighbours fold, and only where weight and validity stay the same.
$guard = ':not([data-state*=\'"pose":{\'])';
$fold = static fn (string $css): string => (new CssStylesheetTransformer())->foldGuardedSubjects($css);
$same = static fn (string $css, string $why) => $assert($css === $fold($css), $why . ': ' . $fold($css));
$assert(':root :is(#a,.x,#b)' . $guard . '{opacity:1}' === $fold(':root :is(#a,.x)' . $guard . '{opacity:1}:root #b' . $guard . '{opacity:1}'), 'Subjects of one weight share the guard: ' . $fold(':root :is(#a,.x)' . $guard . '{opacity:1}:root #b' . $guard . '{opacity:1}'));
$same(':root #a' . $guard . '{opacity:1}:root .b' . $guard . '{opacity:1}', 'A lighter subject stays apart');
$same(':root #a' . $guard . '{opacity:1}.c{opacity:0}:root #b' . $guard . '{opacity:1}', 'No rule crosses another');
$same('@media print{#a' . $guard . '{opacity:1}}#b' . $guard . '{opacity:1}', 'Conditions stay apart');
$same('#a:unknown' . $guard . '{opacity:1}#b' . $guard . '{opacity:1}', 'An unknown pseudo-class invalidates only its own rule');

echo "Replayed entrance guard weight passed\n";
