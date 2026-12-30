<?php
declare(strict_types=1);

// Duration metrics stay floats when the elapsed time is a whole number of
// milliseconds. Unqualified hrtime() calls in src/ resolve to these clocks.
namespace Automattic\BlocksEngine\PhpTransformer\Support {
    function hrtime(bool $asNumber): int
    {
        static $now = 0;
        return $now += 1000000;
    }
}

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks {
    function hrtime(bool $asNumber): int
    {
        return \Automattic\BlocksEngine\PhpTransformer\Support\hrtime($asNumber);
    }
}

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler {
    function hrtime(bool $asNumber): int
    {
        return \Automattic\BlocksEngine\PhpTransformer\Support\hrtime($asNumber);
    }
}

namespace {
    require_once __DIR__ . '/../../vendor/autoload.php';

    use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
    use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

    $failures = 0;
    $assertDuration = static function (mixed $value, string $label) use (&$failures): void {
        if ( is_float($value) && $value >= 1.0 && floor($value) === $value ) {
            return;
        }
        ++$failures;
        fwrite(STDERR, "FAIL: {$label} is a whole-millisecond float - " . get_debug_type($value) . ' ' . var_export($value, true) . PHP_EOL);
    };

    $html = '<main><h1>Timing</h1></main>';
    $artifact = array('entrypoint' => 'index.html', 'files' => array(array('path' => 'index.html', 'content' => $html)));
    $compiler = new ArtifactCompiler();
    $shared = $compiler->prepareShared($artifact);
    $pages = $compiler->compilePreparedPages($shared, $compiler->preparePages($artifact, $shared));

    foreach ( array(
        'HTML transform' => ( new HtmlTransformer() )->transform($html),
        'block markup transform' => ( new HtmlTransformer() )->transform('<!-- wp:paragraph --><p>Timing</p><!-- /wp:paragraph -->'),
        'artifact compile' => $compiler->compile($artifact),
        'staged compose' => $compiler->compose($shared, $pages),
    ) as $label => $result ) {
        $assertDuration($result->metrics['transform_duration_ms'] ?? null, $label . ' transform_duration_ms');
        $reported = $result->sourceReports['conversion_report']['metrics'] ?? array();
        if ( array_key_exists('transform_duration_ms', $reported) ) {
            $assertDuration($reported['transform_duration_ms'], $label . ' conversion report transform_duration_ms');
        }
    }
    foreach ( $pages as $page ) {
        $assertDuration($page['work']['compile_duration_ms'] ?? null, 'page receipt compile_duration_ms');
    }

    if ( $failures > 0 ) {
        exit(1);
    }
    echo "Whole-millisecond durations passed\n";
}
