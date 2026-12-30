<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A normalize reset (`button{text-transform:none;letter-spacing:normal}`) must
// not reach links that became button blocks: they inherit their case and
// tracking from the box around them. A button look the source does state stays.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$compile = static function (string $buttonCss): array {
    $html = '<!doctype html><html><head><style>body{font:16px Arial,sans-serif;color:#222}'
        . 'button{' . $buttonCss . '}.routes{font-size:12px;letter-spacing:2px;text-transform:uppercase}'
        . '.routes a{display:inline-block;padding:12px 22px;background-color:#246;color:#fff;text-decoration:none}'
        . '</style></head><body><main><h1>Harbour walks</h1><div class="routes"><a href="/north.html">North pier</a> <a href="/south.html">South pier</a></div>'
        . '<p>Pick a route.</p><form action="/join" method="post"><label>Mail <input type="email" name="mail"></label><button type="submit">Send</button></form></main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
    $theme = null;
    $css = '';
    foreach ($plan['writes'] as $write) {
        $path = (string) ($write['target_path'] ?? '');
        if ('theme.json' === $path) $theme = json_decode($write['payload']['data'], true);
        if (str_ends_with($path, '.css')) $css .= $write['payload']['data'] ?? '';
    }
    return array($theme['styles']['elements']['button']['typography'] ?? array(), $css, (string) json_encode($plan, JSON_UNESCAPED_SLASHES));
};

[$typography, $css, $plan] = $compile('margin:0;text-transform:none;letter-spacing:normal');
$assert(str_contains($plan, 'wp:button '), 'The links are button blocks');
$assert(!isset($typography['textTransform']), 'The reset does not override the inherited case: ' . json_encode($typography));
$assert(!isset($typography['letterSpacing']), 'The reset does not override the inherited tracking: ' . json_encode($typography));
$assert(1 === preg_match('/button[^{}]*\{[^{}]*text-transform:\s*none/', $css), 'The source rule keeps the reset for real buttons');

[$typography] = $compile('text-transform:lowercase');
$assert('lowercase' === ($typography['textTransform'] ?? null), 'A stated button case still reaches the button element: ' . json_encode($typography));
echo "Button element inherited case passed\n";
