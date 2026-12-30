<?php
declare(strict_types=1);

/**
 * Plain-PHP test script — no PHPUnit. A header shows only a menu toggle. The
 * capture opened it and stored the panel: a scrim, focus guards, a layer that
 * paints the sheet, a close button, and the links, inside several wrappers.
 *
 * Core's navigation overlay has its own sheet, focus handling and close
 * button, so none of that chrome is menu content. It must neither stop the
 * links from becoming core/navigation nor lose the colour the sheet had.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failures = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures): void {
    if (! $condition) {
        ++$failures;
        fwrite(STDERR, 'FAIL: ' . $message . ('' !== $detail ? ' - ' . $detail : '') . PHP_EOL);
    }
};

$link = static fn (string $label): string => '<div class="item"><a href="/' . strtolower($label) . '/"><div><p style="color:rgb(250, 250, 250)"><span>' . $label . '</span></p></div></a></div>';
$links = $link('Home') . $link('About') . $link('Work') . $link('Shop');
$icon = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="30" height="30"><path d="M6,6 L18,18 M6,18 L18,6" stroke="#fff"/></svg>';
$close = '<div class="closer"><button type="button" class="icon" aria-label="Close menu">' . $icon . '</button></div>';
$css = '<style>.push{margin-inline-end:auto}.bar{display:flex;align-items:center;position:relative;background:#111}.icon{background:0 0;border:none;display:flex}'
    . '.root{position:absolute;inset:0}.scrim{position:absolute;width:100%;height:100%}.sheet{background:#fff}'
    . '.body{position:relative;display:flex;flex-direction:column;padding:12px}.paint{position:absolute;inset:0;overflow:hidden}.size{width:100%;height:100%}.fill{position:absolute;inset:0}'
    . '.item{padding:12px 16px}.item a{text-decoration:none}</style>';

$runtime = '<script data-blocks-engine-capture-disclosure-runtime="true">' . trim((string) file_get_contents(dirname(__DIR__) . '/fixtures/capture-disclosure-runtime.js')) . '</script>';

$compiledCss = '';
$compile = static function (string $chrome, string $name = 'Navigation Menu', string $popup = 'menu', bool $reported = false) use ($css, $links, $runtime, &$compiledCss): string {
    $panel = '<div class="root"><div role="none" class="scrim"></div><div class="track"><div data-focus-guard="true" tabindex="0"></div>'
        . '<div class="sheet"><div class="body"><div class="paint"><div class="size"><div class="fill" style="background: rgb(20, 20, 20);"></div></div></div>'
        . $chrome . $links . '</div></div><div data-focus-guard="true" tabindex="0"></div></div></div>';
    $html = '<!doctype html><html><head>' . $css . $runtime . '</head><body><main><div class="frame" style="transform: scale(1)"><div class="bar"><div class="push"></div>'
        . '<button type="button" class="icon" aria-label="' . $name . '" data-blocks-engine-capture-dialog-trigger="panel-1" aria-controls="panel-1" aria-expanded="false" aria-haspopup="' . $popup . '">'
        . '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="30" height="30"><path fill="#fff" d="M4 6h16v1H4zM4 12h16v1H4zM4 18h16v1H4z"/></svg></button>'
        . '<div class="data-blocks-engine-capture-dialog data-blocks-engine-capture-dropdown" role="dialog" hidden id="panel-1" data-blocks-engine-capture-dialog-panel="panel-1">' . $panel . '</div>'
        . '</div></div><h1>Title</h1><p>Body text.</p></main></body></html>';
    $result = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'website/index.html',
        'files' => array_merge(
            array(array('path' => 'website/index.html', 'content' => $html)),
            // With an interaction report the wired panel is first adopted as a
            // native dialog, which is how a whole captured site arrives.
            $reported ? array(array('path' => 'interaction-states.json', 'content' => (string) json_encode(array(
                'schema' => 'blocks-engine-capture/captured-interactions/v3',
                'pages' => array(array('sourceUrl' => 'https://example.test/', 'components' => array())),
            )))) : array()
        ),
    ))->toArray();

    $sheets = '';
    array_walk_recursive($result, static function ($value) use (&$sheets): void {
        $sheets .= is_string($value) && str_contains($value, '.is-menu-open') ? $value . "\n" : '';
    });
    $compiledCss = $sheets;

    return (string) ($result['serialized_blocks'] ?? '');
};

// 1. The toggle and its panel are one core/navigation with a core overlay.
foreach (array('wired panel' => false, 'adopted dialog' => true) as $form => $reported) {
    $blocks = $compile($close, reported: $reported);
    $assert(1 === preg_match_all('/<!-- wp:navigation (\{.*?\}) -->/', $blocks, $navigation), $form . ': the toggle and its panel become one core/navigation', $blocks);
    $attrs = (array) json_decode($navigation[1][0] ?? '{}', true);
    $assert('always' === ($attrs['overlayMenu'] ?? null), $form . ': a toggle shown at every width keeps an always-on overlay', $blocks);
    preg_match_all('/<!-- wp:navigation-link \{.*?"label":"([^"]+)","url":"([^"]+)"/', $blocks, $items);
    $assert(array('/home/', '/about/', '/work/', '/shop/') === $items[2], $form . ': every panel link is one navigation item, in order', $blocks);

    // 2. Core supplies the close button and the sheet; the source's are not kept.
    $assert(! str_contains($blocks, 'Close menu') && ! str_contains($blocks, 'authored-button') && ! str_contains($blocks, 'core/html') && ! str_contains($blocks, 'wp:html'), $form . ': the panel chrome leaves no second close control or raw markup', $blocks);
    $assert(! str_contains($blocks, 'panel-1') && ! str_contains($blocks, 'blocks-engine-dialog') && ! str_contains($blocks, 'blocksEngineDialog'), $form . ': no separate dialog remains beside the navigation', $blocks);

    // 3. The sheet's colour is the paint layer's, not the wrapper it covers.
    $assert('rgb(20, 20, 20)' === ($attrs['customOverlayBackgroundColor'] ?? null), $form . ': the overlay keeps the colour of the layer that paints the sheet', $navigation[1][0] ?? $blocks);

    $assert('rgb(250, 250, 250)' === ($attrs['customOverlayTextColor'] ?? null), $form . ': the overlay takes the colour its labels state inside each link', $navigation[1][0] ?? $blocks);

    // Core drops colour functions from a label's inline styles, so a label
    // that states its colour as one would fall back to a wrapper's colour.
    preg_match_all('/<!-- wp:navigation-link (\{.*?\}) \/-->/', $blocks, $rows);
    $labels = array_map(static fn (string $json): string => (string) (json_decode($json, true)['label'] ?? ''), $rows[1]);
    $assert(4 === count($labels) && array() === array_filter($labels, static fn (string $label): bool => ! str_contains($label, 'color:#fafafa') || str_contains($label, 'rgb(')), $form . ': each label states its colour in a form core keeps', implode("\n", $labels));

    // 4. The overlay is fixed. A transformed ancestor of the toggle would hold
    // it inside the header, so that ancestor gives the transform up while open.
    $released = 1 === preg_match('/:root \.([\w-]+):has\(\.wp-block-navigation__responsive-container\.is-menu-open\)\{transform:none!important\}/', $compiledCss, $rule);
    $assert($released && 1 === preg_match('/<div class="[^"]*\b' . preg_quote($rule[1] ?? 'none', '/') . '\b/', $blocks), $form . ': a transformed ancestor of the toggle releases the open overlay', $blocks);

    // 5. An empty item with an auto margin is what holds the toggle at the far edge.
    $push = strpos($blocks, 'wp-block-group push');
    $assert(false !== $push && $push < strpos($blocks, '<!-- wp:navigation '), $form . ': the empty item that pushes the toggle across the row is kept before it', $blocks);
}

// 6. Anything that is not chrome is content the overlay does not replace.
foreach (array(
    'a second action' => '<div class="tools"><button type="button" class="icon" aria-label="Search">' . $icon . '</button></div>',
    'text' => '<div class="note">Open every day</div>',
    'an image' => '<div class="logo"><img src="/logo.png" alt="Logo"></div>',
    'a field' => '<div class="find"><input type="search" name="s" aria-label="Find"></div>',
) as $name => $content) {
    $kept = $compile($close . $content);
    $marker = array('a second action' => 'Search', 'text' => 'Open every day', 'an image' => 'logo.png', 'a field' => 'Find')[$name];
    $assert(str_contains($kept, $marker) && ! str_contains($kept, 'wp:navigation') && str_contains($kept, 'data-blocks-engine-capture-dialog-panel="panel-1"') && str_contains($kept, 'Close menu'), 'a panel with ' . $name . ' stays a dialog with its own close button', $kept);
}

// 7. The same links behind a control that is not a menu toggle stay a panel.
foreach (array(
    'a share dropdown' => array('Share', 'menu'),
    'an account dropdown' => array('Your account', 'menu'),
    'an ordinary dialog' => array('Store details', 'dialog'),
) as $name => [$label, $popup]) {
    $kept = $compile($close, $label, $popup);
    $assert(! str_contains($kept, 'wp:navigation') && str_contains($kept, '/shop/') && str_contains($kept, 'Close menu'), $name . ' does not become navigation', $kept);
}

// 8. The same links in the page, with no toggle or panel, stay content.
$plain = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'website/index.html',
    'files' => array(array('path' => 'website/index.html', 'content' => '<!doctype html><html><head>' . $css . '</head><body><main><h1>Title</h1><div class="body"><div class="paint"></div>' . $links . '</div></main></body></html>')),
))->toArray()['serialized_blocks'] ?? '';
$assert(! str_contains($plain, 'wp:navigation') && str_contains($plain, '/shop/'), 'a plain link list does not become navigation', $plain);

if (0 < $failures) {
    fwrite(STDERR, $failures . " failure(s)\n");
    exit(1);
}
echo "captured-menu-panel-chrome-navigation: ok\n";
