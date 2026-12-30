<?php
declare(strict_types=1);

/**
 * A block-display formatting run that is a paragraph's only content stays a
 * RichText run of that paragraph, so its authored rule keeps its own arm next
 * to the candidate inline-layout carrier arms. Whether that authored arm still
 * reaches emitted markup was tested against the converted fragment alone, so
 * a rule scoped by a body class (document context the fragment does not
 * contain) lost the arm and the run lost its responsive font-size.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$passes   = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $condition ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ( '' !== $detail ? ' - ' . $detail : '' ) . PHP_EOL);
};

$fixture = static fn (string $scope, string $bodyClass): string => '<!doctype html><html><head><style>'
    . $scope . '.caption p{font-size:24px}'
    . $scope . '.caption p > strong{font-size:68px;line-height:1em;display:block}'
    . '@media (max-width:640px){' . $scope . '.caption p > strong{font-size:30px}}'
    . '</style></head><body' . $bodyClass . '><div class="caption"><p>Lead line</p><p><strong>Headline run</strong></p></div></body></html>';

foreach ( array(
    'fragment context' => $fixture('', ''),
    'body class context' => $fixture('.home ', ' class="home"'),
) as $shape => $html ) {
    $result = ( new HtmlTransformer() )->transform($html, array())->toArray();
    $css = '';
    foreach ( $result['assets'] ?? array() as $asset ) {
        if ( 'author-css' === ( $asset['source'] ?? '' ) ) {
            $css .= (string) ( $asset['content'] ?? '' );
        }
    }
    $markup = (string) ( $result['serialized_blocks'] ?? '' );
    $assert(
        1 === preg_match('/<p class="[^"]*blocks-engine-source-p-[^"]*"><strong>/', $markup)
            && ! str_contains($markup, 'blocks-engine-inline-layout-carrier'),
        $shape . ': the run stays a RichText strong of its paragraph',
        $markup
    );
    foreach ( array( '68px', '30px' ) as $size ) {
        $reaches = false;
        preg_match_all('/([^{}]+)\{([^{}]*font-size:' . $size . '[^{}]*)\}/', $css, $rules, PREG_SET_ORDER);
        foreach ( $rules as $rule ) {
            foreach ( explode(',', $rule[1]) as $arm ) {
                $reaches = $reaches || ( 1 === preg_match('/blocks-engine-source-p-[^\s>]*\s*>\s*strong\s*$/', $arm) && ! str_contains($arm, 'inline-layout-carrier') );
            }
        }
        $assert($reaches, $shape . ': the ' . $size . ' rule keeps an arm reaching the emitted strong', $css);
    }
}

if ( $failures > 0 ) {
    fwrite(STDERR, "Inline carrier document context rule: {$failures} failed, {$passes} passed\n");
    exit(1);
}
fwrite(STDOUT, "Inline carrier document context rule passed: {$passes} assertions\n");
