<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;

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
<p class="comment-form-comment"><label for="comment">Comment</label><textarea id="comment" name="comment"></textarea></p>
<p class="comment-form-author"><label for="author">Name</label><input id="author" name="author" type="text"></p>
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

// Core's zero-specificity control styles come first; Global Styles can come last.
$core = ':where(.wp-block-post-comments-form textarea),:where(.wp-block-post-comments-form input:not([type="submit"])){font-size:1em;font-family:inherit}
:where(.wp-block-post-comments-form .comment-form-author label){margin-bottom:.25em}';
$global = ':root :where(.wp-element-button,.wp-block-button__link){font-family:inherit;font-size:inherit;font-weight:inherit;line-height:inherit}';
/** The value that wins the cascade on a rendered control, named by its id. */
$wins = static function (string $output, string $id, string $property) use ($rendered, $core, $global): ?string {
    $element = (new DOMXPath($rendered))->query('author-label' === $id ? '//label[@for="author"]' : '//*[@id="' . $id . '"]')->item(0);
    $best = array(-1, -1, -1);
    $value = null;
    (new CssStylesheetTransformer())->visitStyleRules($core . $output . $global, static function (string $prelude, string $body) use ($element, $property, &$best, &$value): void {
        $declarations = SourceDeclarations::parse($body);
        // Every margin shorthand here has one value.
        if (isset($declarations['margin'])) $declarations += array('margin-bottom' => $declarations['margin']);
        foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
            $parsed = CssSelectorMatcher::parse($selector);
            if (!isset($declarations[$property]) || !CssSelectorMatcher::matches($element, $parsed)['matches']) continue;
            $weight = array_values(CssSelectorMatcher::specificityCounts($parsed, true));
            if (($weight <=> $best) >= 0) [$best, $value] = array($weight, $declarations[$property]);
        }
    });
    return $value;
};
$reset = '*{margin:0}';
$cascade = array(
    'label margin beats a universal reset' => array($reset . 'label{margin-bottom:15px}', 'author-label', 'margin-bottom', '15px'),
    'label margin beats a later universal reset' => array('label{margin-bottom:15px}' . $reset, 'author-label', 'margin-bottom', '15px'),
    'a stronger universal reset still wins' => array('.comment-form *{margin-bottom:0}label{margin-bottom:15px}', 'author-label', 'margin-bottom', '0'),
    'other label declarations keep the source weight' => array('.comment-form *{color:red}label{margin-bottom:15px;color:blue}', 'author-label', 'color', 'red'),
    'class label rule beats an element rule' => array($reset . '.comment-form-author label{margin-bottom:9px}label{margin-bottom:15px}', 'author-label', 'margin-bottom', '9px'),
    'id label rule beats an element rule' => array($reset . '#commentform label{margin-bottom:9px}label{margin-bottom:15px}', 'author-label', 'margin-bottom', '9px'),
    'class submit rule beats an element rule' => array($reset . '.submit{line-height:2}input{line-height:3}', 'submit', 'line-height', '2'),
    'id submit rule beats an element rule' => array($reset . '#submit{font-family:Foo}input{font-family:Bar}', 'submit', 'font-family', 'Foo'),
    'unset submit font' => array('.submit{font-size:17px}', 'submit', 'font-family', 'revert'),
    'unset submit line height' => array('.submit{font-size:17px}', 'submit', 'line-height', 'revert'),
    'set submit size beside the unset font' => array('.submit{font-size:17px}', 'submit', 'font-size', '17px'),
    'no author styles' => array('', 'submit', 'line-height', 'revert'),
    'set submit line height' => array('.submit{line-height:1.2}', 'submit', 'line-height', '1.2'),
    'submit font shorthand' => array('.submit{font:700 17px/1.2 Foo}', 'submit', 'font-family', 'Foo'),
    'submit font set for some widths' => array('@media (min-width:600px){.submit{line-height:1.2}}', 'submit', 'line-height', '1.2'),
    'unset text input font' => array('#author{height:49px}', 'author', 'font-family', 'revert'),
    'unset text input line height' => array('#author{height:49px}', 'author', 'line-height', 'revert'),
    'unset textarea font' => array('', 'comment', 'font-family', 'revert'),
    'set text input line height' => array('input{line-height:1.5}', 'author', 'line-height', '1.5'),
);
foreach ($cascade as $name => [$source, $id, $property, $expected]) {
    $output = $css($page($source, $form . $other));
    $actual = $wins($output, $id, $property);
    $assert($actual === $expected, $name . ': ' . json_encode($actual) . "\n" . $output);
}
$assert(!str_contains($css($page('input,textarea{font:inherit}', $form)), 'revert'), 'a set font shorthand leaves nothing to restore');
$assert(!str_contains($css($page('', $other)), 'wp-block-post-comments-form'), 'other forms restore nothing');

// The artifact path moves a trailing form to the post template.
$files = array('index.html' => '<html><head><title>Home</title></head><body><h1>Home</h1><a href="/first/">First</a></body></html>', 'style.css' => '.submit{padding:7px 15px}label{font-weight:800}');
$files['first/index.html'] = '<html><head><title>First</title><link rel="stylesheet" href="/style.css"><meta property="og:type" content="article"></head><body><main><article><h1>First</h1><p>Story text.</p>' . $form . '</article></main></body></html>';
$compiled = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
$artifact = implode("\n", array_column($compiled['assets'], 'content'));
$assert($submit('0,2,0') === $reached($artifact, 'padding:7px 15px'), 'artifact assets style the rendered button');
$assert($labels('0,0,1') === $reached($artifact, 'font-weight:800'), 'artifact assets style the rendered labels');
$assert('revert' === $wins($artifact, 'submit', 'line-height'), 'artifact assets restore the browser line height');
fwrite(STDOUT, "wordpress-comment-form-control-rules: passed\n");
