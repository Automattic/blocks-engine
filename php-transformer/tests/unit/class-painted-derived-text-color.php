<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

/*
 * A full palette moves a tint of a palette colour to a derived custom
 * property. A block whose class paints that tint must still state it, so its
 * colour control shows and edits it, and recolouring a parent block does not
 * silently skip it. A state or media rule that changes the colour keeps the
 * colour in the stylesheet, which an inline value would mask.
 */
$failures = array();
$swatches = '';
$base = 'body{margin:0;color:#223038;background:#fbfaf7;font:16px/1.5 Georgia,serif}'
    . '.frame{display:grid;place-items:center;min-height:240px}'
    . '.tag{display:inline-flex;align-items:center;gap:8px;color:#2230389e;font-size:10px}'
    . '.note{color:#2230389e}';
foreach (array('b01e1e', '1eb05a', 'b0961e', '7a1eb0', '1e9ab0', 'b01e84', '5c7a00', 'e06010', '3a2f7d', '00695c', '8d6e63', 'c0ca33') as $index => $hex) {
    $base .= ".swatch-$index{color:#$hex}.panel-$index{background-color:#$hex}";
    $swatches .= str_repeat("<div class=\"panel-$index\"><p class=\"swatch-$index\">Swatch</p></div>", 4);
}
$body = '<h1>Welcome</h1><p>Some words about the place.</p><div class="frame"><div class="tag">'
    . '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path d="M12 3v18"/></svg><span>COVER</span><span>PICTURE</span></div></div>'
    . '<p class="note">Small print</p>' . $swatches;

/** @return array{0:array<string,mixed>,1:array<string,mixed>,2:array<string,string>,3:string} */
$compile = static function (string $css) use ($base, $body): array {
    $html = '<!doctype html><html><head><style>' . $base . $css . '</style></head><body><main>' . $body . '</main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
    $markup = $plan['pages'][0]['canonical_block_markup'];
    $theme = array();
    foreach ($plan['writes'] as $write) if ('theme.json' === $write['target_path']) $theme = json_decode((string) $write['payload']['data'], true);
    preg_match('/<!-- wp:group (\{"className":"tag [^>]*\}) -->\s*(<div[^>]*>)/', $markup, $group);
    preg_match('/<!-- wp:paragraph (\{"className":"note[^>]*\}) -->\s*(<p[^>]*>)/', $markup, $note);
    return array(
        array('group' => json_decode($group[1] ?? '[]', true), 'paragraph' => json_decode($note[1] ?? '[]', true)),
        array('group' => $group[2] ?? '', 'paragraph' => $note[2] ?? ''),
        $theme['settings']['custom']['color'] ?? array(),
        $markup,
    );
};

[$blocks, $tags, $derived, $markup] = $compile('');
$tint = array_key_first(array_filter($derived, static fn(string $value): bool => str_contains($value, '62%')));
if (null === $tint) $failures[] = 'The full palette must derive the tint as a custom property: ' . json_encode($derived);
$variable = 'var(--wp--custom--color--' . $tint . ')';
foreach (array('group', 'paragraph') as $name) {
    if (($blocks[$name]['style']['color']['text'] ?? null) !== $variable) $failures[] = "The $name must state its class tint: " . json_encode($blocks[$name]);
    if (!str_contains($tags[$name], 'has-text-color') || !str_contains($tags[$name], 'color:' . $variable)) $failures[] = "The $name must serialize its class tint: " . $tags[$name];
}

foreach (array(
    'a hover colour' => '.tag:hover,.note:hover{color:#b01e1e}',
    'a phone colour' => '@media(max-width:600px){.tag,.note{color:#b01e1e}}',
    'an important colour' => '.tag,.note{color:#2230389e!important}',
) as $case => $css) {
    [$blocks] = $compile($css);
    foreach (array('group', 'paragraph') as $name) {
        if (array() === $blocks[$name]) $failures[] = "$case: no $name found.";
        if (isset($blocks[$name]['style']['color']['text']) || isset($blocks[$name]['textColor'])) $failures[] = "$case: the $name must leave its colour to the stylesheet: " . json_encode($blocks[$name]);
    }
}

if (array() !== $failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "class-painted derived text colour: ok\n";
