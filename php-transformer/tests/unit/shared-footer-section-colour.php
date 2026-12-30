<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// The footer leaves the dark section that coloured it and takes that colour
// along. `.bar` and `footer` share one lowered row, so page content carries the
// footer root's class too: only the template part may answer the moved colour.
$html = '<!doctype html><html><head><title>Test</title><style>.bar,footer{display:flex;align-items:center}body{background:#fed;color:#123}#visit{background:#123;color:#fed}</style></head><body><main>'
    . '<section class="hero"><h1>Tides</h1></section><section id="works"><h2>Works</h2><p>Text</p><div class="bar"><span>One</span><span>Two</span></div></section>'
    . '<section id="visit"><div class="inner"><h2>Visit</h2><footer><a href="#works">Works</a></footer></div></section></main>'
    . '<dialog aria-label="Viewer"><div class="bar"><span>Still</span><button>Close</button></div></dialog></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$writes = array_column($result['source_reports']['wordpress_site_plan']['writes'] ?? array(), 'payload', 'target_path');
$footer = (string) ($writes['parts/footer.html']['data'] ?? '');
preg_match_all('/(\S*):has\(> \.blocks-engine-css-owned-layout\)[^{]*\{([^}]*)\}/', implode("\n", array_column($writes, 'data')), $rules, PREG_SET_ORDER);
$failures = array();
if (!str_contains($footer, 'blocks-engine-css-owned-layout') || array() === $rules) $failures[] = 'The footer part takes the section colour along';
foreach ($rules as $rule) {
    if (!str_contains($rule[1], '.wp-block-template-part')) $failures[] = 'Page content takes the footer colour: ' . $rule[0];
}
if (array() !== $failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "Shared footer section colour passed\n";
