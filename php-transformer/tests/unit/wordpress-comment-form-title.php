<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$cancel = '<small><a rel="nofollow" id="cancel-comment-reply-link" href="/first/#respond" style="display:none;">Cancel reply</a></small>';
$form = '<form action="/wp-comments-post.php" method="post" id="commentform" class="comment-form"><p><label for="comment">Comment</label><textarea id="comment" name="comment"></textarea></p><p><input type="submit" value="Send"><input type="hidden" name="comment_post_ID" value="1"><input type="hidden" name="comment_parent" value="0"></p></form>';

/** @param array<string, string> $titles Title markup before each post's form, by post slug. */
$compile = static function (array $titles, string $after = '') use ($form): array {
    $files = array(
        'index.html' => '<html><head><title>Home</title></head><body><main><h1>Home</h1><a href="/first/">First</a><a href="/second/">Second</a></main></body></html>',
        'style.css' => 'h3{letter-spacing:3px}.review-title{color:#c00;margin-bottom:24px}.review-title:hover{color:#00c}@media (min-width:600px){#respond .review-title{font-size:28px}}',
    );
    foreach ($titles as $slug => $title) {
        $files[$slug . '/index.html'] = '<html><head><title>' . $slug . '</title><link rel="stylesheet" href="/style.css"><meta property="og:type" content="article"><meta property="article:published_time" content="2024-03-01T00:00:00Z"></head><body><main><article><h1>' . $slug . '</h1><h1>Story ' . $slug . '</h1><p>' . str_repeat($slug . ' text. ', 30) . '</p><div id="respond" class="comment-respond">' . $title . $form . '</div>' . $after . '</article></main></body></html>';
    }
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
    $plan = (new WordPressSitePlan())->fromCompilerResult($result);
    WordPressSitePlan::assertValid($plan);
    $documents = array_merge($plan['pages'], $plan['templates'], $plan['template_parts']);
    return array(
        'posts' => implode("\n", array_column(array_filter($plan['pages'], static fn (array $page): bool => 'post' === $page['post_type']), 'canonical_block_markup')),
        'single' => array_column($plan['templates'], 'canonical_block_markup', 'slug')['single'],
        'all' => implode("\n", array_column($documents, 'canonical_block_markup')),
        'css' => implode("\n", array_column($result['assets'], 'content')),
        'bootstrap' => array_column(array_map(static fn (array $write): array => array('path' => $write['target_path'], 'data' => $write['payload']['data'] ?? ''), $plan['writes']), 'data', 'path')['functions.php'],
    );
};

/** The arguments Core's form gets for each comments form block of the markup. */
$rendered = static function (array $output): array {
    $start = strpos($output['bootstrap'], '$blocks_engine_comment_reply_title = null;');
    if (false === $start) return array();
    $end = strpos($output['bootstrap'], '}, 10, 1 );', (int) strpos($output['bootstrap'], "'comment_form_defaults'", $start));
    $filters = array();
    $code = strtr(substr($output['bootstrap'], $start, $end - $start + 11), array('add_filter(' => '$add_filter(', 'esc_html(' => 'htmlspecialchars(', 'esc_attr(' => 'htmlspecialchars(', 'safecss_filter_attr(' => 'strval('));
    $add_filter = static function (string $hook, callable $callback) use (&$filters): void {
        $filters[$hook] = $callback;
    };
    eval($code);
    preg_match_all('~<!-- wp:post-comments-form (?:(\{.*?\}) )?/-->~', $output['all'], $forms);
    return array_map(static function (string $attrs) use ($filters): array {
        $filters['render_block_data'](array('blockName' => 'core/post-comments-form', 'attrs' => json_decode($attrs ?: '{}', true)));
        return $filters['comment_form_defaults'](array('title_reply' => 'Leave a Reply', 'title_reply_to' => 'Leave a Reply to %s', 'title_reply_before' => '<h3 id="reply-title" class="comment-reply-title">', 'title_reply_after' => '</h3>'));
    }, $forms[1]);
};
$core = static fn (string $title, string $before, string $after): array => array('title_reply' => $title, 'title_reply_to' => 'Leave a Reply to %s', 'title_reply_before' => $before, 'title_reply_after' => $after);
$opening = static fn (string $tag, string $style = ''): string => '<' . $tag . ' id="reply-title" class="comment-reply-title"' . $style . '>';

