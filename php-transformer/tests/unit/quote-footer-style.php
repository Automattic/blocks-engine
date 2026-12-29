<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Automattic/blocks-engine#10546: rules for a quote's footer reach nothing once
// the name becomes Core's cite, so a styled footer stays a paragraph.
foreach (array(
    'by tag' => array('blockquote footer{font-weight:700;color:#c00}', '<footer>Sam, Leeds</footer>', false),
    'by class' => array('.by{font-weight:700}', '<footer class="by">Sam, Leeds</footer>', false),
    'on phones only' => array('@media(max-width:600px){blockquote footer{color:#c00}}', '<footer>Sam, Leeds</footer>', false),
    'unstyled' => array('', '<footer>Sam, Leeds</footer>', true),
) as $case => [$css, $footer, $cite]) {
    $markup = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => '<title>T</title><style>' . $css . '</style><main><blockquote><p>Great work.</p>' . $footer . '</blockquote></main>',
    )))->toArray()['serialized_blocks'];
    $kept = 1 === preg_match('~<blockquote[^>]*>.*<p[^>]*>Sam, Leeds</p>.*</blockquote>~s', $markup);
    if ($cite !== str_contains($markup, '<cite>Sam, Leeds</cite>') || $kept === $cite) throw new RuntimeException($case . ': the name must be ' . ($cite ? 'the quote\'s citation' : 'its own paragraph') . ".\n" . $markup);
}

fwrite(STDOUT, "Quote footer style passed\n");
