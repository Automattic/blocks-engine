<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

// Pages that share one root design but each put a page class on <body>
// whose own rule restates the shared background and text colour keep that
// class on the WordPress body, where it outranks Global Styles' `body` rule.
// The restated colours must leave the body to Global Styles, including the
// colour a `background` shorthand paints under an image: the image stays on
// the body, its colour does not. A colour a page sets apart from the shared
// one stays.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$page = static fn(string $class, string $title): string => '<!doctype html><html><head><link rel="stylesheet" href="/style.css">' . ('' === $class ? '' : '<link rel="stylesheet" href="/' . $class . '.css">') . '</head><body' . ('' === $class ? '' : ' class="' . $class . '"') . '><main><h1>' . $title . '</h1><p>Copy with <a href="/x/">a link</a>.</p></main></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page('', 'Home'),
    'plain/index.html' => $page('plain-page', 'Plain'),
    'photo/index.html' => $page('photo-page', 'Photo'),
    'tinted/index.html' => $page('tinted-page', 'Tinted'),
    'style.css' => ':root{--paper:#f2d5d5;--ink:#030ba6}html,body{margin:0;font-family:Arial,sans-serif;background:var(--paper)}body{color:var(--ink)}',
    'plain-page.css' => '.plain-page{background:#F2D5D5;color:#030BA6}',
    'photo-page.css' => ".photo-page{background:#F2D5D5 url('/media/paper.png') center center / cover fixed no-repeat;color:#030BA6;overflow-x:hidden}",
    'tinted-page.css' => '.tinted-page{background:#F2D5D5;color:#D98282}',
    'media/paper.png' => (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8/5+hHgAHggJ/PchI7wAAAABJRU5ErkJggg=='),
)))->toWordPressSitePlanView()['wordpress_site_plan'];
$theme = array();
foreach ($plan['writes'] as $write) {
    if ('theme.json' === $write['target_path']) $theme = json_decode($write['payload']['data'], true);
}
$assert('var:preset|color|base' === ($theme['styles']['color']['background'] ?? null) && 'var:preset|color|contrast' === ($theme['styles']['color']['text'] ?? null), 'The shared body colours are the root Global Styles: ' . json_encode($theme['styles'] ?? null));
// Each page class's top-level rules, as [selector, declarations] pairs.
$rules = array();
foreach ($plan['assets'] as $asset) {
    if (!is_array($asset) || 'css' !== ($asset['kind'] ?? null)) continue;
    (new CssStylesheetTransformer())->visitStyleRules((string) ($asset['content'] ?? ''), static function (string $selector, string $body, array $ancestors) use (&$rules): void {
        if (array() !== $ancestors) return;
        foreach (CssStylesheetTransformer::splitSelectorList($selector) ?? array($selector) as $arm) {
            if (!preg_match('/\.((?:plain|photo|tinted)-page)(?![\w-])/', $arm, $class)) continue;
            $declarations = array();
            foreach (CssRuleAnalyzer::declarationList($body) as $declaration) $declarations[$declaration['name']] = $declaration['value'];
            $rules[$class[1]][] = array(trim($arm), $declarations);
        }
    });
}
$onBody = static fn(string $class): array => array_merge(array(), ...array_map(static fn(array $rule): array => $rule[1], array_filter($rules[$class] ?? array(), static fn(array $rule): bool => !str_contains($rule[0], ':not(:where(body))') && !str_contains($rule[0], 'editor-styles-wrapper'))));
$offBody = static fn(string $class): array => array_merge(array(), ...array_map(static fn(array $rule): array => $rule[1], array_filter($rules[$class] ?? array(), static fn(array $rule): bool => str_contains($rule[0], ':not(:where(body))'))));
$paints = static fn(array $declarations): bool => (bool) preg_grep('/f2d5d5/i', array_intersect_key($declarations, array('background' => true, 'background-color' => true)));
foreach (array('plain-page', 'photo-page', 'tinted-page') as $class) {
    $assert(!$paints($onBody($class)), ".$class must leave the shared background colour to Global Styles on the body: " . json_encode($rules[$class] ?? null));
    $assert($paints($offBody($class)), ".$class keeps its background colour for other elements wearing it: " . json_encode($rules[$class] ?? null));
}
foreach (array('plain-page', 'photo-page') as $class) $assert(!isset($onBody($class)['color']), ".$class must leave the shared text colour to Global Styles on the body: " . json_encode($rules[$class]));
$photo = $onBody('photo-page');
$assert(str_contains($photo['background-image'] ?? '', 'paper.png') && 'cover' === ($photo['background-size'] ?? null) && 'fixed' === ($photo['background-attachment'] ?? null) && 'no-repeat' === ($photo['background-repeat'] ?? null) && 'center center' === ($photo['background-position'] ?? null) && isset($photo['overflow-x']), 'The body keeps the image and the rest of the shorthand: ' . json_encode($rules['photo-page']));
$assert(str_contains($onBody('tinted-page')['color'] ?? '', 'D98282'), 'A text colour the page sets apart from the shared one stays on the body: ' . json_encode($rules['tinted-page'] ?? null));
echo "Body page class background yields to Global Styles passed\n";
