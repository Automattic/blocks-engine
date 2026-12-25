<?php
declare(strict_types=1);

// A builder prints a recent post's date without its year ("28 janv."). The
// post's own day renders as its date whether or not the year is written, and
// another day stays authored copy.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$failures = 0;
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n"); ++$failures; }
};
$post = static fn(string $title, string $published, string $date, string $body): string => '<!DOCTYPE html><html lang="fr"><head><title>' . $title . '</title><meta property="article:published_time" content="' . $published . '"><script type="application/ld+json">{"@type":"BlogPosting","headline":"' . $title . '","datePublished":"' . $published . '"}</script></head><body><article><p><span>' . $date . '</span></p><h1>' . $title . '</h1><p>' . $body . '</p></article></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<!DOCTYPE html><html><head><title>Accueil</title></head><body><main><h1>Accueil</h1><p>Bienvenue.</p></main></body></html>',
    'post/ancien/index.html' => $post('Premier article', '2026-02-04T09:13:20.281Z', '4 févr.', 'Un premier texte assez long.'),
    'post/recent/index.html' => $post('Article récent', '2026-01-28T13:44:01.040Z', '28 janv.', 'Un second texte, tout autre.'),
    'post/autre/index.html' => $post('Autre jour', '2026-07-13T12:25:58.230Z', '13 juil.', 'Un troisième texte différent.</p><p>14 juil.'),
)))->toArray();
$plan = (new WordPressSitePlan())->fromCompilerResult($result);
WordPressSitePlan::assertValid($plan);
$pages = array_column($plan['pages'], null, 'source_path');
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$rendered = static fn(string $path): string => ($templates[$pages[$path]['route_template'] ?? 'single'] ?? $templates['single'] ?? '') . $pages[$path]['canonical_block_markup'];

foreach (array('ancien' => '4 févr.', 'recent' => '28 janv.', 'autre' => '13 juil.') as $name => $date) {
    $markup = $rendered("post/{$name}/index.html");
    $assert(1 === preg_match('/<!-- wp:post-date \{[^\n]*"format":"j M\."/', $markup), "{$name}: a yearless date naming the post's own day renders from post data, as written");
    $assert(!str_contains($markup, $date), "{$name}: the yearless date is not kept as static copy");
}
$assert(str_contains($pages['post/autre/index.html']['canonical_block_markup'], '14 juil.'), 'A yearless date naming another day stays authored copy');
if ($failures > 0) exit(1);
echo "Yearless post date passed.\n";
