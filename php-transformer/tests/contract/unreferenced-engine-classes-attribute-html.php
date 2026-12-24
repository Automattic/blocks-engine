<?php
declare(strict_types=1);

/**
 * A navigation link keeps its rich label as HTML inside a block attribute.
 * The classes in that HTML are class lists like any other, so an engine class
 * only such a label and other class lists carry, and no delivered stylesheet
 * or script names, is dropped from all of them. One label must not keep the
 * class on every element of the site.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\UnreferencedEngineClasses;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

$css = 'header{display:flex;gap:20px}nav{display:flex;gap:12px}.arrow{color:#900;margin-left:4px}.tile{display:flex;gap:8px}.mark{color:#090}';
$page = static fn (string $title): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="site.css"></head><body>'
    . '<header><a href="index.html">Site</a><nav><a href="index.html">Home</a><a href="about.html">About <span class="arrow">&#8599;</span></a></nav></header>'
    . '<main><h1>' . $title . ' <span class="mark">page</span></h1><div class="tile"><span class="mark">*</span><p>Text</p></div></main></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'site.css' => $css,
    'index.html' => $page('Home'),
    'about.html' => $page('About'),
)))->toWordPressSitePlanView()['wordpress_site_plan'];

$menus = implode("\n", array_column($plan['menus'], 'block_markup'));
$markup = $menus;
foreach (array('pages', 'template_parts', 'templates', 'synced_patterns') as $group) {
    foreach ($plan[$group] ?? array() as $unit) $markup .= "\n" . ($unit['canonical_block_markup'] ?? $unit['block_markup'] ?? '');
}
$references = '';
foreach ($plan['assets'] as $asset) if (in_array($asset['kind'] ?? null, array('css', 'js'), true)) $references .= (string) ($asset['content'] ?? '') . "\n";
$tag = EngineMarker::subjectTagClass('span');
$assert(1 === preg_match('/"label":"About \\\\u003cspan [^>]*class=/', $menus), 'The fixture keeps the arrow as HTML in the link label: ' . $menus);
$assert(!str_contains($references, $tag), 'No delivered stylesheet or script names the span subject tag.');
$assert(!str_contains($markup, $tag), 'A subject tag class no rule names is not written, in a label or elsewhere.');
$assert(0 === ($plan['quality']['metrics']['unreferenced_engine_class_count'] ?? null), 'The plan reports no unreferenced engine classes.');

// The label is judged and rewritten as the class list it is.
$label = static fn (string $classes): string => '<!-- wp:navigation-link {"label":"A \u0026amp; B \u003cspan class=\u0022' . $classes . '\u0022\u003e*\u003c/span\u003e","url":"/a/b"} /-->';
$body = '<!-- wp:paragraph {"className":"x ' . $tag . '"} --><p class="x ' . $tag . '">Text</p><!-- /wp:paragraph -->';
$css = static fn (string $rule): ?string => UnreferencedEngineClasses::references(array(array('kind' => 'css', 'content' => $rule)));
$markups = array($label('arrow ' . $tag), $body);
$assert(array($tag => true) === UnreferencedEngineClasses::unreferenced($markups, $css('.arrow{color:red}')), 'A label and a block both release a class nothing names.');
$assert($label('arrow') === UnreferencedEngineClasses::without($markups[0], array($tag => true)), 'Dropping a class leaves every other byte of the label.');
$assert($markups[0] === UnreferencedEngineClasses::without($markups[0], array('blocks-engine-other' => true)), 'A label that carries no dropped class is unchanged.');
$assert(array() === UnreferencedEngineClasses::unreferenced($markups, $css('.' . $tag . '{color:red}')), 'A class a rule names stays.');
$assert(array() === UnreferencedEngineClasses::unreferenced(array($label($tag), $body), $css('.arrow{color:red}')), 'A label element keeps its last class.');
$assert(array() === UnreferencedEngineClasses::unreferenced(array($label('icon__text ' . $tag)), $css('[class$=__text]{color:red}')), 'A class stays when dropping it would let an attribute selector match the label.');
$outside = '<!-- wp:navigation-link {"label":"\u003cspan class=\u0022arrow ' . $tag . '\u0022 data-hook=\u0022' . $tag . '\u0022\u003e*\u003c/span\u003e"} /-->';
$assert(array() === UnreferencedEngineClasses::unreferenced(array($outside), $css('.arrow{color:red}')), 'A class the label also names outside a class list stays.');
echo "unreferenced-engine-classes-attribute-html contract passed\n";
