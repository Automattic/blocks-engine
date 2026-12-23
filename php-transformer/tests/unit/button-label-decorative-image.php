<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// #9270: a decorative image has no text alternative to stand for it, so it
// stays an image in a visible button label, with the class its CSS selects.
$png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
$compile = static function (string $control) use ($png): string {
    $css = '.b{display:inline-flex;gap:8px;padding:8px;border:1px solid red}.b img{width:31px;height:44px}.dark-logo{display:none}';
    $html = '<!doctype html><html><head><style>' . $css . '</style></head><body><main><p>Sign in</p>' . $control . '</main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html, 'dark.png' => $png, 'light.png' => $png)))->toArray();
    return $result['serialized_blocks'];
};
$failures = 0;
$check = static function (bool $passed, string $message) use (&$failures): void {
    if ( ! $passed ) {
        ++$failures;
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
    }
};

$pair = '<img src="dark.png" alt="" class="dark-logo"><img src="light.png" alt="" class="light-logo">Continue';
foreach ( array('button' => '<button class="b">' . $pair . '</button>', 'link' => '<a class="b" href="/go">' . $pair . '</a>') as $kind => $control ) {
    $blocks = $compile($control);
    $check(1 === preg_match('/<img\b[^>]*class="dark-logo"[^>]*><img\b[^>]*class="light-logo"[^>]*>Continue</', $blocks), $kind . ' label keeps both decorative logos: ' . $blocks);
}
$named = $compile('<button class="b"><img src="light.png" alt="Apple">Continue</button>');
$check(str_contains($named, 'wp:button') && ! str_contains($named, '<img'), 'a named icon still becomes its text alternative');
exit($failures > 0 ? 1 : 0);
