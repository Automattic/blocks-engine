<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$form = '<div id="respond" class="comment-respond"><h3 id="reply-title">Leave a Reply</h3>
<form action="/wp-comments-post.php" method="post" id="commentform" class="comment-form">
<p class="comment-form-comment"><label for="comment">Comment</label> <textarea id="comment" name="comment"></textarea></p>
<p class="comment-form-author"><label for="author">Name</label> <input id="author" name="author" type="text"></p>
<p class="form-submit"><input name="submit" type="submit" id="submit" class="submit" value="Post Comment"><input type="hidden" name="comment_post_ID" value="1"></p>
</form></div>';
$other = '<h2>Other</h2><form action="/contact" method="post"><label for="q">Question</label><input id="q" name="q"><input type="submit" class="submit" value="Ask"></form><p><a class="submit" href="/x">Go</a></p>';
$page = static fn (string $css, string $body): string => '<!doctype html><html><head><title>Post</title><style>' . $css . '</style></head><body>' . $body . '</body></html>';
$css = static fn (string $html): string => implode("\n", array_column((new HtmlTransformer())->transform($html)->toArray()['assets'], 'content'));

// What the block prints on the front end, next to controls it does not own.
$rendered = new DOMDocument();
$rendered->loadHTML('<div class="comment-respond wp-block-post-comments-form"><form id="commentform" class="comment-form">
<p class="comment-form-comment"><label for="comment">Comment</label><textarea id="comment"></textarea></p>
<p class="comment-form-author"><label for="author">Name</label><input id="author" type="text"></p>
<p class="form-submit wp-block-button"><input name="submit" type="submit" id="submit" class="wp-block-button__link wp-element-button" value="Post Comment"></p>
</form></div><form><label for="q">Question</label><input type="submit" value="Ask"></form><a class="wp-block-button__link wp-element-button">Go</a>');

/** Elements the block's own arms reach, with each arm's specificity as ids, classes, types. */
$reached = static function (string $css, string $declaration) use ($rendered): array {
    $reached = array();
    (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $prelude, string $body) use (&$reached, $declaration, $rendered): void {
        if (trim($body) !== $declaration) return;
        foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
            if (!str_contains($selector, '.wp-block-post-comments-form')) continue;
            $parsed = CssSelectorMatcher::parse($selector);
            $weight = CssSelectorMatcher::specificityCounts($parsed, true);
            foreach ($rendered->getElementsByTagName('*') as $element) {
                if (!CssSelectorMatcher::matches($element, $parsed, true)['matches']) continue;
                $name = 'label' === $element->tagName ? 'label ' . $element->getAttribute('for') : $element->tagName . ' ' . $element->getAttribute('value');
                $reached[$name] = $weight['ids'] . ',' . $weight['classes'] . ',' . $weight['types'];
            }
        }
    });
    ksort($reached);
    return $reached;
};

// Labels keep the source specificity. Submit rules gain one class, so each
// outranks Core's one-class button defaults and their mutual order holds.
$submit = static fn (string $weight): array => array('input Post Comment' => $weight);
$labels = static fn (string $weight): array => array('label author' => $weight, 'label comment' => $weight);
$cases = array(
    'submit by class' => array('.submit', $submit('0,2,0')),
    'submit by type' => array('input[type=submit]', $submit('0,2,1')),
    'submit by id' => array('#submit', $submit('1,1,0')),
    'submit on hover' => array('.submit:hover', $submit('0,3,0')),
    'label by type' => array('label', $labels('0,0,1')),
    'label inside the form' => array('.comment-form label', $labels('0,1,1')),
    'label of one field' => array('.comment-form-author label', array('label author' => '0,1,1')),
    'mixed list' => array('h2,.submit', $submit('0,2,0')),
    'universal' => array('*', array()),
    'submit wrapper' => array('.form-submit', array()),
    'other form only' => array('form[action="/contact"] .submit', array()),
);
foreach ($cases as $name => [$selector, $expected]) {
    $output = $css($page($selector . '{padding:7px 15px}', $form . $other));
    $actual = $reached($output, 'padding:7px 15px');
    $assert($actual === $expected, $name . ': ' . json_encode($actual) . "\n" . $output);
    $assert(!str_contains($css($page($selector . '{padding:7px 15px}', $other)), 'wp-block-post-comments-form'), $name . ': no comment form, no new CSS');
}

$hover = $css($page('.submit:hover{color:red}', $form));
$assert(1 === preg_match('/\.wp-block-post-comments-form [^{,]*:hover\{color:red\}/', $hover), 'the hover state stays on the rendered button');
$media = $css($page('@media (min-width:600px){.submit{color:red}}', $form));
$assert(1 === preg_match('/@media \(min-width:600px\)\{[^@]*\.wp-block-post-comments-form [^}]*\{color:red\}/', $media), 'the media condition stays around the rendered button');

// The artifact path moves a trailing form to the post template.
$files = array('index.html' => '<html><head><title>Home</title></head><body><h1>Home</h1><a href="/first/">First</a></body></html>', 'style.css' => '.submit{padding:7px 15px}label{font-weight:800}');
$files['first/index.html'] = '<html><head><title>First</title><link rel="stylesheet" href="/style.css"><meta property="og:type" content="article"></head><body><main><article><h1>First</h1><p>Story text.</p>' . $form . '</article></main></body></html>';
$compiled = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
$artifact = implode("\n", array_column($compiled['assets'], 'content'));
$assert($submit('0,2,0') === $reached($artifact, 'padding:7px 15px'), 'artifact assets style the rendered button');
$assert($labels('0,0,1') === $reached($artifact, 'font-weight:800'), 'artifact assets style the rendered labels');
fwrite(STDOUT, "wordpress-comment-form-control-rules: passed\n");
