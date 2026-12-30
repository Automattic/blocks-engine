<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A script-drawn player whose script the capture did not keep: a named group of
// playback buttons over a bare video. Nothing in it works, so the video gets
// the browser's controls instead. The page scrolls inside an app frame, and the
// player's frame crops the bottom 50px of a video drawn taller than it.
$group = static fn (string $id, int $top, string $label = 'Video controls', string $extra = ''): string => <<<HTML
<div class="layer" data-blocks-engine-node-id="layer$id" data-box="0,$top,800,450" style="position:absolute;top:{$top}px;left:0;width:800px;height:450px">
<div role="group" aria-label="$label" data-blocks-engine-node-id="group$id" data-box="0,$top,800,450" style="position:absolute;inset:0;opacity:0;pointer-events:none">
<input type="range" aria-label="Seek bar" min="0" max="12.5" value="0"><p>0.0s</p>
<button type="button" aria-label="Toggle mute" aria-describedby="tip$id"><svg viewBox="0 0 8 8"><path d="M0 0h8v8z"/></svg></button>
<button type="button" aria-label="Play"><svg viewBox="0 0 8 8"><path d="M0 0l8 4-8 4z"/></svg></button>$extra
</div></div>
HTML;
$player = static fn (string $id, int $top, string $video, int $height = 500): string => <<<HTML
<div class="frame" data-blocks-engine-node-id="frame$id" data-box="0,$top,800,450,hidden" style="position:relative;overflow:hidden;width:800px;height:450px">
<div class="fill" data-blocks-engine-node-id="fill$id" data-box="0,$top,800,$height">$video</div></div>
HTML;
$page = static fn (string $body): string => <<<HTML
<!doctype html><html><head><title>Film</title><style>.app{height:300px;overflow:hidden}.scroller{position:relative;height:300px;overflow:auto}video,img{display:block;width:100%}video{pointer-events:none}</style></head><body>
<div class="app" data-blocks-engine-node-id="app" data-box="0,0,1000,300,hidden"><div class="scroller" data-blocks-engine-node-id="scroller" data-box="0,0,1000,300,auto">
<h1>A short film</h1>
$body
<p>Words after the film.</p>
</div></div></body></html>
HTML;
$video = '<video src="media/film.mp4" muted playsinline></video>';
$tip = '<div id="tipA" role="tooltip" aria-hidden="true">Toggle mute</div>';

/** Compiles a page whose `data-box="x,y,width,height[,overflow]"` attributes become its box tree. */
$compile = static function (string $html, array $files = array()): array {
    $nodes = array();
    $html = (string) preg_replace_callback('/ data-blocks-engine-node-id="(\w+)" data-box="([^"]+)"(?: style="([^"]*)")?/', static function (array $match) use (&$nodes): string {
        $box = explode(',', $match[2]);
        preg_match('/position:(\w+)/', $match[3] ?? '', $position);
        $viewport = array(
            'border_box' => array('x' => (float) $box[0], 'y' => (float) $box[1], 'width' => (float) $box[2], 'height' => (float) $box[3]),
            'used_styles' => array(
                'display' => 'block', 'position' => $position[1] ?? 'static', 'overflow-x' => $box[4] ?? 'visible', 'overflow-y' => $box[4] ?? 'visible',
                'background-color' => 'rgba(0, 0, 0, 0)', 'background-image' => 'none', 'box-shadow' => 'none', 'max-height' => 'none',
                'border-top' => '0px none rgb(0, 0, 0)', 'border-right' => '0px none rgb(0, 0, 0)', 'border-bottom' => '0px none rgb(0, 0, 0)', 'border-left' => '0px none rgb(0, 0, 0)',
            ),
        );
        $nodes[$match[1]] = array('children' => array(), 'viewports' => array('desktop' => $viewport, 'mobile' => $viewport));

        return ' data-blocks-engine-node-id="' . $match[1] . '"' . (isset($match[3]) ? ' style="' . $match[3] . '"' : '');
    }, $html);

    return (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files + array(
        'index.html' => $html,
        'media/film.mp4' => 'film',
        'media/other.mp4' => 'other',
        'media/still.png' => (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='),
        'box-tree/index.json' => json_encode(array(
            'schema' => 'blocks-engine/box-tree/v2', 'source_path' => 'index.html', 'source_hash' => hash('sha256', $html),
            'viewports' => array('desktop' => array('width' => 1000, 'height' => 300), 'mobile' => array('width' => 1000, 'height' => 300)), 'nodes' => $nodes,
        ), JSON_THROW_ON_ERROR),
    )))->toArray();
};
$css = static fn (array $result): string => implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));

$failures = array();
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if (! $condition) {
        $failures[] = $message;
    }
};

