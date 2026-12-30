<?php
declare(strict_types=1);

/**
 * CSS removes a collapsible space at either end of a line. The editor's
 * RichText is `white-space: pre-wrap` and paints it, so a stored `<br> ` moves
 * the next line in the editor only.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$passes   = 0;
$content = static function (string $html, string $tag = 'h2'): string {
    $blocks = (string) ( ( new HtmlTransformer() )->transform($html)->toArray()['serialized_blocks'] ?? '' );
    preg_match('#<' . $tag . '\b[^>]*>(.*?)</' . $tag . '>#s', $blocks, $match);
    return (string) preg_replace(array( '#<br[^>]*>#', '#<(/?)(?!br)[a-z]+[^>]*>#' ), array( '<br>', '<$1i>' ), $match[1] ?? $blocks);
};
$same = static function (string $expected, string $actual, string $message) use (&$failures, &$passes): void {
    if ( $expected === $actual ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ' - expected ' . json_encode($expected) . ', got ' . json_encode($actual) . PHP_EOL);
};

$same('First<br>Second', $content('<h2>First <br> Second</h2>'), 'the spaces around a line break are not stored');
$same('First<br><i>Second</i>', $content("<h2>First<br>\n<em>Second</em></h2>"), 'a source line ending after a break is not stored');
$same('<i>First</i><br><i>Second</i>', $content('<h2><em>First </em><br><em> Second</em></h2>'), 'a space inside an inline element beside the break is not stored');
$same('<i>First</i>', $content('<h2><em>First </em></h2>'), 'a space that ends the text block inside an inline element is not stored');
$same('One <i>two</i> three', $content('<h2>One <em>two</em> three</h2>'), 'spaces between words stay');
$same('One <i>two </i>three', $content('<h2>One <em>two </em>three</h2>'), 'a space inside an inline element between words stays');
$same('First&nbsp;<br>&nbsp;Second', str_replace("\u{00A0}", '&nbsp;', $content('<h2>First&nbsp;<br>&nbsp;Second</h2>')), 'a no-break space is painted and stays');
$same('First <br> Second', $content('<style>@media (max-width:600px){.wide{display:none}}</style><h2>First <br class="wide"> Second</h2>'), 'a break one viewport hides keeps the space between the words it joins');
$same('First <br> Second', $content('<style>h2{white-space:pre-wrap}</style><h2>First <br> Second</h2>'), 'a painted space stays');
$same('Name <i>x</i> <i>Label </i>', $content('<style>.req::after{content:"*"}</style><p>Name <em>x</em> <span class="req">Label </span></p>', 'p'), 'a space before a generated word stays');
$same('<i> Label</i>', $content('<style>h2::before{content:"1."}</style><h2><em> Label</em></h2>'), 'a space after a generated word stays');
$same('First<br><i>Second </i>', $content('<style>h2::after{content:"*"}</style><h2>First <br> <em>Second </em></h2>'), 'a generated word keeps the space of its own line only');
$same('<i>Label </i>', $content('<style>@media (max-width:600px){p{display:inline}}</style><div><p><em>Label </em></p><p>Value</p></div>', 'p'), 'a paragraph one viewport lays out inline keeps the space before the next one');

if ( 0 < $failures ) {
    fwrite(STDERR, $failures . ' failed, ' . $passes . ' passed' . PHP_EOL);
    exit(1);
}
echo 'OK: ' . $passes . ' passed' . PHP_EOL;
