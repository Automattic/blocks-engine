<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// An auto-height grid sizes a `1fr` row like `minmax(auto, max-content)`: an
// item spanning that row and a `minmax(0, max-content)` row only adds height
// when it outgrows both rows' content. A `min-content` row has an intrinsic
// minimum, so the spanning item's whole height is pushed into it alone
// (250px + 196px instead of the source's 250px + 187px), shifting every row
// below it down.
$result = (new HtmlTransformer())->transform('<style>
.project{display:grid;height:auto;row-gap:0;grid-template-columns:1fr 1fr;grid-template-rows:minmax(0px,max-content) 1fr minmax(0px,max-content)}
.title{grid-area:1/1/2/2;height:250px}
.details{grid-area:2/1/3/2;height:187px}
.description{grid-area:1/2/3/3;min-height:0;align-self:start}
.description p{margin:0;height:196px}
.gallery{grid-area:3/1/4/3;height:900px}
</style><div class="project"><h1 class="title">Project Title</h1><div class="details"><p>Project Type</p></div><div class="description"><p>Project description</p></div><div class="gallery"><img src="hero.jpg" alt="Hero"></div></div>')->toArray();
$css = implode("\n", array_column($result['assets'] ?? array(), 'content'));

if (!preg_match('/\.project\{[^}]*grid-template-rows:minmax\(0px,max-content\) minmax\(auto,max-content\) minmax\(0px,max-content\)/', $css)) {
    throw new RuntimeException("Auto-height fractional row tracks must keep the fr track's automatic minimum instead of becoming min-content.\n" . $css);
}

echo "intrinsic-grid-fractional-row-spanning-item: ok\n";
