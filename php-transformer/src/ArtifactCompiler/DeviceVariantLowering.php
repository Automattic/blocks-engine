<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

/**
 * Runs the HTML compiler on one device variant wrapper after shared chrome is
 * paired. The site plan does not depend on conversion, so it asks for the
 * group here instead of restating how a wrapper lowers.
 */
final class DeviceVariantLowering
{
    private readonly HtmlTransformer $transformer;

    public function __construct()
    {
        $this->transformer = new HtmlTransformer();
    }

    /**
     * @param array<string,mixed> $attributes The wrapper's `class`, `id`, `style` and device tags.
     * @param string $css Author stylesheets that dress the wrapper.
     * @param bool $selectsDocument Whether the capture's selected document, not a viewport, shows the variant.
     * @return array{markup:string,assets:array<int,array<string,mixed>>} Block markup around placeholder content, and its generated assets.
     */
    public function lower(string $tagName, array $attributes, bool $empty, string $css, bool $selectsDocument, string $source): array
    {
        $html = '<' . $tagName;
        foreach ($attributes as $name => $value) $html .= ' ' . $name . '="' . htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        // Two blocks keep the wrapper from folding into a sole child.
        $html .= '>' . ($empty ? '' : '<p>a</p><p>b</p>') . '</' . $tagName . '>';
        $gate = $selectsDocument ? '<style ' . CaptureEvidence::DEVICE_VISIBILITY . '="">html[' . CaptureEvidence::SELECTED_DOCUMENT . '] a{}</style>' : '';
        $result = $this->transformer->transform($html, array(
            'source' => 'device-variant:' . $source,
            'static_css' => $css,
            'declarative_state_html' => $gate . $html,
            'skip_author_stylesheet_materialization' => true,
            'shared_chrome_paired' => true,
        ))->toArray();

        return array('markup' => trim((string) ($result['serialized_blocks'] ?? '')), 'assets' => $result['assets'] ?? array());
    }
}
