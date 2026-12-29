<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

/*
 * A paragraph with no class takes its colour from a type rule (`p{color:…}`),
 * which no class observation of the site plan names. It must still name the
 * preset of the colour it renders, or a text colour set on its Group in the
 * editor never reaches it, unless a state, media or print rule changes that
 * colour, which a preset class would mask.
 */
$failures = array();
$base = 'body{color:#142e43}p{color:#45525c}';
$body = '<section id="top"><p>Plain</p></section>';
// Only a state the site can reach counts: the compiler drops the others' rules.
$script = '<script>function show(){document.body.classList.add("dark","dim");document.querySelector("p").classList.add("on");document.body.setAttribute("data-theme","dark");}</script>';
/** The palette colour of each paragraph, by content; '' when it names none. */
$colors = static function (string $css, array $bodies): array {
    $files = array();
    foreach ($bodies as $path => $html) $files[$path] = '<!doctype html><html><head><style>' . $css . '</style></head><body><main>' . $html . '</main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    $palette = array_column($plan['theme']['design_system']['palette'], 'color', 'slug');
    preg_match_all('~<!-- wp:paragraph (?:(\{.*?\}) )?--><p[^>]*>([^<]*)<~', implode('', array_column($plan['pages'], 'canonical_block_markup')), $matches, PREG_SET_ORDER);
    $found = array();
    foreach ($matches as $match) {
        $slug = '' === $match[1] ? '' : (json_decode($match[1], true, 512, JSON_THROW_ON_ERROR)['textColor'] ?? '');
        $found[$match[2]] = '' === $slug ? '' : strtolower($palette[$slug] ?? 'unknown');
    }
    return $found;
};

$owned = '#45525c';
$cases = array(
    'a type rule' => array($base, array('index.html' => $body), array('Plain' => $owned)),
    'two documents' => array($base, array('index.html' => $body, 'about.html' => '<p>Other</p>'), array('Plain' => $owned, 'Other' => $owned)),
    'a hidden paragraph' => array($base, array('index.html' => $body . '<p id="note" hidden>Sent</p>'), array('Sent' => $owned)),
    'a paragraph in a dialog' => array($base, array('index.html' => $body . '<button data-open="ask">Ask</button><dialog id="ask"><div><h2>Ask</h2><p>Inside</p></div></dialog>'), array('Plain' => $owned, 'Inside' => $owned)),
    'a custom property' => array(':root{--ink:#45525c}p{color:var(--ink)}', array('index.html' => $body), array('Plain' => $owned)),
    'a later type rule' => array($base . 'p{color:#00aa00}', array('index.html' => $body), array('Plain' => '#00aa00')),
    'a state of other elements' => array($base . '.dark a{color:#ffffff}.dark li p{color:#ffffff}', array('index.html' => $body . $script), array('Plain' => $owned)),
    'a static rule for other paragraphs' => array($base . '.card p{color:#aa0000}p:nth-child(2){color:#aa0000}', array('index.html' => $body . '<div class="card"><p>Card</p></div>'), array('Plain' => $owned, 'Card' => '#aa0000')),
    'a state with the same colour' => array($base . '.dark p{color:#45525c}', array('index.html' => $body . $script), array('Plain' => $owned)),
    'a state the site cannot reach' => array($base . '.dark p{color:#aa0000}', array('index.html' => $body), array('Plain' => $owned)),
    'a class of another, absent element' => array($base . '.close:not([hidden]){color:#aa0000}', array('index.html' => $body . '<script>function add(){var b=document.createElement("button");b.className="close";document.body.append(b);}</script>'), array('Plain' => $owned)),
    'only an inherited colour' => array('body{color:#142e43}', array('index.html' => $body), array('Plain' => '')),
);
foreach (array(
    'a media rule' => '@media(max-width:600px){p{color:#aa0000}}',
    'a container rule' => '@container (min-width:100px){p{color:#aa0000}}',
    'a print rule' => '@media print{p{color:#aa0000}}',
    'a hover colour' => 'p:hover{color:#aa0000}',
    'a hover colour of an ancestor' => 'section:hover p{color:#aa0000}',
    'a class set on an ancestor' => '.dark p{color:#aa0000}',
    'a class set on an ancestor, in a list' => ':is(.dark,.dim) p{color:#aa0000}',
    'a class set on the paragraph' => 'p.on{color:#aa0000}',
    'an attribute set on an ancestor' => '[data-theme="dark"] p{color:#aa0000}',
    'a targeted ancestor' => '#top:target > p{color:#aa0000}',
    'a state of any element' => 'section :hover{color:#aa0000}',
    'a relational state' => 'section:has(:checked) p{color:#aa0000}',
) as $label => $rule) {
    $cases[$label] = array($base . $rule, array('index.html' => $body . $script), array('Plain' => ''));
}
$cases['an open disclosure'] = array($base . 'details[open] p{color:#aa0000}', array('index.html' => $body . '<details><summary>More</summary><p>Inside</p></details>'), array('Plain' => $owned, 'Inside' => ''));
$cases['the active one of several panels'] = array($base . '.panel.active p{color:#aa0000}', array('index.html' => $body . '<div class="panel active"><p>First</p></div><div class="panel"><p>Second</p></div>'), array('Plain' => $owned, 'Second' => ''));
$cases['a custom property redefined by a state'] = array(':root{--ink:#45525c}.dark{--ink:#ffffff}p{color:var(--ink)}', array('index.html' => $body . $script), array('Plain' => ''));

foreach ($cases as $label => [$css, $bodies, $expected]) {
    $found = $colors($css, $bodies);
    foreach ($expected as $text => $color) {
        if (($found[$text] ?? null) !== $color) $failures[] = sprintf('%s: "%s" should name "%s", got %s', $label, $text, $color, json_encode($found[$text] ?? null));
    }
}

if (array() !== $failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo 'Type-rule paragraph text colour: ' . count($cases) . " cases passed.\n";
