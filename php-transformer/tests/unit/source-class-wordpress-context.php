<?php
declare(strict_types=1);

/** Source rules for classes WordPress puts on the body or on loop items reach only the source's own elements. */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$menu   = static fn (string $label): string => '<nav aria-label="' . $label . '"><a href="/a/">A</a><a href="/b/">B</a></nav>';
$html   = '<!doctype html><html><head><title>Notes</title><style>'
    . '.home nav a{text-decoration:none}.home footer nav a{letter-spacing:1px}.post{border:2px solid #0a0;padding:24px}'
    . '</style></head><body><header>' . $menu('Main') . '</header><main class="home"><h1>Notes</h1>' . $menu('Topics')
    . '<article class="post"><h2>Spring</h2><p>Sow the peas.</p></article></main></body></html>';
$result = (new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray();
$css    = '';
foreach ( $result['source_reports']['wordpress_site_plan']['writes'] as $write ) {
    if ( str_ends_with($write['target_path'], '.css') ) {
        $css .= $write['payload']['data'];
    }
}
$failures = array();
foreach ( array( 'home' => 'main', 'post' => 'article' ) as $class => $tag ) {
    if ( 1 === preg_match('/[^{}]*\.' . $class . '(?![\w-])[^{}]*\{/', $css, $raw) ) {
        $failures[] = 'a rule still names .' . $class . ': ' . trim($raw[0]);
    }
    if ( 1 !== preg_match('/<' . $tag . '\b[^>]*class="[^"]*\b' . $class . ' (blocks-engine-source-class-[\w-]+)/', $result['serialized_blocks'], $marker) || !str_contains($css, '.' . $marker[1]) ) {
        $failures[] = $class . ': the source element is not the one its rules name';
    }
}
if ( array() !== $failures ) {
    fwrite(STDERR, 'FAIL: ' . implode("\nFAIL: ", $failures) . PHP_EOL);
    exit(1);
}
echo "source classes WordPress also uses passed\n";
