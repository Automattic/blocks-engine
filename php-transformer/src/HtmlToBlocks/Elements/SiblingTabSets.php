<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\TabsPattern;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorSelectorProjectionState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceStyleResolutionState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;
use DOMNode;

/** Gives contiguous, independently named sibling tab sets to the existing tabs pattern. */
final class SiblingTabSets
{
    public function __construct(
        private readonly SourceStyleResolutionState $styles,
        private readonly AuthorSelectorProjectionState $projections
    ) {
    }

    public function wrapSets(DOMElement $body): void
    {
        $rowsByParent = array();
        foreach ( $body->getElementsByTagName('*') as $row ) {
            if ( 'tablist' === SourceDom::role($row) && $row->parentNode instanceof DOMElement ) {
                $rowsByParent[$row->parentNode->getNodePath()][] = $row;
            }
        }

        $paths = array();
        $wrapped = false;
        foreach ( $rowsByParent as $rows ) {
            $parent = $rows[0]->parentNode;
            if ( count($rows) < 2 || ! $parent instanceof DOMElement || ! $this->stacks($parent) ) {
                continue;
            }
            $sets = array();
            foreach ( $rows as $row ) {
                $run = $this->contiguousSet($row);
                if ( null === $run ) {
                    // Leave the whole parent alone if a row needs the existing
                    // handling for gaps, panel hosts, or another pairing convention.
                    continue 2;
                }
                $sets[] = $run;
            }

            $document = $parent->ownerDocument;
            if ( array() === $paths ) {
                foreach ( $document->getElementsByTagName('*') as $element ) {
                    $paths[$element->getNodePath()] = $element;
                }
            }
            $elements = iterator_to_array($document->getElementsByTagName('*'), false);
            $before = $this->rules($elements);
            $wrappers = array();
            foreach ( $sets as $set ) {
                $wrapper = $document->createElement('div');
                $set[0]->before($wrapper);
                $wrapper->append(...$set);
                $wrappers[] = $wrapper;
            }
            $this->styles->invalidateSelectorMatches();
            // Child, sibling, positional and relational selectors can read the
            // old tree. Do not box sets if the author styles would change.
            if ( $before !== $this->rules($elements) || array_fill(0, count($wrappers), array()) !== $this->rules($wrappers) ) {
                foreach ( $wrappers as $index => $wrapper ) {
                    $wrapper->before(...$sets[$index]);
                    $wrapper->remove();
                }
                $this->styles->invalidateSelectorMatches();
            } else {
                $wrapped = true;
            }
        }

        if ( $wrapped ) {
            $this->projections->moveSourcePaths(array_map(static fn (DOMElement $element): ?string => $element->getNodePath(), $paths));
        }
    }

    /** @return array{0: DOMElement, ...<int, DOMNode>}|null Row through the last panel, in source order. */
    private function contiguousSet(DOMElement $row): ?array
    {
        $tabs = array();
        foreach ( $row->getElementsByTagName('*') as $element ) {
            if ( 'tab' === SourceDom::role($element) ) {
                if ( 'button' !== strtolower($element->tagName) ) {
                    return null;
                }
                $tabs[] = $element;
            }
        }
        $panels = count($tabs) < 2 ? null : TabsPattern::namedPanelTargets($row, $tabs);
        if ( null === $panels ) {
            return null;
        }

        $set = array( $row );
        $remaining = count($panels);
        for ( $next = $row->nextSibling; null !== $next; $next = $next->nextSibling ) {
            $set[] = $next;
            if ( ! $next instanceof DOMElement ) {
                continue;
            }
            if ( 'tablist' === SourceDom::role($next) || ! in_array($next, $panels, true) ) {
                return null;
            }
            if ( 0 === --$remaining ) {
                return $set;
            }
        }

        return null;
    }

    private function stacks(DOMElement $parent): bool
    {
        if ( ! in_array(strtolower($parent->tagName), array( 'body', 'article', 'div', 'main', 'section', 'aside' ), true)
            || SourceDom::hasDirectText($parent) ) {
            return false;
        }
        $declarations = array_column($this->styles->matchingRules($parent, 'static-conditional'), 'declarations');
        $declarations[] = SourceDeclarations::inline($parent);
        foreach ( $declarations as $rule ) {
            if ( ! in_array(CssValueInspector::declared($rule, 'display'), array( '', 'block', 'flow-root' ), true)
                || isset($rule['columns']) || isset($rule['column-count']) || isset($rule['column-width']) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<DOMElement> $elements
     * @return list<list<array<string, mixed>>>
     */
    private function rules(array $elements): array
    {
        return array_map(fn (DOMElement $element): array => $this->styles->matchingRules($element, 'static-conditional'), $elements);
    }
}
