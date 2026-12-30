<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\DeclarationAddressedClasses;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$identity = new DeclarationAddressedClasses();
$a = 'blocks-engine-control-aaaaaaaaaaaa-7';
$b = 'blocks-engine-control-bbbbbbbbbbbb-19';
$address = static function (string $marker, string $css, array $context = array()) use ($identity): string {
    return $identity->replacements(array(array('content' => str_replace('CONTROL', $marker, $css)) + $context))[$marker];
};
$base = '.CONTROL>.wp-block-button__link{COLOR: red; padding: 2px 4px;}';
foreach (array('control', 'native-button', 'richtext', 'semantic') as $kind) {
    $marker = str_replace('control', $kind, $a);
    $other = str_replace('control', $kind, $b);
    foreach (array(
        '.row>:is(:where(.CONTROL),:where(.OTHER))',
        '.fancybox.is-animated[aria-hidden=false]>:is(:where(.CONTROL):not(.be-c-0),:where(.OTHER):not(.be-c-0))',
        '.row>:where(.CONTROL,.OTHER)',
    ) as $selector) {
        // Only alternatives naming this control participate; shared wrappers,
        // guards and descendant surfaces still enter the signature.
        $single = str_replace(array(',:where(.OTHER):not(.be-c-0)', ',:where(.OTHER)', ',.OTHER'), '', $selector);
        $single = str_replace(array(':is(:where(.CONTROL))', ':is(:where(.CONTROL):not(.be-c-0))'), array(':where(.CONTROL)', ':where(.CONTROL):not(.be-c-0)'), $single);
        $grouped = str_replace('OTHER', $other, $selector);
        $assert($address($marker, '@media(min-width:700px){' . $single . '{opacity:.8}}') === $address($marker, '@media(min-width:700px){' . $grouped . '{opacity:.8}}'), 'Grouped marker alternatives do not include unrelated control bindings.');
    }
    $sheets = array(array('content' => '.' . $marker . '{color:red}'));
    $withSupport = array_merge($sheets, array(array('stylesheet_placement' => 'after-author', 'content' => '.' . $other . '{background:blue}', 'path' => 'route-local.css')));
    $assert($identity->replacements($sheets)[$marker] === $identity->replacements($withSupport)[$marker], 'Other controls\' page-local support assets do not affect identity.');
}
$bindings = array();
$markup = '';
foreach (array($a, $b) as $index => $marker) {
    $search = '<!-- wp:button --><div class="' . $marker . '">Shared</div><!-- /wp:button -->';
    $bindings[] = array('schema' => 'generic/block-binding/v1', 'search_block_markup' => $search, 'occurrence' => 1, 'position' => array('offset' => strlen($markup), 'length' => strlen($search), 'block_index' => $index));
    $markup .= $search;
}
$rebased = $identity->rewriteBindings($bindings, $markup, array($a => $b));
$assert(1 === $rebased[0]['occurrence'] && 2 === $rebased[1]['occurrence'], 'Coalescing identical controls rebases exact binding occurrences.');
$assert($rebased[1]['position']['offset'] === strlen($rebased[0]['search_block_markup']) && $rebased[1]['position']['length'] === strlen($rebased[1]['search_block_markup']), 'Binding positions address the final bytes even when provisional marker lengths differ.');
$assert($address($a, $base) === $address($b, '.CONTROL>.wp-block-button__link{color:red;padding:2px 4px}'), 'Page bindings and insignificant declaration syntax do not enter the address.');
$assert($address($a, '.CONTROL{color:red;padding:2px;opacity:.8}') === $address($b, '.CONTROL{opacity:.8;padding:2px;color:red}'), 'Independent declaration ordering is normalized.');
$assert($address($a, '.CONTROL{padding:2px;padding-left:4px}') !== $address($b, '.CONTROL{padding-left:4px;padding:2px}'), 'Shorthand and longhand ordering is retained.');
foreach (array(
    '.CONTROL>.wp-block-button__link{color:blue;padding:2px 4px}',
    '.CONTROL>.wp-block-button__link{color:red!important;padding:2px 4px}',
    '@media(min-width:700px){' . $base . '}',
    '@supports(display:grid){' . $base . '}',
    '@container card (width>700px){' . $base . '}',
    '@layer author{' . $base . '}',
    str_replace('>.wp-block-button__link', ':hover>.wp-block-button__link', $base),
    str_replace('>.wp-block-button__link', '', $base),
    $base . '.CONTROL{opacity:.5}',
) as $different) {
    $assert($address($a, $base) !== $address($b, $different), 'Different declarations, selector surfaces, states and conditions must not alias.');
}
$assert($address($a, $base) !== $address($b, $base, array('media' => 'print')), 'Link media conditions enter identity.');
$assert($address($a, $base) !== $address($b, $base, array('stylesheet_placement' => 'after-author')), 'Cascade placement enters identity.');
$packed = '.row>:is(:where(.CONTROL),:where(.' . $b . ')){color:red}';
$assert($address($a, $packed) !== $address($a, str_replace('color:red', 'color:blue', $packed)), 'Distinct declarations remain distinct after grouped-arm expansion.');
$assert($address($a, $packed . '.CONTROL{color:blue}') !== $address($a, $packed . '.CONTROL{color:blue}' . $packed), 'Expanded grouped rules retain A/B/A cascade order.');
$assert($address($a, '.row>:is(:where(.CONTROL),#strong){color:red}') !== $address($a, '.row>:where(.CONTROL){color:red}'), 'Non-equivalent alternatives retain their specificity-bearing context.');
$assert($address($a, $base) !== $address($b, $base, array('stylesheet_target' => 'editor')), 'Editor-only rules cannot alias frontend rules.');
$ab = '.CONTROL{color:red}.CONTROL{color:blue}';
$assert($address($a, $ab) !== $address($b, $ab . '.CONTROL{color:red}'), 'A/B/A cascade order is not deduplicated into A/B.');
$assert($address($a, '.CONTROL{--Case:"A;B";color:var(--Case)}') !== $address($b, '.CONTROL{--case:"A;B";color:var(--case)}'), 'Strings and case-sensitive custom properties survive normalization.');
// A carrier in a nested alternative list the compactor cannot expand (the
// outer list mixes specificities) keeps one address whatever its sibling
// alternatives are provisionally called, how many there are and where it sits
// among them, so identical controls on two routes publish one class instead
// of one per route. Siblings that decide which elements match (under
// `:not()`/`:has()`) and carriers in its own branch keep their names.
$nested = static fn (string ...$siblings): string => '.page :is(.panel[hidden],#menu,.dm-active>:is(' . implode(',', array_map(static fn (string $sibling): string => $sibling === 'CONTROL' ? ':where(.CONTROL):not(.be-c-0)' : ':where(.' . $sibling . '):not(.be-c-0)', $siblings)) . ')){display:none}';
$first = 'blocks-engine-control-111111111111-0';
$second = 'blocks-engine-control-222222222222-3';
$third = 'blocks-engine-control-333333333333-1';
$assert($address($a, $nested($first, 'CONTROL')) === $address($a, $nested($second, 'CONTROL')), 'Sibling alternatives\' provisional names do not enter a carrier\'s address.');
$assert($address($a, $nested($first, 'CONTROL')) === $address($a, $nested('CONTROL', $second, $third)), 'Sibling alternatives\' count and order do not enter a carrier\'s address.');
$semantic = 'blocks-engine-semantic-111111111111-0';
$assert($address($a, $nested($first, 'CONTROL')) === $address($a, $nested($semantic, 'CONTROL')), 'A weighable sibling contributes specificity, not carrier kind.');
$unweighable = static fn (string $peer): string => '.page :is(#menu,.CONTROL,:lang(en).' . $peer . '){display:none}';
$assert($address($a, $unweighable($first)) === $address($a, $unweighable($second)), 'Fallback ignores sibling carriers\' provisional names.');
$assert($address($a, $unweighable($first)) !== $address($a, $unweighable($semantic)), 'Fallback retains sibling carrier kind when specificity cannot be read.');
$assert($address($a, '.page :is(.x,:is(.' . $first . ',.CONTROL)){color:red}') !== $address($a, '.page :is(#x,:is(.' . $first . ',.CONTROL)){color:red}'), 'A heavier non-carrier sibling changes the address.');
$assert($address($a, '.page :is(#x,:is(#inner,.CONTROL)){color:red}') === $address($a, '.page :is(#y,:is(#inner,.CONTROL)){color:red}'), 'An inner list\'s reduced identity does not prevent weighing the enclosing list.');
$assert($address($a, '.page:where(.CONTROL,#x){color:red}') === $address($a, '.page:where(.CONTROL,.y){color:red}'), 'Siblings under :where() do not contribute specificity.');
foreach (array(
    static fn (string $peer): string => '.page :is(#menu,.' . $peer . ' .CONTROL){display:none}',
    static fn (string $peer): string => '.page :is(#menu,.CONTROL.' . $peer . '){display:none}',
    static fn (string $peer): string => '.page :is(#menu,.CONTROL:not(.x,.' . $peer . ')){display:none}',
    static fn (string $peer): string => '.page :is(#menu,.x:not(:is(.CONTROL,.' . $peer . '))){display:none}',
    static fn (string $peer): string => '.page :is(#menu,.CONTROL:has(>.x,>.' . $peer . ')){display:none}',
) as $branch) {
    $assert($address($a, $branch($first)) !== $address($a, $branch($second)), 'Carriers that decide which elements match keep their names in the address.');
}
$map = $identity->replacements(array(array('content' => '.' . $a . '{color:red}')));
$content = '.' . $a . '{color:red}';
$path = 'assets/css/test-' . substr(hash('sha256', $content), 0, 16) . '.css';
$original = array('source' => 'engine-support', 'source_path' => '', 'kind' => 'css', 'path' => $path, 'target_path' => $path, 'content' => $content, 'hash' => hash('sha256', $content), 'source_hash' => hash('sha256', $content), 'bytes' => strlen($content));
$map += $identity->assetPathReplacements(array($path => $original), $map);
$rewritten = $identity->rewrite(array('blocks' => array('stylesheet' => $path), 'stylesheets' => array(array('path' => $path)), 'assets' => array($path => $original)), $map);
$asset = current($rewritten['assets']);
$assert(array_key_first($rewritten['assets']) === $asset['path'] && $rewritten['blocks']['stylesheet'] === $asset['path'] && $rewritten['stylesheets'][0]['path'] === $asset['path'] && $asset['target_path'] === $asset['path'], 'Asset registry keys, block and stylesheet references follow the final path.');
$assert($asset['hash'] === hash('sha256', $asset['content']) && $asset['source_hash'] === $asset['hash'] && $asset['bytes'] === strlen($asset['content']), 'Asset integrity metadata follows rewritten content.');
$assert(str_contains($asset['path'], substr($asset['hash'], 0, 16)), 'Generated stylesheet paths remain content addressed.');
// A large compilation carries many unrelated marker replacements alongside
// deeply nested scalar facts. The same partitioned map must reach every leaf.
$largeMap = $map;
$largeFacts = array();
for ($i = 0; $i < 2000; ++$i) {
    $marker = 'blocks-engine-control-' . substr(hash('sha256', (string) $i), 0, 12) . '-0';
    $largeMap[$marker] = $a;
    $largeFacts[] = array('attrs' => array('className' => $marker, 'stylesheet' => $path, 'label' => 'Unchanged'));
}
$largeResult = $identity->rewrite($largeFacts, $largeMap);
foreach ($largeResult as $fact) {
    $assert($a === $fact['attrs']['className'] && $map[$path] === $fact['attrs']['stylesheet'] && 'Unchanged' === $fact['attrs']['label'], 'Nested facts share marker and path replacements without rewriting replacement values twice.');
}
// Repeated carriers under one positional author rule share one address, so the
// rule keeps one arm; a carrier any other rule reaches keeps its own. Markup
// follows, including a carrier inside JSON-escaped label HTML.
[$first, $second, $third] = array_map(static fn (string $seed): string => 'blocks-engine-semantic-' . str_repeat($seed, 12) . '-0', array('a', 'b', 'c'));
$sheet = ':where(.' . $first . ',.' . $second . ',.' . $third . '){margin-top:0}.' . $third . '{color:red}';
$map = $identity->replacements(array(array('content' => $sheet)));
$assert($map[$first] === $map[$second] && $map[$first] !== $map[$third], 'Carriers coalesce exactly when every rule reaching them agrees.');
$label = '{"label":"Gallery \u003cspan class=\u0022' . $second . '\u0022\u003e"}';
$assert(str_contains((string) $identity->rewrite($label, $map), '\u0022' . $map[$first] . '\u0022'), 'A carrier inside JSON-escaped label HTML follows its address.');
// Attribute identity must not freeze a captured runtime class condition.
foreach (array('.on', ':is(.on,.alt)', ':where(.on,.alt)', ':not(.off)') as $condition) {
$result = (new \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' =>
    '<html><head><style>.card{width:200px;height:120px}[data-fx^=zoom][data-fx^=zoom]{opacity:0}[data-fx^=zoom][data-fx^=zoom]' . $condition . '{opacity:1;transform:none}</style></head><body>'
    . '<main><div class="card on" data-fx="zoom-out" data-blocks-engine-capture-viewport-entrance="'
    . htmlspecialchars(json_encode(array('attributes' => array('class' => array('before' => 'card', 'after' => 'card on')), 'rootMargin' => '0px', 'threshold' => array(0), 'repeat' => true), JSON_THROW_ON_ERROR), ENT_QUOTES)
    . '"><h1>Reveal</h1></div></main></body></html>',
)))->toArray()['source_reports']['wordpress_site_plan'];
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
// The after pose names the marker and its condition in one compound,
// whichever of them pays the rule's weight outside `:where()`.
$poses = preg_match_all('/(?:^|})([^{}]*)\{opacity:1/', $css, $after) ? $after[1] : array();
$assert(array() !== $poses && array() === array_filter($poses, static fn (string $selector): bool => 1 !== preg_match('/\.blocks-engine-attribute-[a-f0-9]{12}-0(?:[^\s>+~,]*?)' . preg_quote($condition, '/') . '/', $selector)), 'Attribute markers retain runtime class conditions rather than publishing an unconditional after pose.');
}
$result = (new \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' =>
    '<html><head><style>[data-fx^=fade][data-fx^=fade]{transform:translate3d(-100px,0,0)}[data-fx^=fade][data-fx^=fade].on{opacity:1;transform:none}</style></head><body><main><h1>Reveal</h1><img class="pic on" data-fx="fade-right" width="200" height="120" src="data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aD1sAAAAASUVORK5CYII="></main></body></html>',
)))->toArray()['source_reports']['wordpress_site_plan'];
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$assert(1 === preg_match('/:where\(\.blocks-engine-attribute-[a-f0-9]{12}-0\.on\)\.wp-block-image\s*>\s*img/', $css)
    && 1 === preg_match('/:where\(\.blocks-engine-attribute-[a-f0-9]{12}-0\.on\)\.wp-block-image\s*>\s*a\s*>\s*img/', $css), 'Image leaf arms retain the runtime class condition on their marker carrier.');
echo "declaration-addressed-classes unit passed\n";
