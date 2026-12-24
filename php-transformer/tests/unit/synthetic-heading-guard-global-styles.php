<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// An accordion whose summary is no heading in the source makes the compiler
// guard the author's heading rules. The guard must not stop those rules from
// leaving the heading font and colour to Global Styles, as without one.
$failures = array();
$assert = static function (bool $ok, string $message) use (&$failures): void {
    if (!$ok) $failures[] = $message;
};
$compile = static function (string $extra): array {
    $css = 'body{font-family:Georgia,serif;color:#222}h1,h2,h3{font-family:Futura,sans-serif;font-weight:700;color:#a01020}.lead{font-size:20px}';
    $html = '<!doctype html><html><head><title>Guide</title><link rel="stylesheet" href="/site.css"></head><body><main><h1>Guide</h1><p class="lead">Text.</p><h2>Part</h2><p>More.</p><h3>Detail</h3><p>End.</p>' . $extra . '</main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html, 'site.css' => $css)))->toArray()['source_reports']['wordpress_site_plan'];
    $theme = array();
    foreach ($plan['writes'] as $write) if ('theme.json' === ($write['target_path'] ?? '')) $theme = json_decode($write['payload']['data'], true);
    $css = '';
    foreach ($plan['assets'] as $asset) if ('css' === $asset['kind'] && str_contains($asset['target_path'], 'site')) $css .= $asset['content'] . "\n";
    return array('css' => $css, 'elements' => $theme['styles']['elements'] ?? array(), 'markup' => implode('', array_column($plan['pages'], 'canonical_block_markup')));
};
$accordion = '<style>details>summary{list-style:none}details>summary::-webkit-details-marker{display:none}.toggle::after{content:"+"}details[open] .toggle::after{content:"-"}</style>'
    . '<div class="faq"><details><summary>Delivery<span class="toggle" aria-hidden="true"></span></summary><p>Two days.</p></details><details><summary>Returns<span class="toggle" aria-hidden="true"></span></summary><p>Thirty days.</p></details></div>';
$owned = static function (array $result, string $property): array {
    $kept = array();
    preg_match_all('/([^{}]*)\{([^{}]*)\}/', $result['css'], $rules, PREG_SET_ORDER);
    foreach ($rules as $rule) {
        if (1 === preg_match('/(?:^|,)\s*h[1-3](?::not\(:where\(\.blocks-engine-synthetic-heading\)\))?\s*(?:,|$)/', trim($rule[1])) && 1 === preg_match('/(?:^|;)\s*' . $property . '\s*:/', $rule[2])) $kept[] = trim($rule[0]);
    }
    return $kept;
};

$plain = $compile('');
$assert(array() === $owned($plain, 'font-family') && array() === $owned($plain, 'color'), 'control: bare heading rules leave font and colour to Global Styles: ' . $plain['css']);

$guarded = $compile($accordion);
$assert(str_contains($guarded['markup'], 'blocks-engine-synthetic-heading') && str_contains($guarded['css'], ':not(:where(.blocks-engine-synthetic-heading))'), 'the fixture holds a synthesized heading and guarded rules: ' . $guarded['css']);
$assert(array() === $owned($guarded, 'font-family'), 'guarded heading rules leave the font to Global Styles: ' . json_encode($owned($guarded, 'font-family')));
$assert(array() === $owned($guarded, 'color'), 'guarded heading rules leave the colour to Global Styles: ' . json_encode($owned($guarded, 'color')));
$assert(str_contains(json_encode($guarded['elements']) ?: '', 'fontFamily'), 'theme.json states the heading font: ' . json_encode($guarded['elements']));
$assert(1 === preg_match('/:not\(:where\(\.blocks-engine-synthetic-heading\)\)[^{}]*\{[^{}]*font-weight:700/', $guarded['css']), 'the rest of the rule keeps its guard: ' . $guarded['css']);

if (array() !== $failures) {
    fwrite(STDERR, 'FAIL: ' . implode("\nFAIL: ", $failures) . "\n");
    exit(1);
}
echo "Synthetic heading guard and Global Styles: passed\n";
