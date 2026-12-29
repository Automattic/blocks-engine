<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

/*
 * A class painted in two colours (`.label` beside `.hero .label`) has no one
 * colour for the site plan to bind. Each paragraph, heading and list item must
 * still name the preset of the colour it renders itself, unless a state or
 * media rule changes that colour, which a preset class would mask. A list
 * coloured by a context rule (`.card ul`) names it once, for all its items.
 */
$failures = array();
$pages = static function (string $css, array $bodies): array {
    $files = array();
    foreach ($bodies as $path => $body) $files[$path] = '<!doctype html><html><head><style>' . $css . '</style></head><body><main>' . $body . '</main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    return array(implode('', array_column($plan['pages'], 'canonical_block_markup')), array_column($plan['theme']['design_system']['palette'], 'color', 'slug'));
};
/** The palette colour of the text block with this content; '' when it names none. */
$color = static function (array $compiled, string $text) use (&$failures): string {
    [$markup, $palette] = $compiled;
    if (1 !== preg_match('~<!-- wp:(?:paragraph|heading|list-item) (\{[^>]*\}) --><(?:p|h2|li)[^>]*>' . $text . '</~', $markup, $match)) {
        $failures[] = "No text block for $text: $markup";
        return '';
    }
    $attributes = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
    if (isset($attributes['style']['color']['text'])) return 'inline ' . $attributes['style']['color']['text'];
    return isset($attributes['textColor']) ? strtolower($palette[$attributes['textColor']] ?? 'unknown') : '';
};
/** The palette colour of the list whose first item has this content; '' when it names none. */
$listColor = static function (array $compiled, string $text) use (&$failures): string {
    [$markup, $palette] = $compiled;
    if (1 !== preg_match('~<!-- wp:list (?:(\{[^>]*\}) )?--><[uo]l[^>]*>\s*<!-- wp:list-item (?:\{[^>]*\} )?--><li[^>]*>' . $text . '\b~', $markup, $match)) {
        $failures[] = "No list starting with $text: $markup";
        return '';
    }
    $attributes = '' === ($match[1] ?? '') ? array() : json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
    $slug = $attributes['textColor'] ?? str_replace('var:preset|color|', '', $attributes['style']['color']['text'] ?? '');
    return '' === $slug ? '' : strtolower($palette[$slug] ?? 'unknown');
};

