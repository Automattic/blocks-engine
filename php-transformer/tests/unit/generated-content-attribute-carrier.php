<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

/**
 * An avatar that draws its initial with `content:attr(data-initials)` keeps
 * that attribute. No core block saves it, so it travels as a render attribute.
 */

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
};
$carried = static function (string $rule): array {
    $markup = (string) ((new HtmlTransformer())->transform(
        '<style>.av{width:40px;height:40px;border-radius:50%;background:#ddd}.n{display:none}' . $rule . '</style><main>'
        . '<div class="card"><div class="av" data-initials="D" data-hook="photo"><span class="n">Dana</span></div><p>Dana Smith</p></div>'
        . '<div class="card"><div class="av" data-initials="E" data-hook="photo"></div><p>Eve Jones</p></div></main>'
    )->toArray()['serialized_blocks'] ?? '');
    preg_match_all('/<!-- wp:group (\{"className":"av\b.*?\}) -->/', $markup, $found);

    return array_map(static fn (string $json): array => json_decode($json, true)['metadata']['blocksEngineRuntimeAttributes'] ?? array(), $found[1]);
};

$assert(array( array( 'data-initials' => 'D' ), array( 'data-initials' => 'E' ) ) === $carried('.av:before{content:attr(data-initials)/"";display:flex}'), 'Each avatar keeps the initial it draws, and no other hook.');
$assert(array( array( 'data-initials' => 'D' ), array( 'data-initials' => 'E' ) ) === $carried('@media(max-width:600px){.av::after{content:"(" attr(data-initials) ")"}}'), 'So does one that draws it at one width only.');
$assert(array( array(), array() ) === $carried('.av:before{content:"x"}.other:before{content:attr(data-initials)}'), 'An attribute no generated content reads is still dropped.');

echo "generated-content-attribute-carrier: ok\n";
