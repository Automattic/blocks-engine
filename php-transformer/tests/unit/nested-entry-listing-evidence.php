<?php
declare(strict_types=1);

// A listing may link dated entries more than one segment below it
// (/journal/entry/<id>/<slug>/). Each entry's own folder then holds only that
// entry, so the listing that links them is the parent that proves them posts.

require dirname(__DIR__, 2) . '/vendor/autoload.php';
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message, mixed $context = null): void { if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n" . (null === $context ? '' : json_encode($context, JSON_UNESCAPED_SLASHES) . "\n")); exit(1); } };
$plan = static function (array $files): array {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
    return array_column((new WordPressSitePlan())->fromCompilerResult($result)['pages'], null, 'source_path');
};
$entries = array('entry/101/first-light' => 'First Light', 'entry/102/second-wind' => 'Second Wind', 'entry/103/third-rail' => 'Third Rail');
$site = static function (array $listed, bool $dated = true) use ($entries): array {
    $files = array('index.html' => '<main><h1>Home</h1><a href="/journal/">Journal</a></main>');
    $cards = '';
    foreach ($entries as $route => $title) {
        if (in_array($route, $listed, true)) $cards .= '<a href="/journal/' . $route . '/index.html"><span class="entry-date">July 1, 2021</span><h3>' . $title . '</h3></a>';
        $files["journal/{$route}/index.html"] = '<html><head><title>' . $title . ' - Entry</title></head><body><main><h1>' . $title . '</h1>' . ($dated ? '<span class="entry-date">July 1, 2021</span>' : '') . '<p>Body text of the entry.</p></main></body></html>';
    }
    $files['journal/index.html'] = '<main><h1>Journal</h1>' . $cards . '</main>';
    return $files;
};
$all = array_keys($entries);

$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $site($all)))->toArray();
$sitePlan = (new WordPressSitePlan())->fromCompilerResult($result);
$assert(array() === $sitePlan['taxonomy_entities'], 'the entries\' own folders are not categories', $sitePlan['taxonomy_entities']);
$pages = array_column($sitePlan['pages'], null, 'source_path');
$assert('page' === $pages['journal/index.html']['post_type'], 'the listing stays a page', $pages['journal/index.html']['content_decision']);
foreach ($entries as $route => $title) {
    $page = $pages["journal/{$route}/index.html"];
    $assert('post' === $page['post_type'], "{$route} is a post", $page['content_decision']);
    $assert('2021-07-01T00:00:00Z' === ($page['publication_timestamp'] ?? null), "{$route} keeps its visible date", $page['publication_timestamp'] ?? null);
    $assert(array('html:visible-date', 'listing:ancestor') === array_column($page['content_decision']['evidence'], 'source'), "{$route} cites its date and its listing", $page['content_decision']);
    $assert($title === $page['title'], "{$route} is named by its headline", $page['title']);
    $assert("/journal/{$route}" === $page['route']['path'], "{$route} keeps its route", $page['route']);
}
$assert(array() === array_filter($pages, static fn(array $page): bool => !empty($page['synthetic'])), 'no placeholder pages stand in for the entries\' folders', array_keys($pages));

// Dates alone do not make a post: the ancestor must link the entry.
$pages = $plan($site(array()));
foreach ($all as $route) $assert('page' === $pages["journal/{$route}/index.html"]['post_type'], "unlinked: {$route} stays a page", $pages["journal/{$route}/index.html"]['content_decision']);

// One linked entry is not a listing.
$pages = $plan($site(array($all[0])));
foreach ($all as $route) $assert('page' === $pages["journal/{$route}/index.html"]['post_type'], "single link: {$route} stays a page", $pages["journal/{$route}/index.html"]['content_decision']);

// Links without publication evidence do not make posts either.
$undated = $site($all, false);
$undated['journal/index.html'] = str_replace('<span class="entry-date">July 1, 2021</span>', '', $undated['journal/index.html']);
$pages = $plan($undated);
foreach ($all as $route) $assert('page' === $pages["journal/{$route}/index.html"]['post_type'], "undated: {$route} stays a page", $pages["journal/{$route}/index.html"]['content_decision']);

// An entry linked only from the listing's numbered page is still listed.
$paged = $site(array($all[0], $all[1]));
$paged['journal/page/2/index.html'] = '<main><h1>Journal</h1><a href="/journal/' . $all[2] . '/index.html"><span class="entry-date">July 1, 2021</span><h3>Third Rail</h3></a></main>';
$pages = $plan($paged);
foreach ($all as $route) $assert('post' === $pages["journal/{$route}/index.html"]['post_type'], "numbered listing page: {$route} is a post", $pages["journal/{$route}/index.html"]['content_decision']);

// The entries outnumber the site's pages; as posts they no longer pick the
// column a page the owner adds later renders in.
$columns = $site($all);
foreach ($all as $route) $columns["journal/{$route}/index.html"] = str_replace('<main>', '<main style="max-width:704px;margin:0 auto">', $columns["journal/{$route}/index.html"]);
foreach (array('about', 'contact') as $slug) $columns["{$slug}/index.html"] = '<html><head><title>' . ucfirst($slug) . '</title></head><body><main style="max-width:800px;margin:0 auto"><h1>' . ucfirst($slug) . '</h1><p>Body text of the page.</p></main></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $columns))->toArray();
$templates = array_column((new WordPressSitePlan())->fromCompilerResult($result)['templates'], 'canonical_block_markup', 'slug');
$authored = $templates['authored-page'] ?? '';
$assert(str_contains($authored, '800px') && !str_contains($authored, '704px'), 'a new page takes the pages\' column, not the entries\'', $authored);

fwrite(STDOUT, "nested entry listing evidence tests: passed\n");
