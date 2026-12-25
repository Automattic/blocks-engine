<?php
declare(strict_types=1);

/**
 * `role="contentinfo"` or `role="banner"` on an element inside page content
 * does not make it page chrome when the document has a native page-level
 * `<footer>` or `<header>`: the native landmark keeps its place in the shared
 * shell and the element stays an ordinary group. Without a native landmark,
 * or on a device copy of the page chrome, the role still names it.
 */

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$header = static fn(string $language): string => '<header class="top"><nav><a href="/">Home ' . $language . '</a><a href="/about/">About</a></nav></header>';
$footer = static fn(string $language): string => '<footer class="bottom"><div class="cols"><p>Contact ' . $language . '</p><p>Copyright Example</p></div></footer>';
$compile = static function (string $rates) use ($header, $footer): array {
    $files = array();
    foreach (array('index' => 'en', 'about/index' => 'en', 'team/index' => 'en', 'rates/index' => 'en', 'ar/index' => 'ar', 'ar/about/index' => 'ar', 'ar/team/index' => 'ar') as $route => $language) {
        $content = 'rates/index' === $route ? $rates : '<div class="box"><h1>' . $route . '</h1><p>Text of ' . $route . '.</p></div>';
        $files[] = array('path' => 'website/' . $route . '.html', 'content' => '<!doctype html><html lang="' . $language . '"><head><title>' . $route . '</title><style>.cols{display:flex}.note{color:#345}</style></head><body>' . $header($language) . $content . $footer($language) . '</body></html>');
    }
    return (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => $files))->toArray();
};
$membership = static function (array $result): array {
    $groups = array();
    foreach ($result['source_reports']['compiled_site']['inline_shell_artifacts'] ?? array() as $shell) $groups[$shell['slug']] = $shell['source_paths'];
    ksort($groups);
    return $groups;
};
$transform = static fn(string $body): string => (new HtmlTransformer())->transform('<!doctype html><html><head><title>Rates</title></head><body>' . $body . '</body></html>', array('preserve_shell_landmarks' => true))->toArray()['serialized_blocks'];

foreach (array('contentinfo' => array('footer', 'Footer'), 'banner' => array('header', 'Header')) as $role => [$tag, $name]) {
    $box = static fn(string $attribute): string => '<div class="box"><h1>Rates</h1><div class="note"' . $attribute . '><p>Prices vary by length.</p></div><p>Table</p></div>';
    $plain = $membership($compile($box('')));
    $withRole = $membership($compile($box(' role="' . $role . '"')));
    $assert(4 === count($plain) && $plain === $withRole, $role . ': the role does not change which pages share a shell: ' . json_encode($withRole));

    // One landmark in the page; the element is a plain, unnamed group.
    $blocks = $transform($header('en') . $box(' role="' . $role . '"') . $footer('en'));
    $assert(1 === substr_count($blocks, '<' . $tag) && 1 === substr_count($blocks, '"name":"' . $name . '"'), $role . ': the page has one ' . $tag . ': ' . $blocks);
    $assert(1 === preg_match('/<div class="[^"]*\bnote\b/', $blocks), $role . ': the element stays a div.');

    $rowsKeepingTheRole = array(
        'the only landmark of its kind' => ('header' === $tag ? '' : $header('en')) . $box(' role="' . $role . '"') . ('footer' === $tag ? '' : $footer('en')),
        'beside a card with its own ' . $tag => '<div class="page"><div class="card"><p>Card</p><' . $tag . '>Card ' . $tag . '</' . $tag . '></div>' . $box(' role="' . $role . '"') . '</div>',
        'a device copy beside the native landmark' => '<div class="page">' . $header('en') . '<p>Text</p><div class="phone"><div class="note" role="' . $role . '"><p>Phone</p></div></div>' . $footer('en') . '</div>',
        'the landmark of a phone copy of the page' => 'footer' === $tag
            ? '<div class="phone">' . $header('en') . '<p>Text</p><div class="note" role="contentinfo"><p>Phone</p></div></div>' . $footer('en')
            : $header('en') . '<div class="phone"><div class="note" role="banner"><p>Phone</p></div><p>Text</p>' . $footer('en') . '</div>',
    );
    foreach ($rowsKeepingTheRole as $case => $body) {
        $assert(1 === preg_match('/<' . $tag . ' class="[^"]*\bnote\b/', $transform($body)), $role . ': still a ' . $tag . ' when it is ' . $case . '.');
    }
}

echo "role-only landmark in content: ok\n";
