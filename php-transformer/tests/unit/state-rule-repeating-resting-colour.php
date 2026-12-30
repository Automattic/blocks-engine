<?php

declare(strict_types=1);

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// A state rule that states the resting text colour again changes nothing, so
// the button keeps that colour in its own control. Two pages share the class
// and a second look keeps the colour out of the theme's button element.
$buttons = static function (string $css): array {
    $page = static fn(string $title, string $body): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/s.css"></head><body><main><h1>' . $title . '</h1><p>Boats leave every morning.</p>' . $body . '</main></body></html>';
    $native = '<button type="button" class="cta">Reserve</button>';
    $files = array(
        'index.html' => $page('Tours', $native . '<a class="cta" href="/crew/index.html">Meet the crew</a><a class="cta dim" href="/crew/index.html">Ask</a>'),
        'crew/index.html' => $page('Crew', $native),
        's.css' => 'body{color:#16221e;background:#fff}.cta{display:inline-block;background:#142e43;color:white;border:1px solid #142e43;padding:12px 26px}' . $css . '.dim{background:transparent;color:#16221e}',
    );
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    preg_match_all('/<!-- wp:button (\{.*?\}) -->(.*?)<!-- \/wp:button -->/s', implode('', array_column($plan['pages'], 'canonical_block_markup')), $matches, PREG_SET_ORDER);
    $found = array();
    foreach ($matches as $match) $found[strip_tags($match[2])] = array('attributes' => json_decode($match[1], true), 'html' => $match[2]);
    return $found;
};
$owned = static function (array $button, string $key, string $preset): ?string {
    return $button['attributes'][$preset] ?? $button['attributes']['style']['color'][$key] ?? null;
};

$errors = array();
foreach (array(
    'same keyword' => '.cta:hover{background:#30536d;color:white}',
    'same colour, other notation' => '.cta:hover{background:#30536d;color:#fff}',
    'several states' => '.cta:hover{color:white}.cta:focus-visible{color:#ffffff}',
    'through a custom property' => ':root{--paper:#fff}.cta:hover{background:#30536d;color:var(--paper)}',
) as $label => $states) {
    $found = $buttons($states);
    foreach (array('Reserve', 'Meet the crew') as $name) {
        $text = $owned($found[$name], 'text', 'textColor');
        if (!in_array($text, array('base', 'var:preset|color|base'), true)) $errors[] = "$label, $name: expected the palette's text colour, got " . json_encode($text);
        if (!str_contains($found[$name]['html'], 'has-text-color')) $errors[] = "$label, $name: the link must carry has-text-color";
        if (str_contains($states, 'background') && null !== $owned($found[$name], 'background', 'backgroundColor')) $errors[] = "$label, $name: a background that changes must stay in the class rule";
    }
}

// Any rule that does change the text colour keeps it in the stylesheet.
foreach (array(
    'different colour' => '.cta:hover{color:#ffd27a}',
    'one of two states differs' => '.cta:hover{color:white}.cta:focus{color:#ffd27a}',
    'later declaration differs' => '.cta:hover{color:white;color:#ffd27a}',
    'nested state' => '.cta{&:hover{color:#ffd27a}}',
    'inherited colour' => '.cta:hover{color:inherit}',
    'breakpoint differs' => '.cta:hover{color:white}@media (max-width:600px){.cta{color:#ffd27a}}',
    'state differs at a breakpoint' => '.cta:hover{color:white}@media (max-width:600px){.cta:hover{color:#ffd27a}}',
) as $label => $states) {
    foreach ($buttons($states) as $name => $button) {
        if ('Ask' !== $name && null !== $owned($button, 'text', 'textColor')) $errors[] = "$label, $name: a block colour would mask the rule, got " . json_encode($owned($button, 'text', 'textColor'));
    }
}

foreach ($errors as $error) fwrite(STDERR, "FAIL: $error\n");
if (array() !== $errors) exit(1);
echo "State rules repeating the resting colour passed\n";
