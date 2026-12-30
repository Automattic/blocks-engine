<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// The footer leaves the dark section that coloured it. After a closed dialog it
// still ends the page and carries both colours itself. After an open one a rule
// moves the colour; `.bar` and `footer` share one lowered row, so page content
// has the footer root's class too and only the template part may answer.
$compile = static function (string $dialog): array {
    $html = '<!doctype html><html><head><title>Test</title><style>.bar,footer{display:flex;align-items:center}body{background:#fed;color:#123}#visit{background:#123;color:#fed}</style></head><body><main>'
        . '<section class="hero"><h1>Tides</h1></section><section id="works"><h2>Works</h2><p>Text</p><div class="bar"><span>One</span><span>Two</span></div></section>'
        . '<section id="visit"><div class="inner"><h2>Visit</h2><footer><a href="#works">Works</a></footer></div></section></main>'
        . "<{$dialog} aria-label=\"Viewer\"><div class=\"bar\"><span>Still</span><button>Close</button></div></dialog></body></html>";
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    return array_map(static fn (array $payload): string => (string) ($payload['data'] ?? ''), array_column($result['source_reports']['wordpress_site_plan']['writes'] ?? array(), 'payload', 'target_path'));
};
$failures = array();
$footer = $compile('dialog')['parts/footer.html'] ?? '';
if (!str_contains($footer, 'has-base-color has-contrast-background-color')) $failures[] = 'The footer part keeps the section colours: ' . $footer;
preg_match_all('/([^{}]*):has\(> \.blocks-engine-css-owned-layout\)[^{]*\{([^}]*)\}/', implode("\n", $compile('dialog open')), $rules, PREG_SET_ORDER);
if (array() === $rules) $failures[] = 'A rule moves the section colour to the footer part';
foreach ($rules as $rule) {
    if (!str_contains($rule[1], '.wp-block-template-part')) $failures[] = 'Page content takes the footer colour: ' . $rule[0];
}
if (array() !== $failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "Shared footer section colour passed\n";
