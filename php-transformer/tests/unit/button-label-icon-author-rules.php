<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

/**
 * An icon span kept inside a button label keeps its author rules.
 *
 * The rules were projected onto a marker the label never emits, so an
 * absolutely positioned decoration fell into the line and pushed the icon
 * aside by its own width.
 */

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
};
$css = '.b{padding:0;border:0;background:transparent}.w{align-items:center;display:inline-flex}.g{height:19px;width:19px}'
    . '.g,.g svg{display:inline-block;position:relative}.spark{display:inline-block;height:6px;left:8px;position:absolute;top:7px;width:6px}'
    . '.note{display:block;position:relative;top:3px}'
    . '.sr{position:absolute!important;width:1px!important;height:1px!important;overflow:hidden!important}';
$html = '<style>' . $css . '</style><main><div class="row"><button type="button" aria-label="Like" class="b"><span class="sr" aria-live="polite">Like removed</span>'
    . '<span class="w" aria-hidden="true"><span class="g"><span class="spark"><span></span></span>'
    . '<svg width="19" height="19" viewBox="0 0 19 19"><path d="M1 1h5v5z"/></svg></span></span></button></div><div class="note"><p>Read this</p></div></main>';
$result = (new HtmlTransformer())->transform($html)->toArray();
$markup = (string) ($result['serialized_blocks'] ?? '');
$assert(1 === preg_match('/<button[^>]*>.*<span class="spark"/s', $markup), 'The decoration stays in the native button label. Got: ' . $markup);

$styles = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), array_filter($result['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? ''))));
$rule = static function (string $declaration) use ($styles): string {
    return 1 === preg_match('/(?:^|\})([^{}]*)\{[^{}]*' . preg_quote($declaration, '/') . '/', $styles, $match) ? $match[1] : '';
};
$assert(1 === preg_match('/(?:^|,)\.spark:not\(:where\(\.blocks-engine-role-semantic\)\)/', $rule('left:8px')), 'The author rule still selects the decoration by class. Got: ' . $rule('left:8px'));

// A block that does carry its marker needs no second selector.
$assert('' !== $rule('top:3px') && !str_contains($rule('top:3px'), '.note:not('), 'A marked block is addressed once. Got: ' . $rule('top:3px'));

echo "button-label-icon-author-rules: ok\n";
