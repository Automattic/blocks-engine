<?php
declare(strict_types=1);

/**
 * A paragraph whose text is followed by an `<audio>` or `<video>` (classic
 * editor podcast posts) keeps its text as an editable core/paragraph and
 * hoists the media into the native core/audio or core/video block, in source
 * order. The media element's own content (fallback link, fallback sentence,
 * BOM spans) is the player's fallback, not paragraph text. Before, the whole
 * paragraph was preserved as core/html.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$flatten = static function (array $blocks) use (&$flatten): array {
    $flat = array();
    foreach ( $blocks as $block ) {
        $flat[] = $block;
        array_push($flat, ...$flatten($block['innerBlocks'] ?? array()));
    }
    return $flat;
};

$bom = "\u{FEFF}";
$cases = array(
    'audio with fallback link' => array(
        'html' => '<p>Le président a renvoyé le texte en seconde lecture.<br>
Adopté par les députés.<br>
<audio controls="" preload="none" src="https://www.example.com/a.mp3"><source src="https://www.example.com/a.mp3" type="audio/mpeg"><a href="https://www.example.com/a.mp3">https://www.example.com/a.mp3</a></audio>
</p>',
        'text' => array( 'Le président a renvoyé le texte en seconde lecture.' ),
        'media' => 'core/audio',
        'src' => 'https://www.example.com/a.mp3',
    ),
    'audio with BOM span and several sources' => array(
        'html' => '<p>Débat africain du dimanche. <audio controls preload="none" src="https://www.example.com/b.mp3"><span>' . $bom . '</span><source src="https://www.example.com/b.mp3" type="audio/mpeg"><source src="https://www.example.com/b.ogg" type="audio/ogg">Votre navigateur ne supporte pas la balise AUDIO. </audio> Suite du débat.</p>',
        'text' => array( 'Débat africain du dimanche.', 'Suite du débat.' ),
        'media' => 'core/audio',
        'src' => 'https://www.example.com/b.mp3',
    ),
    'video' => array(
        'html' => '<p>Les raisons des coups d’État. <video controls preload="none" src="https://www.example.com/c.mp3"><span>' . $bom . '</span><source src="https://www.example.com/c.mp3"></video></p>',
        'text' => array( 'Les raisons des coups d’État.' ),
        'media' => 'core/video',
        'src' => 'https://www.example.com/c.mp3',
    ),
);

$failures = array();
foreach ( $cases as $label => $case ) {
    $result = ( new ArtifactCompiler() )->compile(array(
        'entrypoint' => 'website/index.html',
        'files' => array( 'website/index.html' => '<html><head></head><body><main><article>' . $case['html'] . '</article></main></body></html>' ),
    ))->toArray();
    $serialized = (string) ($result['serialized_blocks'] ?? '');
    $sequence = array();
    foreach ( $flatten($result['blocks'] ?? array()) as $block ) {
        $name = (string) ($block['blockName'] ?? '');
        if ( 'core/html' === $name ) {
            $failures[] = $label . ': the paragraph is preserved as core/html: ' . $serialized;
            continue 2;
        }
        if ( 'core/paragraph' === $name ) {
            $sequence[] = trim(strip_tags((string) ($block['attrs']['content'] ?? $block['innerHTML'] ?? '')));
        } elseif ( $case['media'] === $name ) {
            $sequence[] = $name;
            if ( $case['src'] !== ($block['attrs']['src'] ?? '') ) {
                $failures[] = $label . ': the media block keeps the source URL: ' . (string) json_encode($block['attrs'] ?? array());
            }
        }
    }
    $expected = array( $case['text'][0], $case['media'] );
    if ( isset($case['text'][1]) ) {
        $expected[] = $case['text'][1];
    }
    $sequence = array_map(static fn (string $item): string => preg_replace('/\s+/u', ' ', $item) ?? $item, $sequence);
    $matches = count($expected) === count($sequence);
    foreach ( $expected as $index => $item ) {
        $matches = $matches && str_starts_with($sequence[$index] ?? '', $item);
    }
    if ( ! $matches ) {
        $failures[] = $label . ': text paragraph and media block in source order, got ' . (string) json_encode($sequence, JSON_UNESCAPED_UNICODE) . ': ' . $serialized;
    }
}

if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}

echo 'Paragraph media children: ' . count($cases) . " cases passed\n";
