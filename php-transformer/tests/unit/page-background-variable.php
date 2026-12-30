<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// The theme's root background for a two-page site whose second page has $body on its <body>.
$background = static function (string $css, string $body): ?string {
    $page = static fn(string $title, string $attributes): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="style.css"></head><body' . $attributes . '><main><h1>' . $title . '</h1><p>Text</p></main></body></html>';
    $result = ( new ArtifactCompiler() )->compile(array('entrypoint' => 'website/index.html', 'files' => array(
        array('path' => 'website/index.html', 'content' => $page('Home', '')),
        array('path' => 'website/second.html', 'content' => $page('Second', $body)),
        array('path' => 'website/style.css', 'content' => $css),
    )))->toArray();
    foreach ( $result['source_reports']['wordpress_site_plan']['writes'] ?? array() as $write ) {
        if ( 'theme.json' === ($write['target_path'] ?? null) ) {
            return json_decode((string) $write['payload']['data'], true)['styles']['color']['background'] ?? null;
        }
    }
    throw new RuntimeException('No theme.json in the plan.');
};

foreach ( array(
    'a page sets its own colour' => array(':root{--ground:#fcc}body{background:var(--ground)}', ' style="--ground:#cf8"', 'var(--ground)'),
    'every page shares the colour' => array(':root{--ground:#fcc}body{background:var(--ground)}', '', 'var:preset|color|base'),
) as $case => list($css, $body, $expected) ) {
    $actual = $background($css, $body);
    if ( $expected !== $actual ) {
        throw new RuntimeException($case . ': ' . var_export($actual, true));
    }
}
if ( 'var(--ground)' === $background(':root{--ground:#fcc}body{background:var(--ground)}', ' style="--ground:linear-gradient(red,blue)"') ) {
    throw new RuntimeException('A gradient is not a background colour.');
}

echo "Page background variable passed\n";
