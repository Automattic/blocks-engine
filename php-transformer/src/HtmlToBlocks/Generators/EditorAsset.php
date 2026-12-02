<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators;

use Automattic\BlocksEngine\PhpTransformer\Support\EditorAsset as BundledEditorAsset;

/** Loads editor scripts bundled with the transformer package. */
final class EditorAsset
{
    /** @param string $relative Package-authored path under resources/editor/. */
    public static function load(string $relative): string
    {
        return BundledEditorAsset::load($relative);
    }
}
