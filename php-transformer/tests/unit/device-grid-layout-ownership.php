<?php
declare(strict_types=1);

// Core's grid layout holds on every device: its container rule keeps
// `display:grid`, the tracks and `container-type:inline-size`. A box that
// another captured device lays out differently must therefore keep its grid in
// CSS, where the device's own classes and inline style can replace it. As a
// core grid in a flex row it collapsed to no width on that device.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$auto = 'display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr))';
$equal = 'display:grid;grid-template-columns:repeat(3,1fr)';
$failures = array();
foreach (array(
    'inline grid the phone drops' => array('style="' . $auto . '"', array('class' => 'stack', 'style' => 'margin:0'), false),
    'equal columns the phone drops' => array('style="' . $equal . '"', array('class' => 'stack', 'style' => ''), false),
    'inline tracks the phone changes' => array('style="' . $equal . '"', array('class' => 'cards', 'style' => 'display:grid;grid-template-columns:repeat(2,1fr)'), false),
    'class grid the phone swaps for a column' => array('', array('class' => 'stack', 'style' => null), false),
    'phone that only changes the colour' => array('style="' . $auto . '"', array('class' => 'cards quiet', 'style' => $auto), true),
    'no other device' => array('style="' . $auto . '"', null, true),
    // A custom element that captured interactions address stays a box of its own.
    'custom element the phone lays out as a column' => array('style="' . $auto . '"', array('class' => 'stack', 'style' => 'margin:0'), false, 'card-grid'),
    'custom element with no other device' => array('style="' . $auto . '"', null, true, 'card-grid'),
    'custom element with tracks core cannot state' => array('style="display:grid;grid-template-columns:1fr 2fr"', null, false, 'card-grid'),
) as $case => $row) {
    [$style, $phone, $native] = $row;
    $tag = $row[3] ?? 'div';
    $evidence = '';
    if (null !== $phone) {
        $evidence = ' data-blocks-engine-capture-device-class="' . htmlspecialchars((string) json_encode(array('desktop' => 'cards', 'mobile' => $phone['class'])), ENT_QUOTES) . '"';
        if (null !== $phone['style']) $evidence .= ' data-blocks-engine-capture-device-inline="' . htmlspecialchars((string) json_encode(array('mobile' => $phone['style'])), ENT_QUOTES) . '"';
    }
    $cards = str_repeat('<div class="card"><h2>Card</h2><p>Words about it.</p></div>', 3);
    $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Cards</title><link rel="stylesheet" href="site.css"></head><body><main><div class="row"><' . $tag . ' class="cards" ' . $style . $evidence . ('div' === $tag ? '' : ' data-blocks-engine-capture-interaction-host=""') . '>' . $cards . '</' . $tag . '></div></main></body></html>';
    $css = '.row{display:flex}.stack{display:flex;flex-direction:column}.quiet{color:#777}.card{padding:12px}' . ('' === $style ? '.cards{' . $equal . '}' : '');
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html, 'site.css' => $css)))->toWordPressSitePlanView()['wordpress_site_plan'];
    $markup = implode('', array_column($plan['pages'], 'canonical_block_markup'));
    $sheet = implode("\n", array_column(array_filter($plan['assets'], static fn(array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
    $found = preg_match('/<!-- wp:group (\{"className":"cards[^>]*\}) -->/', $markup, $match);
    $attrs = $found ? json_decode($match[1], true) : array();
    // A core grid without tracks still draws core's default ones.
    $ok = 1 === $found && ($native ? array('type', 'minimumColumnWidth') === array_keys($attrs['layout'] ?? array()) : !isset($attrs['layout']));
    // The desktop keeps its grid, from a rule the phone's selection turns off.
    if ($ok && !$native && '' !== $style) {
        $ok = 1 === preg_match('/be-inline-geometry-[0-9a-f]+/', $attrs['className'], $carrier)
            && 1 === preg_match('/\.' . $carrier[0] . '[^{]*\{[^}]*grid-template-columns:/', $sheet);
    }
    echo $case . ': ' . ($ok ? 'ok' : 'FAIL') . "\n";
    if (!$ok) $failures[] = $case . ': ' . ($match[1] ?? substr($markup, 0, 600));
}
foreach ($failures as $failure) fwrite(STDERR, 'FAIL: ' . $failure . "\n");
exit(array() === $failures ? 0 : 1);
