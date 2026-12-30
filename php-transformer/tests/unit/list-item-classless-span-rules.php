<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

/**
 * A rule for a span without classes in a list item keeps reaching that span,
 * whether it is the caption of a linked photo or a line beside a link (#10602).
 */
$page = static function (string $css, string $body): array {
    $html = '<!doctype html><html><head><title>T</title><style>' . $css . '</style></head><body><main><h1>Dates</h1>' . $body . '</main></body></html>';
    $result = ( new ArtifactCompiler() )->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray();
    $styles = '';
    foreach ( $result['source_reports']['wordpress_site_plan']['writes'] ?? array() as $write ) {
        if ( str_ends_with((string) ($write['target_path'] ?? ''), '.css') ) {
            $styles .= $write['payload']['data'] ?? '';
        }
    }

    return array( (string) $result['serialized_blocks'], $styles );
};
$check = static function (bool $ok, string $message, string $detail): void {
    if ( ! $ok ) {
        fwrite(STDERR, "FAIL: {$message}\n" . substr($detail, 0, 1500) . "\n");
        exit(1);
    }
};

[$blocks, $css] = $page(
    '.bed{display:grid;list-style:none}.bed a{display:flex;flex-direction:column}.bed span{flex:1;letter-spacing:3px}',
    '<ol class="bed"><li><a href="#a"><img src="one.svg" width="300" height="100" alt="Plant"><span>20 Feb</span></a></li></ol>'
);
$check(str_contains($blocks, '<span>20 Feb</span>'), 'the caption stays a plain span', $blocks);
$check(1 === preg_match('/\.bed span[^{}]*\{[^{}]*letter-spacing:3px/', $css), 'the rule still names the span', $css);

[$blocks, $css] = $page(
    '.ways{display:flex;list-style:none}.ways span{display:block;letter-spacing:3px}',
    '<ul class="ways"><li><span>Text</span><a href="tel:1">555-0142</a></li></ul>'
);
$check(1 === preg_match('/<mark[^>]*(blocks-engine-richtext-[a-f0-9]+-\d+)[^>]*>Text</', $blocks, $marker), 'the label carries the marker of its rule', $blocks);
$check(1 === preg_match('/' . $marker[1] . '[^{}]*\{[^{}]*letter-spacing:3px/', $css), 'the rule reaches the label through that marker', $css);

echo "ok\n";
