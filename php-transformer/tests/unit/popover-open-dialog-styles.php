<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A popover becomes a dialog, which never matches `:popover-open`. The rules
// for the open popover have to reach the open dialog (#10381).
$css = '#p{transform:translateX(100vw)}#p:popover-open{transform:none}@media(min-width:600px){#p:popover-open .t{color:red}}#p:not(:popover-open){opacity:0}';
$page = static fn (string $head, string $button): string => '<!doctype html><html><head><title>T</title>' . $head . '</head><body><main><p>Intro</p>'
    . $button . '<div popover id="p"><p class="t">Oak</p></div></main></body></html>';
$opener = '<button popovertarget="p">Details</button>';
$failures = 0;
foreach (array(
    'inline styles' => array($page("<style>{$css}</style>", $opener), array(), true),
    'a linked stylesheet' => array($page('<link rel="stylesheet" href="site.css">', $opener), array('site.css' => $css), true),
    'a popover only a script opens' => array($page("<style>{$css}</style>", '<button id="b">Details</button>'), array(), false),
) as $case => [ $html, $files, $converted ]) {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html) + $files))->toArray();
    $styles = implode('', array_column($result['assets'] ?? array(), 'content'));
    $states = array();
    foreach (array('{transform:none}', ' .t{color:red}', '){opacity:0}') as $rule) {
        $states[] = str_contains($styles, ':is(:popover-open,[open])' . $rule);
    }
    if (array($converted, $converted, $converted) !== $states) {
        ++$failures;
        fwrite(STDERR, "FAIL: {$case}: " . json_encode($states) . "\n" . $styles . "\n");
    }
}
if (0 < $failures) {
    exit(1);
}
echo "Popover open dialog styles passed.\n";
