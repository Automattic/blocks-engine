<?php
declare(strict_types=1);

/**
 * `destination_block_supports` tells the transformer which core block supports
 * the destination has beyond the baseline. With core/button's `ariaLabel`, a
 * link whose name differs from its visible label is a core button; without it,
 * plain text links can use paragraph RichText; links that need a distinct
 * semantic surface stay accessible-link blocks.
 * https://github.com/Automattic/blocks-engine/issues/6054
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$check = static function (bool $condition, string $message, string $detail = ''): void {
    if (! $condition) {
        throw new RuntimeException($message . ('' !== $detail ? "\n" . $detail : ''));
    }
};
$supported = array('destination_block_supports' => array('core/button' => array('ariaLabel')));
$chat = '<a href="https://example.com/chat" target="_blank" rel="noopener noreferrer" aria-label="Start a chat with our support team" title="Chat" style="position:fixed;right:18px;bottom:20px;z-index:46;display:flex;align-items:center;gap:8px;padding:12px 16px;border-radius:999px;background:#128C7E;color:#fff;font-weight:800;text-decoration:none;font-size:13px"><span aria-hidden="true" style="line-height:1;font-size:20px">●</span><span>Chat</span></a>';
$chatButton = '<!-- wp:buttons {"className":"blocks-engine-layout-neutral-buttons"} --><div class="wp-block-buttons blocks-engine-layout-neutral-buttons"><!-- wp:button {"className":"be-inline-geometry-be373c009dcf5a2b blocks-engine-button-inline-layout-d1dfabf13ffe blocks-engine-native-button-alignment-start","style":{"color":{"background":"#128C7E","text":"#fff"},"border":{"radius":"999px"},"spacing":{"padding":{"top":"12px","right":"16px","bottom":"12px","left":"16px"}},"typography":{"fontSize":"13px","fontWeight":"800"}},"ariaLabel":"Start a chat with our support team"} --><div class="wp-block-button be-inline-geometry-be373c009dcf5a2b blocks-engine-button-inline-layout-d1dfabf13ffe blocks-engine-native-button-alignment-start"><a class="wp-block-button__link has-text-color has-background has-custom-font-size wp-element-button" style="border-radius:999px;color:#fff;background-color:#128C7E;padding-top:12px;padding-right:16px;padding-bottom:12px;padding-left:16px;font-size:13px;font-weight:800" title="Chat" href="https://example.com/chat" target="_blank" rel="noopener noreferrer" aria-label="Start a chat with our support team"><span aria-hidden="true" style="line-height:1;font-size:20px">●</span><span>Chat</span></a></div><!-- /wp:button --></div><!-- /wp:buttons -->';
$styled = static fn (string $link): string => '<style>.control{display:inline-flex;padding:8px;background:#222;color:#fff}</style><div>' . $link . '</div>';

// Label => source, and the exact Button (or a fragment of it) the capability
// yields; null keeps accessible-link.
$cases = array(
    'floating inline-styled link' => array($chat, $chatButton),
    'class-styled text-only link' => array(
        '<style>.action{display:inline-block;padding:.6rem 1.2rem;background:#254;color:#fff}.action:hover{background:#376}</style>'
            . '<div><a class="action" href="/reserve" aria-label="Reserve a table" title="Reservations" target="_blank" rel="noopener">Reserve</a></div>',
        'title="Reservations" href="/reserve" target="_blank" rel="noopener" aria-label="Reserve a table">Reserve</a></div><!-- /wp:button -->',
    ),
    'named graphic' => array($styled('<a class="control" href="/a" aria-label="Open account"><svg role="img" aria-label="Chart" viewBox="0 0 24 24"><path d="M0 0h24v24H0z"/></svg>Go</a>'), null),
    'nested button' => array($styled('<a href="/a" aria-label="Open account"><button class="control">Go</button></a>'), null),
    'attribute core/button has no place for' => array($styled('<a class="control" href="/a" hreflang="fr" aria-label="Open account">Go</a>'), null),
);
foreach ($cases as $label => list($html, $expected)) {
    $html = '<main><h1>Page</h1><p>Body text.</p></main>' . $html;
    $baseline = (new HtmlTransformer())->transform($html)->toArray();
    $native = (new HtmlTransformer())->transform($html, $supported)->toArray();
    $malformed = (new HtmlTransformer())->transform($html, array('destination_block_supports' => array('core/button' => 'ariaLabel', 'ariaLabel')))->toArray();
    $markup = $baseline['serialized_blocks'];
    if ('class-styled text-only link' === $label) {
        $check(! str_contains($markup, 'accessible-link')
            && preg_match('/<!-- wp:paragraph [^>]*--><p[^>]*><a class="action" href="\/reserve" aria-label="Reserve a table" title="Reservations" target="_blank" rel="noopener">Reserve<\/a><\/p><!-- \/wp:paragraph -->/', $markup),
            'Without native ariaLabel support, the paragraph preserves the name, visible text, and authored link attributes.', $markup);
        $check('pass' === ($baseline['source_reports']['wp_block_validity']['status'] ?? ''), 'The validity report accepts the paragraph.');
    } else {
        $check(str_contains($markup, '<!-- wp:custom/accessible-link ') && ! str_contains($markup, 'ariaLabel'), "{$label}: without the capability the link keeps its companion", $markup);
    }
    $check($baseline['serialized_blocks'] === $malformed['serialized_blocks'], "{$label}: a malformed capability is ignored");
    if (null === $expected) {
        $check($baseline['serialized_blocks'] === $native['serialized_blocks'], "{$label}: core/button cannot hold the link", $native['serialized_blocks']);
        continue;
    }
    $check(str_contains($native['serialized_blocks'], $expected) && ! str_contains($native['serialized_blocks'], 'accessible-link'), "{$label}: the capability yields a core button", $native['serialized_blocks']);
    $check('pass' === ($native['source_reports']['wp_block_validity']['status'] ?? ''), "{$label}: the validity report accepts the button");
}
$css = implode("\n", array_column((new HtmlTransformer())->transform($chat, $supported)->toArray()['assets'], 'content'));
$check(str_contains($css, '{position:fixed !important;right:18px !important;bottom:20px !important;z-index:46 !important}')
    && str_contains($css, '>.wp-block-button__link{display:flex!important;align-items:center!important;gap:8px!important}'), 'The floating button keeps its position and label row.', $css);

// Whole and staged compilation carry the capability to every page.
$page = static fn (string $title): string => '<!doctype html><html><head><title>' . $title . '</title></head><body><header><nav><a href="index.html">Home</a><a href="about.html">About</a></nav></header><main><h1>' . $title . '</h1><p>Body text.</p></main>' . $chat . '</body></html>';
$artifact = array('entrypoint' => 'index.html', 'files' => array(
    array('path' => 'index.html', 'content' => $page('Home')),
    array('path' => 'about.html', 'content' => $page('About')),
));
$compile = static function (array $artifact): array {
    $compiler = new ArtifactCompiler();
    $shared = $compiler->prepareShared($artifact);
    $pages = $compiler->compilePreparedPages($shared, array_values($compiler->preparePages($artifact, $shared)));

    return array('shared' => $shared, 'whole' => $compiler->compile($artifact)->toArray(), 'staged' => $compiler->compose($shared, $pages)->toArray());
};
$without = $compile($artifact);
$with = $compile($artifact + $supported);
foreach (array('whole', 'staged') as $path) {
    $before = json_encode($without[$path], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $after = json_encode($with[$path], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $check(str_contains($before, 'wp:custom/accessible-link') && ! str_contains($before, 'ariaLabel'), "{$path} compilation without the capability keeps the companion");
    $check(str_contains($after, 'ariaLabel') && ! str_contains($after, 'wp:custom/accessible-link'), "{$path} compilation carries the capability to every page");
}
$other = (new ArtifactCompiler())->prepareShared($artifact + array('destination_block_supports' => array('core/button' => array('other'))));
$check(3 === count(array_unique(array($without['shared']['digest'], $with['shared']['digest'], $other['digest']))), 'The shared stage identity includes the capability value.');

echo "Destination block supports contract passed.\n";
