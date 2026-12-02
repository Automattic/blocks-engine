<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$files = require dirname(__DIR__) . '/fixtures/canvas-page-shared-chrome.php';
// The same entry document is also published at a second path. Its whole
// canvas repeats on two routes, but that is one document, not shared chrome.
foreach (array('distinct routes' => $files, 'entry published twice' => $files + array('home.html' => $files['index.html'])) as $label => $site) {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $site))->toArray();
    $plan = (new WordPressSitePlan())->fromResult($result);
    $parts = array();
    foreach ($plan['template_parts'] as $part) $parts[$part['area']][] = $part;
    $assert(1 === count($parts['header'] ?? array()) && 1 === count($parts['footer'] ?? array()), "$label: one header and one footer part: " . json_encode(array_column($plan['template_parts'], 'slug')));
    $header = $parts['header'][0]['canonical_block_markup'];
    $assert(str_contains($header, '<!-- wp:navigation ') && str_contains($header, 'Example Org') && str_contains($header, 'Community programs since 1990'), "$label: header part holds the repeated navigation, wordmark and tagline");
    foreach (array('Welcome to our programs', 'Get in touch', 'Regional volunteer award', 'Write to us') as $copy) $assert(!str_contains($header, $copy), "$label: header part must not hold page copy: $copy");
    $assert(str_contains($parts['footer'][0]['canonical_block_markup'], '© 2026 Example Org'), "$label: footer part holds the footer band");
    foreach ($plan['templates'] as $template) {
        $markup = $template['canonical_block_markup'];
        foreach (array('header', 'footer') as $area) $assert(str_contains($markup, '"slug":"' . $parts[$area][0]['slug'] . '"'), "$label: template {$template['slug']} must place the $area part");
        if ('front-page' === $template['slug'] || str_starts_with($template['slug'], 'page')) {
            $assert(1 === preg_match('~<div id="canvas-inner"[^>]*>\s*<!-- wp:template-part [^>]*"area":"header"[^>]*-->\s*<!-- wp:post-content\b[^>]*-->\s*</div><!-- /wp:group -->\s*</div><!-- /wp:group -->\s*<!-- wp:template-part [^>]*"area":"footer"~', $markup), "$label: template {$template['slug']} keeps the header and post content inside the canvas and the footer outside");
        }
    }
    foreach ($plan['pages'] as $page) {
        $markup = $page['canonical_block_markup'];
        $assert(!str_contains($markup, 'wp:template-part') && !str_contains($markup, 'wp:navigation') && !str_contains($markup, 'Example Org'), "$label: {$page['source_path']} keeps no shared chrome in its content");
        $assert(1 === preg_match('/Welcome to our programs|Regional volunteer award|Write to us/', $markup), "$label: {$page['source_path']} keeps its own content");
    }
}
fwrite(STDOUT, "Canvas page shared chrome tests passed\n");
