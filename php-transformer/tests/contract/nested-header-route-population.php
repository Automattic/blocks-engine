<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;

// The single-document routes establish the default header; the two posts
// used to share a detached device bundle ahead of post-content instead.
$files = array();
foreach (array('index', 'about', 'contact', 'first', 'second') as $slug) {
    $nested = in_array($slug, array('first', 'second'), true);
    $main = '<main><p>Unique body of ' . $slug . '</p></main>';
    $brand = '<a href="/index.html">Site brand</a>';
    $body = '<header>' . $brand . '</header>' . $main;
    if ($nested) {
        $body = '';
        foreach (array('desktop', 'mobile') as $device) {
            $suffix = 'desktop' === $device ? '' : '--mobile';
            $body .= '<div class="data-blocks-engine-capture-' . $device . '-document" data-blocks-engine-capture-document-scope="">'
                . '<div class="page_body"><div class="centered"><header><div id="Header1' . $suffix . '">' . $brand . '</div><p>' . $device . '</p></header>' . $main . '</div></div></div>';
        }
    }
    $files[] = array(
        'path' => $slug . '.html',
        'metadata' => array('post_type' => $nested ? 'post' : 'page'),
        'content' => '<html><head><title>' . $slug . '</title><link rel="stylesheet" href="layout.css"></head><body>' . $body . '</body></html>',
    );
}
$files[] = array('path' => 'layout.css', 'content' => '.page_body{margin-left:284px}.centered{max-width:922px;margin:0 117px}.page_body header a{color:navy}');
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
$pages = array_column($plan['pages'], null, 'source_path');
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
foreach (array('first.html', 'second.html') as $path) {
    $page = $pages[$path];
    $document = HtmlSerialization::parseDocument($page['canonical_block_markup']);
    $xpath = new DOMXPath($document);
    foreach (array('Header1', 'Header1--mobile') as $id) {
        $query = '//*[contains(concat(" ",normalize-space(@class)," ")," page_body ")]//*[contains(concat(" ",normalize-space(@class)," ")," centered ")]//header//*[@id="' . $id . '"]';
        if (1 !== $xpath->query($query)->length) {
            throw new RuntimeException($path . ': ' . $id . ' must stay inside the wrappers styled by the stylesheet.');
        }
    }
    $template = $templates[$page['route_template'] ?? 'single'];
    if (str_contains($template, '"area":"header"')) {
        throw new RuntimeException($path . ': Its template must not render a second header.');
    }
}
echo "nested header route population: passed\n";
