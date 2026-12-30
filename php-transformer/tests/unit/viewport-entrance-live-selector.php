<?php
declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Capture saves the after pose. The engine must be able to remove that pose
// and recover the authored paused binding, including through an ancestor
// identity that editable block serialization projects to a marker.
$state = htmlspecialchars(json_encode(array(
    'attributes' => array('data-entered' => array('before' => null, 'after' => 'done')),
    'threshold' => array(0.15),
    'cssAnimations' => array(array('name' => 'reveal')),
), JSON_THROW_ON_ERROR), ENT_QUOTES);
$html = '<main><div data-owner="card"><h2 id="title" class="heading" data-entered="done" data-blocks-engine-capture-viewport-entrance="' . $state . '">Welcome</h2></div></main>';
$css = '@keyframes reveal{from{opacity:0}to{opacity:1}}'
    . "\n[data-owner=\"card\"] :is(.heading):is(#title,[id^=\"title__\"]):not([data-entered=\"done\"]) \n{--entrance:reveal 1s backwards paused}"
    . '.heading{animation:var(--entrance,none)}';
$result = (new HtmlTransformer())->transform($html, array('static_css' => $css))->toArray();
$found = false;
foreach ($result['assets'] ?? array() as $asset) {
    $content = $asset['content'] ?? '';
    // Editor static-state rules retain the source text as an exclusion; they
    // cannot prove that the frontend binding survived projection.
    if (!str_contains($asset['path'] ?? '', 'editor-static-state')
        && str_contains($content, ':where(#title)')
        && str_contains($content, ':not([data-entered="done"]){--entrance:reveal')) {
        $found = true;
    }
}
if (!$found) {
    throw new RuntimeException('The public transform must preserve the replay-owned live pose selector.');
}
// A keyframe-only var() reader is not an ordinary style-rule consumer.
// Its inline value must survive normalization instead of falling back to
// a less-specific stylesheet definition.
$inline = (new HtmlTransformer())->transform(
    '<div id="scope" style="--clip-start:inset(100%)" data-blocks-engine-capture-viewport-entrance="' . $state . '"><h2>Title</h2></div>',
    array('static_css' => '@keyframes reveal{from{clip-path:var(--clip-start)}to{clip-path:inset(0)}}#scope{--clip-start:inset(50%);animation:reveal 1s backwards paused}')
)->toArray();
$carried = false;
foreach ($inline['assets'] ?? array() as $asset) {
    if (str_contains($asset['content'] ?? '', '--clip-start:inset(100%)')) $carried = true;
}
if (!$carried) throw new RuntimeException('Keyframe custom properties must retain their inline scope.');
// The static editor has no replay driver or render-time data attributes.
// Its repair must use the owner's editor identity without resetting authored
// transforms/clip paths on other captured content.
$editor = '';
foreach ($result['assets'] ?? array() as $asset) {
    if (str_contains($asset['path'] ?? '', 'editor-static-state')) $editor .= $asset['content'] ?? '';
}
if (!str_contains($editor, 'blocks-engine-editor-anchor-title')
    || !str_contains($editor, 'visibility:visible!important')
    || str_contains($editor, 'transform:none!important;clip-path:none!important')) {
    throw new RuntimeException('Editor replay owners need an identity-scoped visible resting state, not a geometry reset.');
}
// A replay owner is an independent box, even when its child is another
// Group. Coalescing must not move its binding or discard the child's scope.
$nested = (new HtmlTransformer())->transform(
    '<main><div class="outer"><div id="replay" data-blocks-engine-capture-viewport-entrance="' . $state . '"><div class="inner"><h2>Hi</h2><p>Text</p></div></div></div></main>',
    array('static_css' => '#replay{animation:reveal 1s paused}.inner{display:block}')
)->toArray();
$markup = $nested['serialized_blocks'] ?? '';
if (!str_contains($markup, 'blocksEngineRuntimeAttributes')
    || !str_contains($markup, '<div class="wp-block-group outer"><!-- wp:group {"anchor":"replay"')) {
    throw new RuntimeException('Wrapper normalization must retain replay-owned native Group metadata.');
}
// One rule can address a device copy that replays and one that never does.
// The replaying copy keeps its live pose; the other keeps its captured pose.
$copies = '<main><div id="line" data-entered="done" data-blocks-engine-capture-viewport-entrance="' . $state . '"><p>Wide</p></div><div id="line--copy"%s><p>Narrow</p></div></main>';
foreach (array('at rest' => '', 'already entered' => ' data-entered="done"') as $label => $attributes) {
    $mixed = (new HtmlTransformer())->transform(
        sprintf($copies, $attributes),
        array('static_css' => '@keyframes reveal{from{opacity:0}to{opacity:1}}:is(#line,#line--copy):not([data-entered="done"]){animation:reveal 1s backwards paused}')
    )->toArray();
    $live = false;
    foreach ($mixed['assets'] ?? array() as $asset) {
        if (str_contains($asset['path'] ?? '', 'editor-static-state')) continue;
        if (1 === preg_match('/:where\(\[data-blocks-engine-capture-viewport-entrance\]\):not\(\[data-entered="done"\]\)[^{}]*\{animation:reveal/', $asset['content'] ?? '')) $live = true;
        if (1 === preg_match('/(?<!viewport-entrance\]\)):not\(\[data-entered="done"\]\)[^{}]*\{animation:reveal/', $asset['content'] ?? '')) {
            throw new RuntimeException("A copy {$label} without a replay must not take the live pose.");
        }
    }
    if (!$live) throw new RuntimeException("A copy {$label} must not freeze the replaying copy's pose.");
}
echo "Viewport entrance live selector passed.\n";
