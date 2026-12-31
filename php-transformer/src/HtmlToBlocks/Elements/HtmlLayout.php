<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use DOMElement;

/** A single saved HTML stream, with block slots in source order. */
final class HtmlLayout
{
    /** @param \Closure(DOMElement): ?array<string,mixed> $convert */
    public function __construct(private readonly \Closure $convert)
    {
    }

    /** @return list<array<string,mixed>> */
    public function page(DOMElement $body): array
    {
        $blocks = array();
        foreach (iterator_to_array($body->childNodes) as $child) {
            if ($child instanceof DOMElement) {
                $block = ($this->convert)($child) ?? $this->island($child);
                if (null !== $block) $blocks[] = $block;
            } elseif (XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent)) {
                $blocks[] = $this->block(array($body->ownerDocument->saveHTML($child) ?: ''), array());
            }
        }
        return $blocks;
    }

    /** @return array<string,mixed>|null */
    private function island(DOMElement $root): ?array
    {
        $copy = $root->cloneNode(true);
        if (!$copy instanceof DOMElement) return null;
        $children = array();
        // Sanitize a complete fragment, never the potentially unbalanced pieces
        // on either side of an inner block. A private marker cannot collide with
        // authored comments, and never appears in the compiled output.
        $marker = 'be-layout-slot-' . bin2hex(random_bytes(16));
        $this->insertSlots($root, $copy, $marker, $children, 'main' === ShellLandmarkPolicy::elementLandmarkKind($root));
        $html = SourceDom::safeFallbackHtmlString(SourceDom::outerHtml($copy), false);
        if ('' === $html) return null;
        $pieces = preg_split('/<!--' . $marker . '(\d+)-->/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (false === $pieces) return null;
        $content = array();
        $innerBlocks = array();
        foreach ($pieces as $index => $piece) {
            if (1 === $index % 2) {
                $content[] = null;
                $innerBlocks[] = $children[(int) $piece];
            } elseif ('' !== $piece) {
                $content[] = $piece;
            }
        }
        return $this->block($content, $innerBlocks);
    }

    /** @param list<array<string,mixed>> $children */
    private function insertSlots(DOMElement $source, DOMElement $copy, string $marker, array &$children, bool $splitSections = false): void
    {
        $deviceClasses = EngineMarker::deviceVisibilityClasses($source, true);
        if (array() !== $deviceClasses) {
            $copy->setAttribute('class', SourceDom::mergeClassNames($copy->getAttribute('class'), implode(' ', $deviceClasses)));
        }
        $copies = iterator_to_array($copy->childNodes);
        foreach (iterator_to_array($source->childNodes) as $index => $child) {
            if (!$child instanceof DOMElement) continue;
            $block = ($this->convert)($child);
            if (null === $block && $splitSections && 'section' === strtolower($child->tagName)) {
                $block = $this->island($child);
            }
            if (null !== $block) {
                $copy->replaceChild($copy->ownerDocument->createComment($marker . count($children)), $copies[$index]);
                $children[] = $block;
            } elseif ($copies[$index] instanceof DOMElement && !in_array(strtolower($child->tagName), array('svg', 'math', 'script', 'style', 'template', 'noscript', 'iframe', 'textarea', 'select'), true)) {
                $this->insertSlots($child, $copies[$index], $marker, $children);
            }
        }
    }

    /**
     * @param list<string|null> $content
     * @param list<array<string,mixed>> $children
     * @return array<string,mixed>
     */
    private function block(array $content, array $children): array
    {
        return array(
            'blockName' => 'core/html',
            'attrs' => array(),
            'innerHTML' => implode('', array_filter($content, 'is_string')),
            'innerContent' => $content,
            'innerBlocks' => $children,
            '_authored_html_layout' => true,
        );
    }
}
