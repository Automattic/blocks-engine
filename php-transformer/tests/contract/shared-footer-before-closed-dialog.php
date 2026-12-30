<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// A dialog that is closed in the capture renders nothing, so a footer it
// follows still ends the page: the footer is one shared part and each dialog
// stays in its own page. Anything visible after the footer keeps it in place.
$assert = static function (bool $condition, string $message): void { if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); } };
$routes = array('index.html' => 'Home', 'about/index.html' => 'About', 'contact/index.html' => 'Contact');
$cases = array(
    'closed dialog' => array('<div role="dialog" aria-hidden="true"><p>Dialog {title}</p></div>', true),
    'wrapped closed dialog' => array('<div class="outer"><div class="layer"><div role="dialog" aria-hidden="true"><p>Dialog {title}</p></div></div></div>', true),
    'closed dialog beside one every page repeats' => array('<div class="layer"><div role="dialog" aria-hidden="true"><p>Dialog {title}</p></div></div><div role="dialog" hidden><p>Repeated</p></div>', true),
    'open dialog' => array('<div role="dialog"><p>Dialog {title}</p></div>', false),
    'visible note beside a closed dialog' => array('<div class="layer"><p>Note {title}</p><div role="dialog" aria-hidden="true"><p>Dialog {title}</p></div></div>', false),
);
$view = static fn(string $id, string $footerId, string $title, string $tail): string => '<div id="' . $id . '"><main><h1>' . $title . '</h1><p>Body ' . $title . '</p></main>'
    . '<section id="' . $footerId . '"><p>Shared footer copy</p></section>' . str_replace('{title}', $title, $tail) . '</div>';
$device = static fn(string $name, string $body): string => '<div class="data-blocks-engine-capture-' . $name . '-document" data-blocks-engine-capture-document-scope="">' . $body . '</div>';
$layouts = array(
    'plain page' => array(1, static fn(string $title, string $tail): string => $view('frame', 'footer', $title, $tail)),
    'desktop and mobile documents' => array(2, static fn(string $title, string $tail): string => $device('desktop', $view('frame', 'footer', $title, $tail))
        . $device('mobile', $view('frame--data-blocks-engine-capture-mobile', 'footer--data-blocks-engine-capture-mobile', $title, $tail))),
);

foreach ($layouts as $layout => [$copies, $body]) {
    foreach ($cases as $case => [$tail, $shared]) {
        $label = "{$layout}, {$case}";
        $files = array();
        foreach ($routes as $path => $title) $files[$path] = '<!doctype html><html><head><title>' . $title . '</title></head><body>' . $body($title, $tail) . '</body></html>';
        $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
        WordPressSitePlan::assertValid($plan);
        $footers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'footer' === $part['area']));
        $assert(($shared ? 1 : 0) === count($footers), "{$label}: " . ($shared ? 'one shared footer part' : 'no footer part') . ', found ' . json_encode(array_column($footers, 'slug')));
        if ($shared) $assert(str_contains($footers[0]['canonical_block_markup'], 'Shared footer copy'), "{$label}: the part holds the footer.");
        $assert(3 === count($plan['pages']), "{$label}: every route is a page.");
        foreach ($plan['pages'] as $page) {
            $markup = $page['canonical_block_markup'];
            $assert($copies === substr_count($markup, 'Dialog ' . $page['title']), "{$label}: {$page['title']} keeps its own dialog: {$markup}");
            $assert($copies === substr_count($markup, 'Dialog '), "{$label}: {$page['title']} holds no other page's dialog: {$markup}");
            $assert(($shared ? 0 : $copies) === substr_count($markup, 'Shared footer copy'), "{$label}: {$page['title']} " . ($shared ? 'keeps no footer copy' : 'keeps its footer') . ": {$markup}");
        }
        foreach (array_merge($plan['templates'], $plan['template_parts']) as $document) {
            $assert(!str_contains($document['canonical_block_markup'], 'Dialog '), "{$label}: {$document['slug']} serves other routes and holds no page's dialog: {$document['canonical_block_markup']}");
        }
    }
}

echo "shared-footer-before-closed-dialog: ok\n";