// Core's form shows the source title; the captured one is not content too.
$cases = array(
    'custom element' => array('<div class="review-title">Write your review now! ' . $cancel . '</div>', $core('Write your review now!', $opening('div'), '</div>')),
    'paragraph with inline markup and style' => array('<p style="color:red">Tell <em>us</em> &amp; them ' . $cancel . '</p>', $core('Tell us &amp; them', $opening('p', ' style="color:red"'), '</p>')),
    'standard heading, own wording' => array('<h3 id="reply-title" class="comment-reply-title">Join in ' . $cancel . '</h3>', $core('Join in', $opening('h3'), '</h3>')),
    'heading without threaded replies' => array('<h2 id="reply-title">Join in</h2>', $core('Join in', $opening('h2'), '</h2>')),
    'cancel link only' => array('<div>' . $cancel . '</div>', $core('', $opening('div'), '</div>')),
    'standard heading, Core wording' => array('<h3 id="reply-title" class="comment-reply-title">Leave a Reply ' . $cancel . '</h3>', null),
);
foreach ($cases as $name => [$title, $expected]) {
    $output = $compile(array('first' => $title, 'second' => str_replace('/first/', '/second/', $title)));
    $assert(!str_contains($output['all'], 'cancel-comment-reply-link') && !str_contains($output['all'], 'Cancel reply'), $name . ': no captured cancel link');
    $assert(!str_contains($output['all'], 'wp:html') && 0 === substr_count($output['posts'], 'wp:post-comments-form') && 1 === substr_count($output['single'], 'wp:post-comments-form'), $name . ': the single template renders the form');
    $assert(!preg_match('~>[^<]*(?:Write your|Join in|Leave a Reply|them)~', $output['all']), $name . ': the title is no block of its own');
    $actual = $rendered($output);
    $assert((null === $expected ? array() : array($expected)) === $actual, $name . ': ' . json_encode($actual));
}

// Rules for the source title follow it into Core's form.
$arm = '\.wp-block-post-comments-form\.wp-block-post-comments-form :where\(\[id="reply-title"\]\)';
$css = $compile(array('first' => $cases['custom element'][0]))['css'];
$assert(1 === preg_match('~' . $arm . '[^{,]*\{color:#c00;margin-bottom:24px\}~', $css), 'the title rule reaches the rendered title: ' . $css);
$assert(1 === preg_match('~' . $arm . '[^{,]*:hover\{color:#00c\}~', $css), 'its hover state too');
$assert(1 === preg_match('~@media \(min-width:600px\)\{[^@]*' . $arm . '[^{,]*\{font-size:28px\}~', $css), 'and its media rule');
$assert(!preg_match('~' . $arm . '[^{,]*\{letter-spacing:3px\}~', $css), 'a rule for another element does not');
$css = $compile(array('first' => $cases['standard heading, Core wording'][0]))['css'];
$assert(1 === preg_match('~' . $arm . '[^{,]*\{letter-spacing:3px\}~', $css), 'the standard heading keeps its rules too: ' . $css);

// Posts that word the title differently each keep their own.
$output = $compile(array('first' => '<h3 id="reply-title">First words</h3>', 'second' => '<h3 id="reply-title">Second words</h3>'));
$assert(array('First words', 'Second words') === array_column($rendered($output), 'title_reply'), 'no wording is replaced by another post\'s');

// Without a cancel link or Core's id, a line before the form is content.
$output = $compile(array('first' => '<p class="note">Be kind.</p>', 'second' => '<p class="note">Be kind.</p>'));
$assert(2 === substr_count($output['all'], 'Be kind.') && array() === $rendered($output), 'a paragraph before the form stays content');

fwrite(STDOUT, "wordpress-comment-form-title: passed\n");
