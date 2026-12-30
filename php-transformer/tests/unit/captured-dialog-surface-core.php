<?php
declare(strict_types=1);

/**
 * A captured dialog panel whose capture trigger is gone (its opener was bound
 * to a projected dialog) stays in the page as a hidden wrapper. It lowers to
 * a core/group whose control box publishes the source element, so it stays
 * closed under its id and key while its content is editable core blocks. A
 * panel a capture trigger still opens keeps its layout shell.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$key = 'data-blocks-engine-capture-dialog-0';
$offer = '<div class="offer"><h2>Weekend offer</h2><p>See the <a href="https://example-bakery.test/bread">bread list</a> and the <a href="https://example-bakery.test/cakes">cake list</a>.</p></div>';
$snapshot = htmlspecialchars((string) json_encode(array('resting' => array('html' => $offer, 'style' => null, 'class' => 'data-blocks-engine-capture-dialog', 'hidden' => true))), ENT_QUOTES);
$compile = static function (string $panelAttributes, string $content, string $triggerAttributes = '') use ($key): array {
    $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Example Bakery</title></head><body>'
        . '<button aria-controls="' . $key . '"' . $triggerAttributes . '></button>'
        . '<div role="dialog" aria-modal="true" hidden id="' . $key . '" class="data-blocks-engine-capture-dialog"' . $panelAttributes . '>' . $content . '</div>'
        . '<main><h1>Fresh bread daily</h1><p>Open from seven.</p></main></body></html>';
    return ( new ArtifactCompiler() )->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
};
$fail = static function (string $message, array $result): never {
    fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL . (string) ( $result['serialized_blocks'] ?? '' ) . PHP_EOL);
    exit(1);
};
$find = static function (array $blocks, callable $matches) use (&$find): ?array {
    foreach ( $blocks as $block ) {
        if ( $matches($block) ) {
            return $block;
        }
        $inner = $find($block['innerBlocks'] ?? array(), $matches);
        if ( null !== $inner ) {
            return $inner;
        }
    }
    return null;
};
$isShell = static fn (array $block): bool => str_ends_with((string) ( $block['blockName'] ?? '' ), '/layout-shell');

$result = $compile(' data-blocks-engine-capture-dialog-panel="' . $key . '" data-blocks-engine-capture-existing-panel="' . $snapshot . '"', $offer);
$blocks = $result['blocks'] ?? array();
if ( null !== $find($blocks, $isShell) ) {
    $fail('the captured dialog panel needs no layout shell', $result);
}
$panel = $find($blocks, static fn (array $block): bool => $key === ( $block['attrs']['metadata']['blocksEngineControlBox']['data-blocks-engine-capture-dialog-panel'] ?? null ));
if ( null === $panel || 'core/group' !== $panel['blockName'] ) {
    $fail('the captured dialog panel is a core/group publishing its capture key', $result);
}
$box = $panel['attrs']['metadata']['blocksEngineControlBox'];
foreach ( array('role' => 'dialog', 'aria-modal' => 'true', 'hidden' => '') as $name => $value ) {
    if ( $value !== ( $box[$name] ?? null ) ) {
        $fail('the panel publishes its source ' . $name, $result);
    }
}
if ( $key !== ( $panel['attrs']['anchor'] ?? $box['id'] ?? null ) ) {
    $fail('the panel keeps the id its trigger controls', $result);
}
if ( '' !== ( $panel['attrs']['metadata']['blocksEngineRuntimeAttributes']['hidden'] ?? null ) ) {
    $fail('the panel rests hidden in the editor as on the front end', $result);
}
$content = (string) json_encode($panel['innerBlocks'], JSON_UNESCAPED_SLASHES);
if ( !str_contains($content, 'https://example-bakery.test/bread') || !str_contains($content, 'https://example-bakery.test/cakes') ) {
    $fail('the panel links stay editable inside the group', $result);
}

// The capture's runtime reads a wired panel's attributes from saved markup.
$wired = $compile(' data-blocks-engine-capture-dialog-panel="' . $key . '"', $offer, ' data-blocks-engine-capture-dialog-trigger="' . $key . '"');
if ( null === $find($wired['blocks'] ?? array(), $isShell) ) {
    $fail('a panel its capture trigger still opens keeps its layout shell', $wired);
}

// A hidden dialog without a capture key keeps its layout shell.
$plain = $compile('', $offer);
if ( null === $find($plain['blocks'] ?? array(), $isShell) ) {
    $fail('a script-state dialog the capture does not own keeps its layout shell', $plain);
}

echo "Captured dialog surface core passed\n";
