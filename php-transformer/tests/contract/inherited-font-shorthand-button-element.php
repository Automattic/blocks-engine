<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Filled and outline links, filter chips, an icon button and a form submit
// share no corner, padding, weight or paint. A `button{font:inherit}` reset
// gives every control the typeface around it, as the links have. That is the
// one thing they all share, so the button element states it, as inheritance.
// `--fixture` prints the pages for inherited-font-shorthand-button-element-browser.mjs.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException('inherited-font-shorthand-button-element: ' . $message);
};
$look = '.action{display:inline-block;padding:9px 21px;border:1px solid #742b47;border-radius:3px;background:#742b47;color:#fcf7ef;font-size:15px;font-weight:620;text-decoration:none;cursor:pointer}'
    . '.action:hover{background:#512032;border-color:#512032}'
    . '.action-line{background:transparent;color:#512032}.action-line:hover{color:#fcf7ef}'
    . '.chips button{padding:5px 14px;border:1px solid #cbb;border-radius:2px;background:#fcf7ef;color:#614b54;font-size:14px}'
    . '.chips button:hover{background:#ecd9d7;color:#512032}'
    . '.close{padding:0;border:0;background:transparent;color:#333;font-size:26px}';
$compile = static function (string $reset) use ($look): array {
    $css = 'body{font-family:Georgia,serif;font-size:16px;color:#222;background:#fff}' . $reset . $look;
    $routes = array(
        'index.html' => array('Home', '<div><a class="action" href="about.html">Read more</a></div>'),
        'about.html' => array('About', '<div><a class="action action-line" href="tools.html">See tools</a></div>'),
        'tools.html' => array('Tools', '<div class="chips"><button type="button">Small</button> <button type="button">Large</button></div>'),
        'gallery.html' => array('Gallery', '<button class="close" type="button" aria-label="Close">×</button>'),
        'contact.html' => array('Contact', '<form action="https://example.com/s" method="post"><input type="email" name="email"><button class="action" type="submit">Send</button></form>'),
    );
    $files = array();
    foreach ($routes as $route => [$title, $content]) {
        $files[$route] = '<!doctype html><html><head><title>' . $title . '</title><style>' . $css . '</style></head><body><main><h1>' . $title . '</h1><p>Short introduction.</p><section>' . $content . '</section></main></body></html>';
    }
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
    $theme = null;
    foreach ($result['source_reports']['wordpress_site_plan']['writes'] as $write) {
        if ('theme.json' === $write['target_path']) $theme = json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR);
    }
    return array($files, $result, $theme, $theme['styles']['elements']['button'] ?? null);
};

[$files, $result, $theme, $button] = $compile('button,input{font:inherit}');
if (in_array('--fixture', $argv, true)) {
    $plan = $result['source_reports']['wordpress_site_plan'];
    $carrier = '';
    foreach ($plan['runtime_declarations'] as $row) foreach ($row['payload']['entities'] ?? array() as $entity) foreach ($entity['controls'] ?? array() as $control) {
        if ('submit' === ($control['type'] ?? '')) $carrier = implode(' ', $control['control_carrier_classes'] ?? array());
    }
    $pages = $rootClasses = array();
    foreach ($plan['pages'] as $page) {
        $pages[basename($page['source_path'])] = $page['canonical_block_markup'];
        $rootClasses[basename($page['source_path'])] = $page['document_metadata']['root_attributes']['class'] ?? '';
    }
    // The form provider saves its own core/button around the control carrier.
    $pages['contact.html'] = '<div class="wp-block-buttons ' . $carrier . '"><div class="wp-block-button ' . $carrier . '"><button type="submit" class="wp-block-button__link wp-element-button">Send</button></div></div>';
    echo json_encode(array(
        'source' => $files,
        'pages' => $pages,
        'root_classes' => $rootClasses,
        'css' => implode("\n", array_column(array_filter($result['assets'], static fn(array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content')),
        'settings' => $theme['settings'],
        'button' => $button,
    ), JSON_THROW_ON_ERROR);
    return;
}
$expected = array('typography' => array('fontFamily' => 'inherit'));
$assert($expected === $button, 'the shared typeface, and nothing the buttons differ on, is the button element: ' . json_encode($button));
// Without the reset the controls render the user agent's own control font.
[, , , $unset] = $compile('');
$assert(null === $unset, 'controls in the control font share nothing with the links: ' . json_encode($unset));
echo "inherited font shorthand button element ok\n";
