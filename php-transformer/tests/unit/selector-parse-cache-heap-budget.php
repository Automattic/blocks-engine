<?php
declare(strict_types=1);

/**
 * The selector parse cache is bounded by bytes, not only by entries
 * (Automattic/blocks-engine#8039).
 *
 * A device-selected capture gates each route's author rules behind
 * `:where([data-be-d="desktop"])` arms with `:not()` exclusions, and every
 * compose pass parses those arms again. One such parse is many times its
 * selector text, so the former 10,000-entry bound retained about 150 MB of
 * heap and a 512 MB import ran out of memory. This test parses 12,000
 * distinct device-gated arms shaped like the capture's, and asserts:
 *
 * (a) heap retained by the cache after the run stays under HEAP_LIMIT;
 * (b) the cache reports a size within its byte budget;
 * (c) an evicted selector reparses to the same result as its first parse.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;

/** The entry-only cache retained about 185 MB for these arms; the 2 MiB budget about 10 MB. */
const HEAP_LIMIT = 16 * 1024 * 1024;

$fail = static function (string $message): never {
    fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
    exit(1);
};

$arm = static function (int $i): string {
    $component = sprintf('comp-%08x', $i * 2654435761 % 4294967296);
    return sprintf(
        ':where([data-be-d="desktop"]) :where(.wp-block-template-part):has(> :where(:is(:where(.blocks-engine-editor-anchor-%1$s):not(#be-i-0),.%1$s)):not(#be-i-0)) :where(:where(.blocks-engine-editor-anchor-%1$s)):where(:not(:where([data-be-d="desktop"]) :where(#%1$s))):not(#be-i-%2$d.be-c-0)',
        $component,
        $i % 7
    );
};

$first = CssSelectorMatcher::parse($arm(0));
if ( true !== ($first['supported'] ?? null) ) {
    $fail('the device-gated arm must parse as a supported selector, else this test measures nothing');
}

gc_collect_cycles();
$before = memory_get_usage();
for ( $i = 1; $i <= 12000; ++$i ) {
    CssSelectorMatcher::parse($arm($i));
}
gc_collect_cycles();
$retained = memory_get_usage() - $before;

if ( $retained > HEAP_LIMIT ) {
    $fail(sprintf('parsing 12,000 device-gated arms retained %.1f MB of heap; limit is %.1f MB', $retained / 1048576, HEAP_LIMIT / 1048576));
}
if ( CssSelectorMatcher::parseCacheBytes() > 2 * 1024 * 1024 ) {
    $fail(sprintf('the parse cache reports %d bytes, over its 2 MiB budget', CssSelectorMatcher::parseCacheBytes()));
}
if ( CssSelectorMatcher::parse($arm(0)) !== $first ) {
    $fail('an evicted selector must reparse to its first result');
}

echo sprintf('ok - 12,000 device-gated selector parses retained %.1f MB (cache %.1f MB serialized)', $retained / 1048576, CssSelectorMatcher::parseCacheBytes() / 1048576) . PHP_EOL;
