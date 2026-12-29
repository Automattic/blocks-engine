<?php
declare(strict_types=1);

/**
 * A menu panel that is framed and placed only by the class it opens with
 * (`nav.open{position:absolute;top:100%;padding:20px}`) rests with nothing for
 * its inner list to repeat. WordPress copies the block's classes onto that
 * list, and the opened class reaches it too, so the opened menu needs the same
 * once-only frame and placement as a menu that states them at rest. Without
 * it the links sit one more top offset and padding below the panel's edge.
 */

require_once __DIR__ . '/../fixtures/captured-components.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};

/** @return array{markup: string, css: string} */
$compile = static function (string $css, string $links = '<a href="#one">One</a><a href="#two">Two</a><a href="#three">Three</a>', string $class = ''): array {
    $capture = static fn (array $state): string => htmlspecialchars((string) json_encode($state, JSON_UNESCAPED_SLASHES), ENT_QUOTES);
    $openStyle = 'display: grid ; visibility: visible !important;';
    $openClass = trim($class . ' open');
    $panel = '<nav id="panel" class="' . $openClass . '" style="display: grid !important; visibility: visible !important;">' . $links . '</nav>';
    $html = '<!doctype html><html><head><title>Home</title><style>*{box-sizing:border-box}' . $css . '</style></head><body><header><a class="brand" href="/">Acme</a>'
        . '<button id="toggle" type="button" aria-expanded="false" aria-controls="panel" aria-haspopup="menu" data-blocks-engine-capture-disclosure-label="Menu" data-blocks-engine-capture-dialog-trigger="panel" data-blocks-engine-capture-dialog-panel-state="' . $capture(array('html' => $links, 'style' => $openStyle, 'class' => $openClass . ' data-blocks-engine-capture-dropdown')) . '">Menu</button>'
        . '<nav id="panel" class="' . trim($class . ' data-blocks-engine-capture-dropdown') . '" data-blocks-engine-capture-resting-panel="" data-blocks-engine-capture-observed-placement="true" data-blocks-engine-capture-dialog-panel="panel" data-blocks-engine-capture-existing-panel="' . $capture(array('resting' => array('style' => null, 'class' => trim($class . ' data-blocks-engine-capture-dropdown'), 'hidden' => false), 'opened' => array('style' => $openStyle, 'class' => $openClass . ' data-blocks-engine-capture-dialog data-blocks-engine-capture-dropdown'))) . '">' . $links . '</nav></header>'
        . '<main><h1>Home</h1><section id="one"><p>First.</p></section><section id="two"><p>Second.</p></section><section id="three"><p>Third.</p></section></main></body></html>';
    $state = array(
        'status' => 'captured',
        'trigger' => array('selector' => '#toggle', 'tag' => 'button', 'id' => 'toggle', 'ariaControls' => 'panel', 'label' => 'Menu', 'dataBindings' => array()),
        'dialog' => array('selector' => '#panel', 'tag' => 'nav', 'id' => 'panel', 'role' => 'menu', 'presentation' => 'dropdown', 'html' => $panel, 'htmlBytes' => strlen($panel), 'htmlTruncated' => false),
    );
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array(
        array('path' => 'website/index.html', 'content' => $html),
        array('path' => 'capture-receipt.json', 'content' => (string) json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array(array('url' => 'https://example.test/', 'path' => 'website/index.html'))), JSON_UNESCAPED_SLASHES)),
        array('path' => 'interaction-states.json', 'content' => (string) json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => array(array('sourceUrl' => 'https://example.test/', 'components' => captured_components(array($state))))), JSON_UNESCAPED_SLASHES)),
    )))->toArray();
    $plan = $result['source_reports']['wordpress_site_plan'] ?? array();
    return array(
        'markup' => implode('', array_column($plan['pages'] ?? array(), 'canonical_block_markup')) . implode('', array_column($plan['template_parts'] ?? array(), 'canonical_block_markup')),
        'css' => implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $plan['assets'] ?? array())),
    );
};
/** Declarations of the container rules that apply only while the menu is open. */
$openedReset = static function (string $css): string {
    preg_match_all('/\.wp-block-navigation[^{}\s]*\.open[^{}\s]* \.wp-block-navigation__container\{([^}]*)\}/', $css, $rules);
    return implode(';', $rules[1]);
};

$bar = 'header{position:relative;display:flex;height:78px}nav{display:flex;gap:20px}#toggle{display:none}';
$dropdown = $compile($bar . '@media(max-width:850px){nav{display:none}#toggle{display:block}nav.open{display:grid;position:absolute;top:100%;left:0;width:100%;margin:12px 0 0;padding:20px 6%;background:rgba(0,0,0,.5);gap:8px}}');
$assert(str_contains($dropdown['markup'], '<!-- wp:navigation ') && str_contains($dropdown['markup'], 'data-blocks-engine-resting-state'), 'the panel is an adopted core/navigation: ' . $dropdown['markup']);
$reset = $openedReset($dropdown['css']);
foreach (array('position:static!important', 'inset:auto!important', 'padding:0!important', 'margin:0!important', 'background:none!important') as $declaration) {
    $assert(str_contains($reset, $declaration), "the opened list sheds what the opened nav states, {$declaration}: {$reset}");
}
$assert(1 !== preg_match('/(?:^|;)(?:display|gap):/', $reset), 'the opened list keeps the display and gap that lay its links out: ' . $reset);

// A list the source frames and places itself keeps its own.
$list = '<ul><li><a href="#one">One</a></li><li><a href="#two">Two</a></li><li><a href="#three">Three</a></li></ul>';
$owned = $openedReset($compile($bar . 'nav ul{position:relative;top:4px;margin:0;padding:6px;list-style:none}@media(max-width:850px){nav{display:none}#toggle{display:block}nav.open{display:block;position:absolute;top:100%;left:0;transform:translateY(2px);padding:20px}}', $list)['css']);
$assert(! str_contains($owned, 'position:static') && ! str_contains($owned, 'padding:0'), 'a list the source places and frames keeps its own: ' . $owned);
$assert(str_contains($owned, 'transform:none!important'), 'a family only the opened nav states is still shed: ' . $owned);

$framed = $openedReset($compile($bar . 'nav ul{margin:0;list-style:none}@media(max-width:850px){nav{display:none}#toggle{display:block}nav.open{display:block;position:absolute;top:100%;left:0;padding:20px}nav.open ul{padding:6px}}', $list)['css']);
$assert(str_contains($framed, 'position:static') && ! str_contains($framed, 'padding:0'), 'a list framed only while its nav is open keeps that frame: ' . $framed);

// An opened class that only shows the menu has nothing to state twice.
$plain = $openedReset($compile($bar . '@media(max-width:850px){nav{display:none}#toggle{display:block}nav.open{display:grid}}')['css']);
$assert('' === $plain, 'an opened class that only shows the menu records no reset: ' . $plain);

echo "captured-dropdown-navigation-container-reset: ok\n";
