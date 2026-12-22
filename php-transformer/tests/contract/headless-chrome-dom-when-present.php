<?php
declare(strict_types=1);

use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

require __DIR__ . '/../Support/HeadlessChrome.php';

// #9028: --dump-dom prints at the load event, so it loses what a page writes later.
$chrome = HeadlessChrome::find();
if ( '' === $chrome ) {
    exit(0);
}
$file = HeadlessChrome::tempDirectory() . '/dom-when-present-' . bin2hex(random_bytes(6)) . '.html';
$failure = static function (string $executable, string $selector, float $seconds) use ($file): string {
    try {
        HeadlessChrome::domWhenPresent($executable, 'file://' . $file, $selector, array(), $seconds);
    } catch ( RuntimeException $error ) {
        return $error->getMessage();
    }
    throw new RuntimeException('A page without ' . $selector . ' must fail.');
};
try {
    file_put_contents($file, '<!doctype html><script>onload = () => setTimeout(() => {
        const pre = document.createElement("pre");
        pre.id = "late";
        pre.textContent = "measured";
        document.body.append(pre);
    }, 500);</script>');
    $dom = HeadlessChrome::domWhenPresent($chrome, 'file://' . $file, '#late');
    if ( ! str_contains($dom, '<pre id="late">measured</pre>') ) {
        throw new RuntimeException('The DOM must include what the page wrote after load: ' . $dom);
    }

    $message = $failure($chrome, '#never', 2.0);
    if ( ! str_contains($message, '2-second limit') || ! str_contains($message, '"#never"') ) {
        throw new RuntimeException('The limit must be reported with the missing element: ' . $message);
    }

    $message = $failure('/bin/false', '#late', 60.0);
    if ( ! str_contains($message, 'Chrome exited') ) {
        throw new RuntimeException('A browser that exits must fail at once: ' . $message);
    }
} finally {
    unlink($file);
}

echo "Headless Chrome DOM after load contract passed.\n";
