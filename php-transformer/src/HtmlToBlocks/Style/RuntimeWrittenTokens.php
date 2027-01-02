<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedChoiceGroupProjector;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedPanelClassProjector;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RouteStateProjector;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\FieldRevealRuntime;
use DOMElement;

/**
 * The classes and attributes a page's scripts may write after load, read
 * from script text. A write whose name is not a string literal (a variable, a
 * template, a whole `className`) may name anything, so it makes every class
 * (or attribute) runtime-written. The capture's own replay state on elements
 * (viewport-entrance poses, runtime state classes) names further tokens that
 * change after load. Reading is deliberately over-inclusive: a selector that
 * names a written token keeps its authored text.
 */
final class RuntimeWrittenTokens
{
    /** Properties that reflect to the attribute of the same (lowercased) name. */
    private const REFLECTED = 'hidden|open|disabled|checked|selected|value|required|readOnly|multiple|src|href|title|id|lang|dir|type|name|placeholder|tabIndex';

    /** @var array<string, true> */
    private array $classes = array();
    /** @var array<string, true> */
    private array $attributes = array();
    private bool $anyClass = false;
    private bool $anyAttribute = false;

    /**
     * @param list<string> $scripts
     * @param iterable<DOMElement> $elements Elements whose capture replay state names the tokens the capture's runtimes write.
     */
    public static function fromScripts(array $scripts, iterable $elements = array(), ?string $scriptHooks = null): self
    {
        $tokens = new self();
        foreach ($scripts as $script) $tokens->read($script);
        if (null !== $scriptHooks) $tokens->read($scriptHooks, true);
        foreach ($elements as $element) $tokens->readReplayState($element);
        return $tokens;
    }

    /**
     * The capture's viewport-entrance runtime swaps an element between its
     * before and after poses, and a script added the runtime state classes
     * after load. The tokens that differ between poses, the other attributes
     * a pose writes and the runtime state classes all change after load, so a
     * selector naming one depends on runtime state, not document structure.
     */
    private function readReplayState(DOMElement $element): void
    {
        foreach (preg_split('/\s+/', $element->getAttribute(CaptureEvidence::RUNTIME_STATE_CLASSES), -1, PREG_SPLIT_NO_EMPTY) ?: array() as $class) $this->classes[$class] = true;
        foreach (CapturedPanelClassProjector::writtenClasses($element) as $class) $this->classes[$class] = true;
        foreach (FieldRevealRuntime::writtenClasses($element) as $class) $this->classes[$class] = true;
        if (CapturedChoiceGroupProjector::writesHidden($element)) $this->attributes['hidden'] = true;
        $this->readRouteState($element);
        if (! $element->hasAttribute(CaptureEvidence::VIEWPORT_ENTRANCE)) return;
        $state = json_decode($element->getAttribute(CaptureEvidence::VIEWPORT_ENTRANCE), true);
        $attributes = is_array($state) && is_array($state['attributes'] ?? null) ? $state['attributes'] : null;
        if (null === $attributes) {
            // Unreadable replay state may write anything.
            $this->anyClass = true;
            $this->anyAttribute = true;
            return;
        }
        foreach ($attributes as $name => $poses) {
            $name = strtolower((string) $name);
            if ('class' !== $name) {
                $this->attributes[$name] = true;
                continue;
            }
            $before = self::classTokens(is_array($poses) ? $poses['before'] ?? null : null);
            $after = self::classTokens(is_array($poses) ? $poses['after'] ?? null : null);
            foreach (array_merge(array_diff($before, $after), array_diff($after, $before)) as $class) $this->classes[$class] = true;
        }
    }

