<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$html = <<<'HTML'
<style>
.choices{display:inline-grid;grid-template-columns:repeat(2,minmax(0,auto));gap:4px;overflow-x:auto}
.choice{white-space:nowrap}
@media(max-width:800px){.choices{display:flex;width:100%;flex-wrap:nowrap}.choice{flex:0 0 auto}}
</style>
<div class="choices" role="tablist" aria-label="Options">
    <button type="button" class="choice" role="tab" aria-selected="true">First choice</button>
    <button type="button" class="choice" role="tab" aria-selected="false">Next</button>
</div>
HTML;

$result = (new HtmlTransformer())->transform($html)->toArray();
$css = stripslashes((string) json_encode($result['assets']));
if ( 2 !== substr_count($result['serialized_blocks'], '<!-- wp:button ')
    || ! preg_match('/@media\\s*\\(max-width:800px\\)\\{[^{}]+wp-block-button__link\\{width:fit-content\\}/', $css)
    || str_contains($css, '>:where(.wp-block-button__link){box-sizing:border-box;width:100%!important}') ) {
    fwrite(STDERR, "The grid width overrides the intrinsic button widths in the narrow flex row.\n");
    exit(1);
}
