<?php
declare(strict_types=1);

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A header whose search field rests clipped to a sliver beside its button.
$change = static fn (string $class): string => ' data-blocks-engine-capture-field-reveal="' . htmlspecialchars('{"add":["' . $class . '"],"remove":[]}', ENT_QUOTES) . '"';
$html = '<!doctype html><html><head><title>Sample</title><style>.bar{display:flex}.find{position:relative;width:40px;height:40px}.clip{position:absolute;right:0;top:0;width:8px;height:40px;overflow:hidden}.clip input{width:250px;height:40px}.find.wide .clip{width:250px;z-index:3}.bar.busy .name{opacity:0}</style></head><body><header>'
    . '<div class="bar"' . $change('busy') . '><strong class="name">Sample</strong><div class="find"' . $change('wide') . '><button type="button" aria-label="Open finder" data-blocks-engine-capture-field-reveal-trigger="">+</button>'
    . '<div class="clip"><form action="/search"><input name="q" type="text" placeholder="Look" aria-label="Look"></form></div></div></div></header><main><h1>Sample page</h1><p>Some text.</p></main>'
    . '<script data-blocks-engine-capture-field-reveal-runtime>throw new Error("capture plumbing must not ship");</script></body></html>';

return array('html' => $html, 'compile' => static fn (string $html): array => (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray());