    /**
     * A client router paints the served route's navigation item with class
     * tokens and attributes (`text-primary font-semibold`, `aria-current`)
     * the same item rests without on every other route. The captures prove
     * them route state ({@see RouteStateProjector::RESTING_STATE_ATTRIBUTE}):
     * the shared chrome rests the item and the served route's current item
     * wears them again, so they change with the route, not the document.
     */
    private function readRouteState(DOMElement $element): void
    {
        if (! $element->hasAttribute(RouteStateProjector::RESTING_STATE_ATTRIBUTE)) return;
        $state = json_decode($element->getAttribute(RouteStateProjector::RESTING_STATE_ATTRIBUTE), true);
        foreach (array('rest', 'current') as $side) {
            $values = is_array($state) && is_array($state[$side] ?? null) ? $state[$side] : array();
            foreach ($values as $name => $value) {
                $name = strtolower((string) $name);
                if ('class' !== $name) {
                    $this->attributes[$name] = true;
                    continue;
                }
                foreach ((array) $value as $class) if (is_string($class) && '' !== $class) $this->classes[$class] = true;
            }
        }
    }

    /** @return list<string> */
    private static function classTokens(mixed $value): array
    {
        return is_string($value) ? (preg_split('/\s+/', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: array()) : array();
    }

    /** @param array{classes: list<string>, attributes: list<string>} $tokens */
    public function writesAnyOf(array $tokens): bool
    {
        if (array() !== $tokens['classes'] && $this->anyClass) return true;
        if (array() !== $tokens['attributes'] && $this->anyAttribute) return true;
        foreach ($tokens['classes'] as $class) {
            if (isset($this->classes[$class]) || isset($this->attributes['class'])) return true;
        }
        foreach ($tokens['attributes'] as $attribute) {
            if (isset($this->attributes[$attribute])) return true;
        }
        return false;
    }

    public function writesAttribute(string $name): bool
    {
        return $this->anyAttribute || isset($this->attributes[$name]) || ('class' === $name && ($this->anyClass || array() !== $this->classes));
    }

    public function hasWrites(): bool
    {
        return $this->hasComputedClass() || array() !== $this->classes || array() !== $this->attributes;
    }

    public function hasComputedClass(): bool
    {
        return $this->anyClass || $this->anyAttribute;
    }

    public function hasComputedAttribute(): bool
    {
        return $this->anyAttribute;
    }

    private function read(string $script, bool $resolveLiterals = false): void
    {
        $bindings = array();
        if ($resolveLiterals && preg_match_all('/\bconst\s+([\w$]+)\s*=\s*([^;\r\n]+?)(?=;|\r|\n|$)/', $script, $declarations, PREG_SET_ORDER)) {
            foreach ($declarations as [, $variable, $value]) {
                $bindings[$variable] = array_key_exists($variable, $bindings) ? null : self::literalValues($value, $bindings);
            }
        }
        $values = static fn(string $expression): ?array => self::literalValues(trim($expression), $bindings);
        if (preg_match_all('/\b(?:classList\s*\.\s*(add|remove|toggle|replace)|(addClass|removeClass|toggleClass))\s*\(([^()]*(?:\([^()]*\)[^()]*)*)\)/', $script, $calls, PREG_SET_ORDER)) {
            foreach ($calls as $call) {
                $arguments = array_map('trim', explode(',', $call[3]));
                // `toggle(name, force)`: the force argument names no class.
                if ('toggle' === $call[1] || 'toggleClass' === $call[2]) $arguments = array_slice($arguments, 0, 1);
                foreach ($arguments as $argument) {
                    if (!$resolveLiterals) {
                        $this->readClassArguments(array($argument));
                    } else {
                        $this->readClassValues($values($argument));
                    }
                }
            }
        }
        if (!$resolveLiterals && preg_match('/\bclassName\s*(?:=(?!=)|\+=)|\b(?:setAttribute|attr)\s*\(\s*["\']class["\']\s*,|\bremoveAttribute\s*\(\s*["\']class["\']/', $script)) $this->anyClass = true;
        if ($resolveLiterals && preg_match_all('/\.\s*className\s*\+?=(?!=)\s*([^;\r\n}]+)/', $script, $assignments)) {
            foreach ($assignments[1] as $value) $this->readClassValues($values($value));
        }
        if (preg_match_all('/\b(?:setAttribute|removeAttribute|toggleAttribute|removeAttr)\s*\(\s*([^,)]*)/', $script, $calls)) {
            foreach ($calls[1] as $name) {
                if (!$resolveLiterals) {
                    $this->readAttributeName($name);
                    continue;
                }
                $names = $values($name);
                if (null === $names) $this->anyAttribute = true;
                foreach ($names ?? array() as $literal) $this->attributes[strtolower($literal)] = true;
            }
        }
        if (preg_match_all('/\.attr\s*\(\s*([^,)]*)\s*,/', $script, $calls)) {
            foreach ($calls[1] as $name) $this->readAttributeName($name);
        }
        if ($resolveLiterals && preg_match_all('/\.\s*dataset\s*(?:\.\s*([\w$]+)|\[([^\]]+)\])\s*\+?=(?!=)/', $script, $writes, PREG_SET_ORDER)) {
            foreach ($writes as $write) {
                $names = '' !== $write[1] ? array($write[1]) : $values($write[2]);
                if (null === $names) $this->anyAttribute = true;
                foreach ($names ?? array() as $name) $this->attributes['data-' . strtolower((string) preg_replace('/[A-Z]/', '-$0', $name))] = true;
            }
        }
        if (!$resolveLiterals && preg_match_all('/\bdataset\s*(?:\.\s*([A-Za-z_$][\w$]*)|\[\s*(["\'])([^"\']+)\2\s*\]|\[)/', $script, $writes, PREG_SET_ORDER)) {
            foreach ($writes as $write) {
                $name = '' !== ($write[1] ?? '') ? $write[1] : ($write[3] ?? '');
                if ('' === $name) {
                    $this->anyAttribute = true;
                    continue;
                }
                $this->attributes['data-' . strtolower((string) preg_replace('/[A-Z]/', '-$0', $name))] = true;
            }
        }
        if (preg_match_all('/\.\s*(' . self::REFLECTED . ')\s*=(?!=)/', $script, $writes)) {
            foreach ($writes[1] as $name) $this->attributes[strtolower($name)] = true;
        }
        if (preg_match('/\.\s*style\s*(?:\.|\[|=(?!=))|\bcssText\b/', $script)) $this->attributes['style'] = true;
    }

    /** @param array<string,list<string>|null> $bindings @return list<string>|null */
    private static function literalValues(string $expression, array $bindings): ?array
    {
        $expression = trim($expression);
        $literal = '(?:"[^"\\\\\\\\]*"|\'[^\'\\\\\\\\]*\'|`[^`$\\\\\\\\]*`)';
        if (preg_match('/^' . $literal . '$/D', $expression)) return array(substr($expression, 1, -1));
        if (preg_match('/^[\w$]+$/D', $expression)) return $bindings[$expression] ?? null;
        if (preg_match('/^[^?:]+\?\s*(' . $literal . ')\s*:\s*(' . $literal . ')$/D', $expression, $arms)) {
            return array(substr($arms[1], 1, -1), substr($arms[2], 1, -1));
        }
        return null;
    }

    /** @param list<string>|null $values */
    private function readClassValues(?array $values): void
    {
        if (null === $values) $this->anyClass = true;
        foreach ($values ?? array() as $value) foreach (self::classTokens($value) as $class) $this->classes[$class] = true;
    }

    /** @param list<string> $arguments */
    private function readClassArguments(array $arguments): void
    {
        foreach ($arguments as $argument) {
            if ('' === $argument) continue;
            if (1 !== preg_match('/^(["\'])([^"\'\\\\]*)\1$/', $argument, $literal)) {
                $this->anyClass = true;
                continue;
            }
            foreach (preg_split('/\s+/', trim($literal[2]), -1, PREG_SPLIT_NO_EMPTY) ?: array() as $class) $this->classes[$class] = true;
        }
    }

    private function readAttributeName(string $name): void
    {
        $name = trim($name);
        if (1 === preg_match('/^(["\'])([A-Za-z_:][\w.:-]*)\1$/', $name, $literal)) {
            $this->attributes[strtolower($literal[2])] = true;
            return;
        }
        $this->anyAttribute = true;
    }
}
