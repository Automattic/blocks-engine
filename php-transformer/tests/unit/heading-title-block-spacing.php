<?php
declare(strict_types=1);

/**
 * A page titled from its first <h1> must keep a space between lines that the
 * author stacked with block-display inline elements. `<h1><span class="block">
 * First</span><span class="block">Second</span></h1>` has no whitespace in its
 * markup, so flattening it to text produced "FirstSecond". The block display
 * may come from a style attribute, a utility class or an author stylesheet
 * rule (`.hero>span{display:block}`).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failures = 0;
$assert = static function (bool $ok, string $message, string $detail = '') use (&$failures): void {
    if ( ! $ok ) {
        ++$failures;
        fwrite(STDERR, 'FAIL: ' . $message . ( '' !== $detail ? ' - ' . $detail : '' ) . PHP_EOL);
    }
};

$title = static function (string $h1, string $lang = '', string $css = ''): string {
    $stylesheet = '' !== $css ? '<link rel="stylesheet" href="/styles.css">' : '';
    $html = '<html' . ( '' !== $lang ? ' lang="' . $lang . '"' : '' ) . '><head><title>Unrelated | Example</title>' . $stylesheet . '</head><body><main>' . $h1 . '<p>Copy</p></main></body></html>';
    $files = array( 'index.html' => $html, 'other.html' => '<main><h1>Other page</h1></main>' );
    if ( '' !== $css ) {
        $files['styles.css'] = $css;
    }
    $plan = ( new ArtifactCompiler() )->compile(array(
        'entrypoint' => 'index.html',
        'files' => $files,
    ))->toArray()['source_reports']['wordpress_site_plan'] ?? array();

    return (string) ( $plan['pages'][0]['title'] ?? '' );
};

$cases = array(
    'utility class block spans' => array( '<h1><span class="block">First line</span><span class="block italic"><a href="/a">Alpha</a><span> &amp; </span><a href="/b">Beta</a></span></h1>', 'First line Alpha & Beta' ),
    'inline style display:block' => array( '<h1><span style="color:red">One</span><span style="display: block">Two</span></h1>', 'One Two' ),
    'block span followed by text' => array( '<h1><span class="block">One</span>Two</h1>', 'One Two' ),
    'list items' => array( '<h1><ul><li>One</li><li>Two</li></ul></h1>', 'One Two' ),
    'inline spans stay joined' => array( '<h1>Care<span class="accent">ful</span> words</h1>', 'Careful words' ),
    'class containing block as a substring' => array( '<h1>Un<span class="blocky">der</span>line</h1>', 'Underline' ),
    'stylesheet child rule block spans' => array( '<h1 class="hero"><span>Africa tells</span><span>its story</span><span>today.</span></h1>', 'Africa tells its story today.', '.hero>span{display:block}' ),
    'stylesheet rule outranked by a later inline rule' => array( '<h1 class="hero"><span>Wo</span><span>rd</span></h1>', 'Word', '.hero>span{display:block}.hero span{display:inline}' ),
    'stylesheet rule on other spans' => array( '<h1 class="hero"><span>Wo</span><span>rd</span></h1>', 'Word', '.card span{display:block}' ),
    // A link or button the author boxed into a control (a call to action
    // sitting beside the heading text) is not part of the heading's name.
    'boxed call-to-action link in a heading' => array( '<h1 class="hero"><span>First line</span><span>Second line<a class="cta" href="/about/">About us <b>&#8599;</b></a></span></h1>', 'First line Second line', '.hero span{display:block}.cta{display:inline-flex}' ),
    'button in a heading' => array( '<h1>Plans <button type="button">Compare</button></h1>', 'Plans' ),
    'inline link in a heading stays' => array( '<h1>Welcome to <a href="/about/">the garden</a></h1>', 'Welcome to the garden' ),
    'heading that is only a boxed link keeps its text' => array( '<h1 class="hero"><span>Lead</span></h1><h1><a class="cta" href="/x/">Only link</a> words</h1>', 'Lead', '.cta{display:inline-block}' ),
    // A stacked line holding only a full stop ends the previous line.
    'stacked full-stop line attaches to the previous word' => array( '<h1 class="hero"><span>First line</span><span>Second line<span class="dot">.</span></span></h1>', 'First line Second line.', '.hero span{display:block}' ),
);
foreach ( $cases as $name => $case ) {
    $got = $title($case[0], '', $case[2] ?? '');
    $assert($case[1] === $got, $name, "expected '{$case[1]}', got '{$got}'");
}

// One lang-tagged child per language: the title keeps the document language.
$multilingual = '<h1><span lang="en">Turn an idea into a show.</span><span lang="fr">Transformez une idée en émission.</span></h1>';
$got = $title($multilingual, 'en');
$assert('Turn an idea into a show.' === $got, 'document-language heading child', "got '{$got}'");
$got = $title($multilingual, 'fr-CA');
$assert('Transformez une idée en émission.' === $got, 'regional document language matches its primary subtag', "got '{$got}'");
$got = $title('<h1><span lang="fr">Bonjour</span></h1>', 'en');
$assert('Bonjour' === $got, 'heading with no document-language text keeps its text', "got '{$got}'");

if ( $failures > 0 ) {
    fwrite(STDERR, "Heading title block spacing failed ({$failures})\n");
    exit(1);
}
fwrite(STDOUT, "Heading title block spacing passed\n");
