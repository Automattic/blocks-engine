<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$compile = static function (string $mark): array {
    $articleHead = '<meta property="og:type" content="article"><meta property="article:published_time" content="2026-02-01T00:00:00Z">';
    $document = static fn (string $title, string $head, string $body): string => "<!doctype html><html><head><title>{$title}</title>{$head}</head><body>{$body}</body></html>";
    $box = static fn (string $class, string $style = '', string $gate = ''): string => '<div class="' . $class . '" style="' . $style . '"' . $mark . $gate . '><button type="button">Draft a note</button></div>';
    $phone = '<main><article><h1>Field notes</h1><p>Phone article copy.</p><h2>Reader discussion</h2><hr>' . $box('narrow-composer') . '</article></main>';
    $desktop = '<main><article><h1>Field notes</h1><p>Wide article copy.</p><h2>Reader discussion</h2><hr>' . $box('wide-composer', 'width:80%;margin:12px auto 0', ' ' . CaptureEvidence::DEVICE_HIDE . '="mobile"') . '</article></main>';
    $css = '<style>.wide-composer{max-width:38rem}.narrow-composer{width:100%}</style>';
    $files = array(
        'index.html' => $document('Notebook', '', '<main><h1>Notebook</h1><p>Welcome to our notebook.</p>' . $box('other-composer') . '</main>'),
        'field-notes/index.html' => $document('Field notes', $articleHead . $css, '<div class="' . CaptureEvidence::MOBILE_DOCUMENT_CLASS . '">' . $phone . '</div><div class="' . CaptureEvidence::DESKTOP_DOCUMENT_CLASS . '">' . $desktop . '</div>'),
        'stone-notes/index.html' => $document('Stone notes', $articleHead, '<main><article><h1>Stone notes</h1><p>A separate entry without a captured composer.</p></article></main>'),
    );
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files, 'class_namespace' => 'notebook'))->toWordPressSitePlanView()['wordpress_site_plan'];
    WordPressSitePlan::assertValid($plan);
    return $plan;
};

// The synthetic marker is literal so this test exercises the producer spelling.
$marker = ' data-blocks-engine-capture-comment-form="true"';
$plan = $compile($marker);
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$single = $templates['single'];
$form = '<!-- wp:post-comments-form /-->';
$assert(1 === substr_count($single, $form), 'The single template renders one dynamic native form for both device copies.');
$assert(strpos($single, '<!-- wp:post-content') < strpos($single, $form), 'The composer still follows the post content.');
$pages = array_column($plan['pages'], null, 'source_path');
$assert('post' === $pages['field-notes/index.html']['post_type'] && 'post' === $pages['stone-notes/index.html']['post_type'], 'Both entries are posts.');
$entry = $pages['field-notes/index.html'];
$entryTemplate = $templates[$entry['route_template'] ?? 'single'];
$placed = preg_replace_callback('~<!-- wp:post-content(?: \{.*?\})? /-->~', static fn (): string => $entry['canonical_block_markup'], $entryTemplate);
$assert(1 === preg_match('~Reader discussion.*?<!-- wp:separator\b.*?<!-- wp:post-comments-form /-->~s', $placed), 'The heading and divider still precede the form.');
$all = implode("\n", array_column(array_merge($plan['pages'], $plan['templates'], $plan['template_parts']), 'canonical_block_markup'));
foreach (array_merge($pages, $plan['template_parts']) as $unit) $assert(!str_contains($unit['canonical_block_markup'], $form), 'Only single-post templates own the form.');
foreach ($templates as $slug => $markup) $assert((str_starts_with((string) $slug, 'single') ? 1 : 0) === substr_count($markup, $form), 'Each single-post layout gets one form; no other template gets one.');
$assert(!str_contains($all, 'Draft a note') && !str_contains($all, 'wp:html'), 'No dead composer or raw fallback is emitted.');
$published = json_encode($plan, JSON_THROW_ON_ERROR);
$assert(!str_contains($published, 'data-blocks-engine-capture-comment-form') && !str_contains($published, 'blocksEngineCapturedCommentForm'), 'No composer evidence is published.');
$assert(!str_contains($single, 'blockVisibility'), 'The shared form is not hidden on the phone by its source device gate.');
$assert('pass' === (new Runtime())->validateBlockSerialization($single)['status'], 'The published single template uses editor-valid blocks.');
$assert(1 === preg_match('~<!-- wp:group (\{[^\n]*?"className":"[^"\n]*notebook-wide-composer[^"\n]*"[^\n]*?\}) -->\s*<div class="wp-block-group[^>]*>\s*<!-- wp:comments -->\s*<div class="wp-block-comments">\s*<!-- wp:post-comments-form /-->\s*</div>\s*<!-- /wp:comments -->\s*</div>\s*<!-- /wp:group -->~', $single), 'The form retains its published layout Group and valid saved block wrappers.');
$globalCss = implode("\n", array_column(array_filter($plan['assets'], static fn (array $asset): bool => in_array('global', array_column($asset['scopes'] ?? array(), 'kind'), true)), 'content'));
$assert(1 === preg_match('~\.notebook-wide-composer\{width:80%[^}]*\}~', $globalCss)
    && 1 === preg_match('~\.(?:notebook-)?wide-composer[^{}]*\{max-width:38rem[^}]*\}~', $globalCss)
    && 1 === preg_match('~\.notebook-wide-composer\{margin-left:auto[^;]*;margin-right:auto[^}]*\}~', $globalCss), 'The source width and centering reach the form even on a new post without capture stylesheets.');

$ordinary = $compile('');
foreach (array($ordinary, $compile(str_replace('true', 'false', $marker))) as $unmarked) {
    $ordinaryMarkup = implode("\n", array_column(array_merge($unmarked['pages'], $unmarked['templates']), 'canonical_block_markup'));
    $assert(!str_contains($ordinaryMarkup, $form) && str_contains($ordinaryMarkup, 'Draft a note'), 'Only the exact true value establishes a captured composer.');
}

echo "captured-comment-form: ok\n";
