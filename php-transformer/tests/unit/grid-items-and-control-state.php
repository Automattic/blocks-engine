<?php

declare(strict_types=1);

$sourceCss = <<<'CSS'
body{margin:0}
.tiles{display:grid;grid-template-columns:repeat(4,1fr);grid-auto-rows:40px;gap:4px}
.tiles p{margin:0}
.tiles button{border:2px solid #345678;background:#fff;color:#123456}
.tiles button:disabled{border:0;color:#756452;background:#eee}
.tiles button:enabled{color:#205080}
.tiles button:hover:enabled{color:#fff;background:#345678}
.label{display:flex;font:16px sans-serif;letter-spacing:.2em}
.label svg{width:16px;height:16px}
@media(max-width:600px){.caption .label{font-size:10px}.label{font-size:12px}.tiles button:disabled{color:#543210}}
CSS;
$sourceBody = '<main><div class="tiles">'
    . '<button style="grid-column-start:3" disabled>Locked</button><button>Ready</button>'
    . '<button style="grid-column:2;grid-row:2">Moved</button>'
    . '<button style="grid-area:3 / 2">Area</button><button style="order:-1">First</button>'
    . '<p style="order:1">Last</p></div>'
    . '<div class="caption"><p class="label"><svg viewBox="0 0 16 16" aria-hidden="true"><path d="M0 0h16v16H0z"/></svg>Location</p></div></main>';
$fixture = require __DIR__ . '/native-button-disabled-state-fixture.php';
if (in_array('--json', $argv, true)) {
    echo json_encode(array_intersect_key($fixture, array_flip(array('css', 'body', 'styles', 'published'))), JSON_THROW_ON_ERROR);
    exit;
}

$failures = array();
foreach (array(
    'grid-column-start' => '/wp-block-button__link\{grid-column-start:3[;}]/',
    'grid-column' => '/wp-block-button__link\{grid-column:2[;}]/',
    'grid-row' => '/wp-block-button__link\{[^}]*grid-row:2[;}]/',
    'grid-area' => '/wp-block-button__link\{grid-area:3 \/ 2[;}]/',
    'button order' => '/wp-block-button__link\{order:-1[;}]/',
    'paragraph order' => '/be-inline-geometry-[a-f0-9]+\{order:1[;}]/',
    'enabled hover projection' => '/wp-block-button__link\)[^{]*:hover:enabled[^{]*\{/',
    'scoped icon label font' => '/responsive-typography-[a-f0-9]+\{font-size:10px[;}]/',
) as $case => $pattern) {
    if (!preg_match($pattern, $fixture['styles'])) $failures[] = $case;
}
if (!preg_match('/<button\b(?=[^>]*\sdisabled)[^>]*>Locked<\/button>/', $fixture['published'])
    || preg_match('/<button\b(?=[^>]*\sdisabled)[^>]*>Ready<\/button>/', $fixture['published'])
    || preg_match('/<button\b[^>]*style="[^"]*border-width:[^"]*"[^>]*>Locked<\/button>/', $fixture['published'])) {
    $failures[] = 'native disabled state owns the border only on the disabled item';
}
if (array() !== $failures) {
    fwrite(STDERR, 'FAIL: ' . implode(', ', $failures) . "\n");
    exit(1);
}
echo "Grid placement, control state and icon label typography passed\n";
