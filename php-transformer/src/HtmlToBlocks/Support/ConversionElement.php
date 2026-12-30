<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support;

use DOMAttr;
use DOMElement;
use DOMNode;

/**
 * Observe attribute edits and legacy DOM tree writes during lowering. Bulk DOM
 * rewrites (such as date picker and hidden disclosure preparation) run before
 * the index is installed. New lowering paths using other DOM mutation APIs
 * must invalidate the affected ancestry explicitly.
 */
final class ConversionElement extends DOMElement
{
    public function setAttribute(string $qualifiedName, string $value): DOMAttr|bool
    {
        $this->attributeChanging($qualifiedName);
        return parent::setAttribute($qualifiedName, $value);
    }

    public function removeAttribute(string $qualifiedName): bool
    {
        $this->attributeChanging($qualifiedName);
        return parent::removeAttribute($qualifiedName);
    }

    public function removeAttributeNode(DOMAttr $attr): DOMAttr|false
    {
        $this->attributeChanging($attr->name);
        return parent::removeAttributeNode($attr);
    }

    private function attributeChanging(string $name): void
    {
        // Facts read source identity, role, responsive sources, disclosure
        // attributes and data-* (including runtime selector evidence). None
        // of the facts depend on text, styles or inherited visibility.
        if (in_array($name, array('id', 'class', 'role', 'srcset', 'aria-controls', 'aria-expanded', 'aria-roledescription'), true)
            || str_starts_with($name, 'data-')) {
            ContainerFacts::changed($this->parentNode);
        }
    }

    public function appendChild(DOMNode $node): DOMNode|false
    {
        ContainerFacts::changed($node->parentNode);
        ContainerFacts::changed($this);
        return parent::appendChild($node);
    }

    public function insertBefore(DOMNode $node, ?DOMNode $child = null): DOMNode|false
    {
        ContainerFacts::changed($node->parentNode);
        ContainerFacts::changed($this);
        return parent::insertBefore($node, $child);
    }

    public function replaceChild(DOMNode $node, DOMNode $child): DOMNode|false
    {
        ContainerFacts::changed($node->parentNode);
        ContainerFacts::changed($this);
        return parent::replaceChild($node, $child);
    }

    public function removeChild(DOMNode $child): DOMNode|false
    {
        ContainerFacts::changed($this);
        return parent::removeChild($child);
    }
}
