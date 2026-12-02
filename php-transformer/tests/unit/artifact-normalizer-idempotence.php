<?php
declare(strict_types=1);

/**
 * The staged compilation flow re-normalizes already-normalized file lists
 * (prepareShared/preparePage envelopes, compose digest verification, the
 * final compile), so normalize() must be a fixed point on its own output:
 * re-normalizing must not re-expand inline assets into duplicate generated
 * files, rename paths, or change hashes.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactNormalizer;

$failures = 0;
$passes   = 0;

$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $condition ) {
        ++$passes;
        return;
    }

    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ('' !== $detail ? ' - ' . $detail : '') . PHP_EOL);
};

$artifact = array(
    'entrypoints' => array( 'index.html' ),
    'files'       => array(
        array(
            'path'     => 'index.html',
            'content'  => '<style>main{color:#123}</style><main><h1>Home</h1></main><script>document.title="Home";</script><script>console.log("second");</script>',
            'metadata' => array( 'compilation' => array( 'scope' => 'page', 'id' => 'index.html' ) ),
        ),
        array(
            'path'     => 'assets/site.css',
            'content'  => 'body{margin:0}',
            'metadata' => array( 'compilation' => array( 'scope' => 'shared' ) ),
        ),
    ),
);

$first = (new ArtifactNormalizer())->normalize($artifact);
$again = (new ArtifactNormalizer())->normalize(array( 'entrypoints' => $first['entrypoints'], 'files' => $first['files'] ));

$paths = array_column($first['files'], 'path');
$assert(count($paths) > count($artifact['files']), 'Inline styles and scripts are expanded into generated files.', implode(', ', $paths));
$assert($again['files'] === $first['files'], 'Re-normalizing normalized files does not re-expand, rename, or reorder them.', implode(', ', array_column($again['files'], 'path')));
$assert($again['entrypoints'] === $first['entrypoints'], 'Entrypoints are stable across re-normalization.');
$assert($again['bytes'] === $first['bytes'], 'Byte accounting is stable across re-normalization.');
$assert($again['hash_payload'] === $first['hash_payload'], 'The source-identity hash payload is stable across re-normalization.');
$assert(64 === strlen($first['hash_payload']), 'The retained source-identity payload is bounded to one SHA-256 digest.');
$legacyPayload = '';
$hashFiles = $first['files'];
usort($hashFiles, static fn(array $left, array $right): int => strcmp((string) $left['path'], (string) $right['path']));
foreach ( $hashFiles as $file ) {
    $content = isset($file['content_base64']) ? (string) $file['content_base64'] : (string) $file['content'];
    $legacyPayload .= $file['path'] . "\0" . $file['kind'] . "\0" . ($file['mime_type'] ?? '') . "\0" . $content . "\0";
}
$legacyPayload .= "\n" . \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDeclarations::canonicalJson($first['runtime_declarations']);
$assert(hash('sha256', $legacyPayload) === $first['source_hash'], 'Streaming source identity preserves the legacy canonical hash.');

foreach ( $first['files'] as $file ) {
    if ( ! str_starts_with((string) $file['path'], 'index.inline') ) {
        continue;
    }
    $assert(
        array( 'compilation' => array( 'scope' => 'page', 'id' => 'index.html' ) ) === ($file['metadata'] ?? null),
        'Inline-expanded files inherit the parent file\'s compilation ownership.',
        (string) $file['path']
    );
}

// Recorded resources are byte-owned by the capture, not compiled source.
$svg = "<svg xmlns=\"http://www.w3.org/2000/svg\">\r\n<text>x</text>\r\n</svg>\r\n";
$normalizer = new ArtifactNormalizer();
$resources = array(
    array('path' => 'website/media/x.svg', 'mime_type' => 'image/svg+xml', 'content' => $svg),
    array('path' => 'website/media/font.woff2', 'content' => "font\r\nbytes\r"),
    array('path' => 'website/media/movie.mp4', 'content' => "media\r\nbytes\r"),
    array('path' => 'asset.html', 'kind' => 'asset', 'content' => "<pre>asset\r\nbytes</pre>"),
);
$resourceResult = $normalizer->normalize(array('files' => $resources));
$resourceFiles = array_column($resourceResult['files'], null, 'path');
foreach ($resources as $resource) {
    $file = $resourceFiles[$resource['path']];
    $written = isset($file['content_base64']) ? base64_decode($file['content_base64'], true) : $file['content'];
    $assert($resource['content'] === $written, 'Resource writes preserve every payload byte.', $resource['path']);
    $assert(hash('sha256', $resource['content']) === hash('sha256', $written), 'Resource SHA-256 survives normalization.', $resource['path']);
}
$svgResult = $normalizer->normalize(array('files' => array($resources[0])));
$svgAgain = $normalizer->normalize(array('files' => $svgResult['files']));
$assert($svgResult['files'] === $svgAgain['files'], 'SVG normalization is idempotent.');
$assert($svgResult['source_hash'] === $svgAgain['source_hash'], 'SVG source identity is stable.');

$htmlResult = $normalizer->normalize(array('files' => array(array(
    'path' => 'crlf.html', 'content' => "<pre>one\r\ntwo\rthree\n</pre>\r\n",
))));
$assert("<pre>one\ntwo\nthree\n</pre>\n" === $htmlResult['files'][0]['content'], 'CRLF HTML becomes single LF, including preformatted content.');
$htmlAgain = $normalizer->normalize(array('files' => $htmlResult['files']));
$assert($htmlResult['files'] === $htmlAgain['files'], 'Normalized HTML bytes and provenance are idempotent.');
$assert($htmlResult['source_hash'] === $htmlAgain['source_hash'], 'Normalized HTML source identity is stable.');

// Text artifacts are decoded to UTF-8 once, at intake: valid UTF-8 passes
// byte-identical, a declared encoding (meta charset, @charset, BOM) is
// honoured, undeclared non-UTF-8 bytes are Windows-1252, binary is untouched.
$png = "\x89PNG\r\n\x1A\n\0\0\0\rIHDR\xE9\xFF";
$cases = array(
    'latin-1 linked css' => array(
        'files' => array('index.html' => '<!doctype html><html><head><title>T</title><link rel="stylesheet" href="s.css"></head><body><main><h1>Hi</h1></main></body></html>', 's.css' => "/* caf\xE9 */ h1{color:red;font-family:'Caf\xE9'}"),
        'intake' => array('s.css' => "/* café */ h1{color:red;font-family:'Café'}"),
        'output' => "'Café'",
    ),
    'latin-1 linked js' => array(
        'files' => array('index.html' => '<!doctype html><html><head><title>T</title><script src="a.js"></script></head><body><main><h1>Hi</h1><button onclick="go()">x</button></main></body></html>', 'a.js' => "function go(){alert('caf\xE9')}"),
        'intake' => array('a.js' => "function go(){alert('café')}"),
        'output' => "alert('café')",
    ),
    'undeclared latin-1 html' => array(
        'files' => array('index.html' => "<!doctype html><html><head><title>T</title></head><body><main><h1>Caf\xE9</h1><p>na\xEFve \x93q\x94</p><script>var s='\xE9';</script></main></body></html>"),
        'intake' => array('index.html' => "<!doctype html><html><head><title>T</title></head><body><main><h1>Café</h1><p>naïve “q”</p><script>var s='é';</script></main></body></html>"),
        'output' => 'Café',
    ),
    'meta charset html' => array(
        'files' => array('index.html' => "<!doctype html><html><head><meta charset=\"iso-8859-1\"><title>T</title></head><body><main><h1>Caf\xE9</h1><form action=\"/x\"><input name=\"q\" value=\"\xE9\"></form></main></body></html>"),
        'intake' => array('index.html' => "<!doctype html><html><head><meta charset=\"iso-8859-1\"><title>T</title></head><body><main><h1>Café</h1><form action=\"/x\"><input name=\"q\" value=\"é\"></form></main></body></html>"),
        'output' => 'Café',
    ),
    'css charset and valid utf-8 passthrough' => array(
        'files' => array(
            'index.html' => "\xEF\xBB\xBF<!doctype html><html><head><title>T</title><link rel=\"stylesheet\" href=\"s.css\"></head><body><main><h1>Café</h1></main></body></html>",
            's.css' => "@charset \"iso-8859-15\";\nh1{font-family:'\xA4'}",
            'data.json' => "{\"name\":\"Caf\xC3\xA9\"}",
            'u.js' => "\xFF\xFE" . mb_convert_encoding("var s='Café';", 'UTF-16LE', 'UTF-8'),
            'logo.png' => array('content_base64' => base64_encode($png), 'mime_type' => 'image/png'),
        ),
        'intake' => array(
            'index.html' => "\xEF\xBB\xBF<!doctype html><html><head><title>T</title><link rel=\"stylesheet\" href=\"s.css\"></head><body><main><h1>Café</h1></main></body></html>",
            's.css' => "@charset \"iso-8859-15\";\nh1{font-family:'€'}",
            'data.json' => '{"name":"Café"}',
            'u.js' => "var s='Café';",
        ),
        'base64' => array('logo.png' => base64_encode($png)),
        'output' => 'Café',
    ),
    // Recorded resources stay byte-owned by the capture, even text ones.
    'svg resource keeps its bytes' => array(
        'files' => array('index.html' => '<p>x</p>', 'icon.svg' => array('content' => "<svg><title>Caf\xE9</title></svg>", 'mime_type' => 'image/svg+xml')),
        'intake' => array('icon.svg' => "<svg><title>Caf\xE9</title></svg>"),
        'output' => null,
    ),
);

