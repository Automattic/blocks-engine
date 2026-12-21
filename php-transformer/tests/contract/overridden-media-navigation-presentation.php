<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// #7956: a media rule overridden by a later unconditional rule can never win,
// so the navigation instance must not restate it; without the override it must.
$override = '.nav a,.button,.links a{font-size:14px}';
$css = '.links{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:3px 32px}'
    . '.links a{color:#4c664f;display:flex;min-height:44px;font-size:13px}'
    . '@media (max-width:767px){.links a{min-height:43px;font-size:12px}}' . $override;
$nav = '<nav class="links" aria-label="Footer navigation"><a href="/a/">Advertise with us</a><a href="/b/">Host a screen</a><a href="/c/">Get in touch</a><a href="/privacy/">Privacy notice</a></nav>';
$instance = '\.wp-block-navigation\.blocks-engine-navigation-instance-[a-f0-9]+-\d+ \.wp-block-navigation-item__content';
foreach (array('overridden' => array(false, '14px'), 'control' => array(true, '13px')) as $case => [$media, $base]) {
    $html = '<!doctype html><html><head><style>' . ($media ? str_replace($override, '', $css) : $css) . '</style></head><body><main><p>Intro.</p></main><footer>' . $nav . '</footer></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    $support = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $result['assets'] ?? array()));
    if (1 !== preg_match('/(?:^|\n)' . $instance . '\{[^}]*font-size:' . $base . '[;}]/', $support)) {
        throw new RuntimeException($case . ': the navigation instance keeps its ' . $base . ' base font-size');
    }
    if ($media !== (1 === preg_match('/@media \(max-width:767px\)\{' . $instance . '\{font-size:12px\}\}/', $support))) {
        throw new RuntimeException($case . ': the 767px font-size must ' . ($media ? '' : 'not ') . 'be restated on the navigation instance');
    }
}
echo "Overridden media navigation presentation contract passed\n";
