<?php

declare(strict_types=1);

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

// The same footer sits at different DOM paths. Each route's CSS must match
// the shared part, while keeping each link's own artwork.
$icons = array(
    'linkedin' => 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAYAAABytg0kAAAAD0lEQVR4AWOAgv9MDFAAAAoaAQKyxdqLAAAAAElFTkSuQmCC',
    'facebook' => 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAYAAABytg0kAAAAD0lEQVR4AWNkYGD4z4AMAA4WAQGUfgbsAAAAAElFTkSuQmCC',
);
$footer = '<footer class="site-footer"><p>Find our bakery online</p><ul class="profiles">';
$files = array();
foreach ($icons as $service => $bytes) {
    $profile = 'linkedin' === $service ? 'company/example-bakery' : 'example-bakery';
    $footer .= '<li><a href="https://www.' . $service . '.com/' . $profile . '"><img src="/' . $service . '.png" alt="' . ucfirst($service) . '" width="24" height="24" data-blocks-engine-capture-glyph-color="#000000"></a></li>';
    $files[] = array('path' => $service . '.png', 'content_base64' => $bytes, 'mime_type' => 'image/png');
}
$footer .= '</ul></footer>';
$routes = array('index.html', 'menu/index.html');
foreach ($routes as $i => $path) {
    $files[] = array('path' => $path, 'content' => '<!doctype html><html><head><title>Example Bakery</title></head><body>'
        . '<main><h1>' . ($i ? 'Menu' : 'Welcome') . '</h1></main>'
        . ($i ? '<div><p>Specials change weekly.</p></div>' : '')
        . '<div>' . $footer . '</div></body></html>');
}

$compiler = new ArtifactCompiler();
$artifact = array('entrypoint' => 'index.html', 'files' => $files);
$shared = $compiler->prepareShared($artifact);
$receipts = $compiler->compilePreparedPages($shared, $compiler->preparePages($artifact, $shared));
$plan = $compiler->compose($shared, $receipts)->toWordPressSitePlanView()['wordpress_site_plan'];
$parts = array_filter($plan['template_parts'], static fn (array $part): bool => 'footer' === ($part['area'] ?? null));
$markup = implode("\n", array_column($parts, 'canonical_block_markup'));
if (1 !== count($parts) || 2 !== preg_match_all('/<!-- wp:social-link (\{.*?\}) \/-->/', $markup, $links)) {
    throw new RuntimeException('Expected two native social links in one shared footer.');
}

// Any route's stylesheet can supply the mask. Do not rely on the selected
// footer's original stylesheet also being delivered on every route.
foreach ($receipts as $receipt) {
    $path = $receipt['page_id'];
    $artwork = array();
    foreach ($receipt['compiled_documents'][$path]['assets'] as $asset) {
        preg_match_all('/:is\(\.([\w-]+)>a,button\.\1\)>svg\{[^{}]*?mask:url\("data:image\/png;base64,([^"]+)"\)/', (string) ($asset['content'] ?? ''), $rules, PREG_SET_ORDER);
        foreach ($rules as [, $class, $bytes]) {
            $artwork[$class][$bytes] = true;
        }
    }
    foreach ($links[1] as $json) {
        $link = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $classes = explode(' ', $link['className']);
        $masks = array();
        foreach ($classes as $class) {
            $masks += $artwork[$class] ?? array();
        }
        if (array($icons[$link['service']]) !== array_keys($masks)) {
            throw new RuntimeException('The route stylesheet must paint each shared footer link with its own drawing: ' . $path);
        }
    }
}

echo "Shared footer social artwork passed\n";