foreach ($cases as $name => $case) {
    $normalized = (new ArtifactNormalizer())->normalize(array('entrypoint' => 'index.html', 'files' => $case['files']));
    $byPath = array_column($normalized['files'], null, 'path');
    foreach ($case['intake'] as $path => $expected) {
        if (($byPath[$path]['content'] ?? null) !== $expected) throw new RuntimeException("{$name}: {$path} intake content was " . bin2hex((string) ($byPath[$path]['content'] ?? '')));
    }
    foreach ($case['base64'] ?? array() as $path => $expected) {
        if (($byPath[$path]['content_base64'] ?? null) !== $expected || empty($byPath[$path]['binary'])) throw new RuntimeException("{$name}: binary {$path} changed at intake.");
    }

    if (null === $case['output']) continue;
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $case['files']))->toArray();
    if (!in_array($result['status'], array('success', 'success_with_warnings'), true)) {
        throw new RuntimeException("{$name}: status {$result['status']}: " . json_encode(array_column($result['diagnostics'] ?? array(), 'message', 'code'), JSON_INVALID_UTF8_SUBSTITUTE));
    }
    $json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (!str_contains($json, $case['output'])) throw new RuntimeException("{$name}: output lost {$case['output']}.");
}

if ( $failures > 0 ) {
    fwrite(STDERR, sprintf('artifact-normalizer-idempotence: %d passed, %d failed%s', $passes, $failures, PHP_EOL));
    exit(1);
}

fwrite(STDOUT, sprintf('artifact-normalizer-idempotence: %d passed%s', $passes, PHP_EOL));