$css = '.label{color:#755421}.hero .label{color:#d2ad6d}';
$hero = '<section class="hero"><p class="label">Gold</p></section>';
$plain = '<section><p class="label">One</p><h2 class="label">Two</h2></section>';
$list = '<ul class="list"><li class="on">Current</li><li>Other</li></ul>';
$listAt = static fn (string $width, string $current): string => '@media(' . $width . '){.list li{color:#755421}.list li.on{color:' . $current . '}}';
$nested = '<section class="card"><ul><li>One</li><li>Two <a href="/more">more</a><ul><li>Deep</li></ul></li></ul></section>';
$inherited = 'body{color:#1b2c3d}.card li{color:#1b2c3d}';
$cases = array(
    'one document' => array($css, array('index.html' => $hero . $plain), array('Gold' => '#d2ad6d', 'One' => '#755421', 'Two' => '#755421')),
    'two documents' => array($css, array('index.html' => $hero, 'about.html' => $plain), array('Gold' => '#d2ad6d', 'One' => '#755421', 'Two' => '#755421')),
    'an inline colour beside the class colour' => array('.label{color:#755421}', array('index.html' => '<p class="label" style="color:#d2ad6d">Gold</p>' . $plain), array('Gold' => '#d2ad6d', 'One' => '#755421')),
    'a hover colour' => array($css . '.label:hover{color:#0000ff}', array('index.html' => $hero . $plain), array('Gold' => '', 'One' => '')),
    'a hover colour, two documents' => array($css . '.label:hover{color:#0000ff}', array('index.html' => $hero, 'about.html' => $plain), array('One' => '')),
    'a responsive base colour' => array($css . '@media(max-width:600px){.label{color:#0000ff}}', array('index.html' => $hero . $plain), array('One' => '')),
    'a responsive base colour, two documents' => array($css . '@media(max-width:600px){.label{color:#0000ff}}', array('index.html' => $hero, 'about.html' => $plain), array('One' => '')),
    'one colour from media rules that cover every width' => array('@media(max-width:576px){.hero .label{color:#d2ad6d}}@media(min-width:577px){.hero .label{color:#d2ad6d}}@media(min-width:900px){.hero .label{color:#d2ad6d}}', array('index.html' => $hero . $plain), array('Gold' => '#d2ad6d', 'One' => '')),
    'one colour from media rules that leave a gap' => array('@media(max-width:576px){.hero .label{color:#d2ad6d}}@media(min-width:900px){.hero .label{color:#d2ad6d}}', array('index.html' => $hero . $plain), array('Gold' => '')),
    'two colours from media rules that cover every width' => array('@media(max-width:576px){.hero .label{color:#0000ff}}@media(min-width:577px){.hero .label{color:#d2ad6d}}', array('index.html' => $hero . $plain), array('Gold' => '')),
    'list items coloured by media rules that cover every width' => array($listAt('max-width:576px', '#d2ad6d') . $listAt('min-width:577px', '#d2ad6d'), array('index.html' => $list), array('Current' => '#d2ad6d', 'Other' => '#755421')),
    'a list item whose colour changes with the width' => array($listAt('max-width:576px', '#0000ff') . $listAt('min-width:577px', '#d2ad6d'), array('index.html' => $list), array('Current' => '', 'Other' => '#755421')),
    'list items a context rule gives the colour they inherit' => array($inherited, array('index.html' => $nested), array('One' => '#1b2c3d', 'Deep' => '#1b2c3d')),
    'list items a context rule gives the colour they inherit, with a hover colour' => array($inherited . '.card li:hover{color:#0000ff}', array('index.html' => $nested), array('One' => '', 'Deep' => '')),
    'a list item its class gives the colour it inherits' => array('body{color:#1b2c3d}.on{color:#1b2c3d}', array('index.html' => $list), array('Current' => '#1b2c3d')),
    'a responsive context colour' => array('.label{color:#755421}@media(max-width:600px){.hero .label{color:#0000ff}}', array('index.html' => $hero . $plain), array('Gold' => '', 'One' => '#755421')),
);
foreach ($cases as $name => [$styles, $bodies, $expected]) {
    $compiled = $pages($styles, $bodies);
    foreach ($expected as $text => $value) {
        $actual = $color($compiled, $text);
        if ($value !== $actual) $failures[] = "$name: $text must name '$value', got '$actual'.";
    }
}

$cards = '<section class="card"><ul><li>One</li><li>Two</li></ul></section><section class="card"><ol><li>Three</li><li>Four</li></ol></section>';
$context = ':root{--soft:#755421}body{color:#1b2c3d}.card ul,.card ol{color:var(--soft)}';
$listCases = array(
    'lists a context rule colours' => array($context, '#755421'),
    'lists a context rule gives the colour they inherit' => array('body{color:#1b2c3d}.card ul,.card ol{color:#1b2c3d}', '#1b2c3d'),
    'lists whose colour changes on hover' => array($context . '.card ul:hover,.card ol:hover{color:#0000ff}', ''),
    'lists whose colour changes with the width' => array($context . '@media(max-width:600px){.card ul,.card ol{color:#0000ff}}', ''),
);
foreach ($listCases as $name => [$styles, $value]) {
    $compiled = $pages($styles, array('index.html' => $cards));
    foreach (array('One', 'Three') as $text) {
        $actual = $listColor($compiled, $text);
        if ($value !== $actual) $failures[] = "$name: the list of $text must name '$value', got '$actual'.";
    }
    if (1 === preg_match('~<!-- wp:list-item \{[^>]*(?:textColor|"color")~', $compiled[0])) $failures[] = "$name: its items must not repeat the colour.";
}

if (array() !== $failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "two-colour class list text colour: ok\n";