// The still a phone kept in the video's place is the video's poster.
$deviceCopies = '<video class="data-blocks-engine-capture-desktop-only" src="media/film.mp4" muted playsinline></video><div class="data-blocks-engine-capture-mobile-only"><img src="media/still.png" alt=""></div>';
$handedBack = array(
    'one player' => array($player('A', 100, $video) . $group('A', 100) . $tip, 1, true),
    'a player its frame does not crop' => array($player('A', 100, $video, 450) . $group('A', 100) . $tip, 1, false),
    'a player with a phone still' => array($player('A', 100, $deviceCopies) . $group('A', 100) . $tip, 1, true),
    'two players' => array($player('A', 100, $video) . $group('A', 100) . $tip . $player('B', 700, str_replace('film', 'other', $video)) . $group('B', 700), 2, true),
    'a player above an unrelated video' => array($player('A', 100, $video) . $group('A', 100) . $tip . $player('B', 700, str_replace('film', 'other', $video)), 1, true),
);
foreach ($handedBack as $case => list($body, $count, $cropped)) {
    $result = $compile($page($body));
    $markup = $result['serialized_blocks'];
    $assert($count === preg_match_all('/<video [^>]*controls/', $markup), "$case: each operated video has native controls: $markup");
    $assert(! str_contains($markup, '<!-- wp:custom/') && ! str_contains($markup, 'Seek bar') && ! str_contains($markup, '0.0s'), "$case: the inert layer is gone: $markup");
    $assert(! str_contains($markup, 'Toggle mute'), "$case: the layer's tooltip is gone: $markup");
    $assert(str_contains($markup, 'A short film') && str_contains($markup, 'Words after the film.'), "$case: the page's words stay: $markup");
    $assert(1 === preg_match('/pointer-events:\s*auto\s*!important/', $css($result)), "$case: the video takes the pointer");
    $assert($cropped === (1 === preg_match('/>video\{[^}]*object-fit:inherit/', $css($result)) && 1 === preg_match('/object-fit:\s*cover\s*!important/', $css($result))), "$case: the video is cropped only when its frame crops it");
    $assert(in_array('captured_player_controls_replaced', array_column($result['diagnostics'], 'code'), true), "$case: the replacement is reported");
}
$still = $compile($page($handedBack['a player with a phone still'][0]))['serialized_blocks'];
$assert(1 === preg_match('/<video [^>]*poster="[^"]*still\.png"/', $still) && ! str_contains($still, '<!-- wp:image') && ! str_contains($still, 'capture-desktop-only'), 'the phone still becomes the poster of a video every device shows: ' . $still);

// A still with words of its own stays a picture.
$described = $compile($page($player('A', 100, str_replace('alt=""', 'alt="The cast on stage"', $deviceCopies)) . $group('A', 100)))['serialized_blocks'];
$assert(str_contains($described, 'The cast on stage') && ! str_contains($described, 'poster='), 'a described still stays content: ' . $described);

// Everything unproven stays exactly as the page had it.
$one = $player('A', 100, $video) . $group('A', 100);
$kept = array(
    'a group with another action' => $player('A', 100, $video) . $group('A', 100, 'Video controls', '<button type="button" aria-label="Buy tickets">Buy</button>'),
    'a group with a link' => $player('A', 100, $video) . $group('A', 100, 'Video controls', '<a href="/transcript">Transcript</a>'),
    'a group with a caption' => $player('A', 100, $video) . $group('A', 100, 'Video controls', '<p>Filmed in one take</p>'),
    'a group with its own handler' => str_replace('aria-label="Play"', 'aria-label="Play" onclick="start()"', $one),
    'a page script that plays the video' => $one . '<script>document.querySelector("[aria-label=Play]").onclick=function(){document.querySelector("video").play()}</script>',
    'a page script the capture could not read' => $one . '<script src="player.js"></script>',
    'a group beside the video' => $player('A', 100, $video) . $group('A', 700),
    'a group over a video and an embed' => $player('A', 100, $video) . $player('B', 100, '<iframe src="https://player.example/1" title="Film"></iframe>') . $group('A', 100),
    'two groups over one video' => $one . $group('B', 100),
    'a player labelled in another language' => str_replace(array('Seek bar', 'Toggle mute', '"Play"'), array('Suchleiste', 'Stummschalten', '"Wiedergabe"'), $player('A', 100, $video) . $group('A', 100, 'Videosteuerung')),
    'a player with buttons in another language' => str_replace('"Toggle mute"', '"Stummschalten"', $one),
);
foreach ($kept as $case => $body) {
    $result = $compile($page($body));
    $markup = $result['serialized_blocks'];
    $assert(! in_array('captured_player_controls_replaced', array_column($result['diagnostics'], 'code'), true) && 0 === preg_match('/<video [^>]*controls/', $markup), "$case: the player is left alone: $markup");
    $assert(1 === preg_match('/Seek bar|Suchleiste/', $markup), "$case: its controls stay: $markup");
}
$assert(str_contains($compile($page($kept['a group with a link']))['serialized_blocks'], 'Transcript'), 'a link in the group stays');

// A decorative loop has no controls to hand back.
$decorative = $compile($page($player('A', 100, '<video src="media/film.mp4" muted autoplay loop playsinline></video>') . '<button type="button" aria-label="Play">Next slide</button>'))['serialized_blocks'];
$assert(str_contains($decorative, '<video') && 0 === preg_match('/<video [^>]*controls/', $decorative), 'a decorative video gains no controls: ' . $decorative);

if (array() !== $failures) {
    fwrite(STDERR, implode("\n\n", array_map(static fn (string $failure): string => substr($failure, 0, 1500), $failures)) . "\n");
    exit(1);
}
echo "captured player controls passed\n";
