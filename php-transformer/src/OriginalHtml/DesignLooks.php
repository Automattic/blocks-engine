<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\OriginalHtml;

use Automattic\BlocksEngine\PhpTransformer\Css\AuthorCascadeLayerOrder;
use Automattic\BlocksEngine\PhpTransformer\Css\CssAnalysisLimits;
use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\Css\CssFontShorthand;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\Css\DeclarationCascade;
use Automattic\BlocksEngine\PhpTransformer\Css\MediaCondition;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use DOMElement;

/**
 * The design's own width, heading, button and field, for what a host adds to the site later.
 *
 * It finds the element that shows each best and returns the rules that reach it,
 * in cascade order, for the host to give to a selector of its own. Values stay as
 * the source wrote them, so variables, hover and phone rules keep working.
 *
 * A look is left out when the design has no clear one. A wrong look is worse than
 * the host's plain one.
 *
 * @phpstan-type Row array{media:string,state:string,style:string}
 */
final class DesignLooks
{
    private const BUTTON = '/^(?:background(?:-color|-image)?|color|border(?:-(?:top|right|bottom|left))?(?:-(?:color|style|width))?|border-(?:(?:top|bottom)-(?:left|right)-)?radius|padding(?:-(?:top|right|bottom|left|inline|block)(?:-(?:start|end))?)?|min-height|height|font(?:-(?:family|size|style|weight|stretch))?|line-height|letter-spacing|text-(?:transform|decoration(?:-line)?|shadow)|box-shadow|transition(?:-[a-z-]+)?|transform|filter|--.+)$/';
    private const FIELD = '/^(?:background(?:-color)?|color|border(?:-(?:top|right|bottom|left))?(?:-(?:color|style|width))?|border-(?:(?:top|bottom)-(?:left|right)-)?radius|font-family|--.+)$/';
    private const WIDTH = '/^(?:max-width|width|box-sizing|(?:margin|padding)(?:-(?:left|right|inline)(?:-(?:start|end))?)?|--.+)$/';
    /** Narrower than this is a column of text or a card. */
    private const LEAST_WIDTH = 800.0;

    /** @var array<string,list<array{selector:array<string,mixed>,state:string,media:string,declarations:array<string,string>,layer:?int,specificity:array{int,int,int},order:int}>> */
    private array $sheets = array();
    /** @var array<string,string> Variables every page has, from its root. */
    private array $variables = array();
    /** @var array<string,array<string,array{rows:list<Row>,pages:array<string,true>,count:int,chrome:bool}>> */
    private array $found = array('width' => array(), 'button' => array(), 'field' => array(), 'heading' => array(), 'title' => array());
    /** @var array<string,list<Row>|null> */
    private array $known = array();

    /** @var array<string,array{list<Row>,array<string,string>}> */
    private array $cascade = array();
    private const UNKNOWN = "\0";
    /** @var array<string,true> */
    private array $seen = array();
    private int $remaining = CssAnalysisLimits::MAX_SCANNED_SELECTORS * 512;

    /** Return the number of elements skipped on this page. @param string $css Its stylesheets, in the page's order. */
    public function add(string $file, string $html, string $css): int
    {
        if (strlen($css) > CssAnalysisLimits::MAX_STYLESHEET_BYTES) throw new \LengthException();
        if (!preg_match('//u', $css)) throw new \UnexpectedValueException();
        $sheet = hash('xxh128', $css);
        $page = $sheet . hash('xxh128', $html);
        if (isset($this->seen[$page])) return 0;
        $this->seen[$page] = true;
        $document = HtmlSerialization::parseDocument($html);
        $body = $document->getElementsByTagName('body')->item(0);
        if (null === $body || '' === trim($css)) return 0;
        $this->sheets[$sheet] ??= $this->rules($css);
        $this->remaining -= count($this->sheets[$sheet]) * ($document->getElementsByTagName('*')->length);
        if ($this->remaining < 0) throw new \LengthException('Site style analysis budget exceeded.');
        $this->cascade = $this->known = array();
        $this->variables = $this->properties($body, $sheet);

        $skipped = 0;
        foreach ($body->getElementsByTagName('*') as $element) {
            try {
                $tag = strtolower($element->tagName);
                $chrome = self::isChrome($element);
                $type = strtolower($element->getAttribute('type'));
                if (preg_match('/^h[1-3]$/', $tag) && !$chrome && '' !== trim($element->textContent)) {
                    $this->note('h1' === $tag ? 'title' : 'heading', $file, false, $this->heading($element, $sheet));
                }
                if ('a' === $tag || 'button' === $tag || ('input' === $tag && 'submit' === $type)) {
                    if ('' !== trim($element->textContent . $element->getAttribute('value')) && !$element->hasAttribute('aria-expanded')) $this->note('button', $file, $chrome, $this->look('button', $element, $sheet));
                } elseif ('textarea' === $tag || ('input' === $tag && in_array($type, array('', 'text', 'email', 'tel', 'url', 'search', 'number'), true))) {
                    $this->note('field', $file, $chrome, $this->look('field', $element, $sheet));
                } elseif ($element->hasChildNodes()) {
                    $this->note('width', $file, $chrome, $this->look('width', $element, $sheet));
                }
            } catch (\DomainException) {
                // An uncertain declaration must not expose a weaker style.
                ++$skipped;
            }
        }

        return $skipped;
    }

    /** @return array<string,list<Row>> The rules of each look the design has, by `width`, `title`, `heading`, `button` and `field`. */
    public function looks(): array
    {
        return array_filter(array_map(self::clearest(...), $this->found));
    }

    /**
     * The one the most pages have in their own content, then the one there is most of. Two alike are no clear look.
     *
     * @param array<string,array{rows:list<Row>,pages:array<string,true>,count:int,chrome:bool}> $found
     * @return list<Row>
     */
    private static function clearest(array $found): array
    {
        $own = array_filter($found, static fn(array $one): bool => $one['count'] > 0);
        // A width the header or footer shares with the content is the page's width.
        $shared = array_filter($own, static fn(array $one): bool => $one['chrome'] && str_contains($one['rows'][0]['style'], 'max-width'));
        $left = array_values(array() === $shared ? $own : $shared);
        $rank = static fn(array $one): array => array(count($one['pages']), $one['count']);
        usort($left, static fn(array $a, array $b): int => $rank($b) <=> $rank($a));

        return array() === $left || (isset($left[1]) && $rank($left[0]) === $rank($left[1])) ? array() : $left[0]['rows'];
    }

    /** @param list<Row>|null $rows */
    private function note(string $kind, string $file, bool $chrome, ?array $rows): void
    {
        if (null === $rows) return;
        $key = serialize($rows);
        $this->found[$kind][$key] ??= array('rows' => $rows, 'pages' => array(), 'count' => 0, 'chrome' => false);
        if ($chrome) {
            $this->found[$kind][$key]['chrome'] = true;
            return;
        }
        $this->found[$kind][$key]['pages'][$file] = true;
        ++$this->found[$kind][$key]['count'];
    }

    /** @return list<Row>|null */
    private function look(string $kind, DOMElement $element, string $sheet): ?array
    {
        // Only width walks back up the tree. Cache by the actual node within this document.
        if ('width' !== $kind) return $this->{$kind}($element, $sheet);
        $place = (string) $element->getNodePath();
        if (!array_key_exists($place, $this->known)) $this->known[$place] = $this->{$kind}($element, $sheet);

        return $this->known[$place];
    }

    /** Resolve the font on actual headings. Keep the host's own type scale. @return list<Row>|null */
    private function heading(DOMElement $element, string $sheet): ?array
    {
        $style = array();
        for ($at = $element; $at instanceof DOMElement; $at = $at->parentNode) {
            list(, $base) = $this->reaching($at, $sheet, '/^font(?:-family|-weight)?$/');
            $variables = str_contains(implode(';', $base), 'var(') ? $this->properties($at, $sheet) : array();
            $font = isset($base['font']) ? CssFontShorthand::expand($this->value($base['font'], $variables), true) : array();
            if (isset($base['font']) && array() === $font) return null;
            foreach (array('font-family', 'font-weight') as $property) {
                if (isset($style[$property])) continue;
                $value = $base[$property] ?? $font[$property] ?? '';
                if ('' === $value || 'inherit' === $value || 'unset' === $value) continue;
                $resolved = $this->value($value, $variables);
                if ('' === $resolved || preg_match('/^(?:initial|revert|revert-layer|bolder|lighter)$/i', $resolved) || str_contains($resolved, 'var(')) return null;
                $style[$property] = $resolved;
            }
            // A heading has a browser weight of its own unless the author explicitly inherits it.
            if ($at === $element && !isset($base['font-weight']) && !isset($style['font-weight'])) break;
            if (2 === count($style)) break;
        }
        if (array() === $style) return null;
        ksort($style);
        $declarations = array();
        foreach ($style as $name => $value) $declarations[] = $name . ':' . $value;

        return array(array('media' => '', 'state' => '', 'style' => implode(';', $declarations)));
    }

    /** @return list<Row>|null */
    private function button(DOMElement $element, string $sheet): ?array
    {
        list($rows, $base) = $this->reaching($element, $sheet, self::BUTTON);
        $fill = $this->value($base['background-color'] ?? $base['background'] ?? '');
        $padding = self::sides($base, 'padding');
        if ('' === $fill || preg_match('/^(?:none|transparent|inherit|initial|unset|0)\b|url\(|^rgba\([^)]*,\s*0\)/i', $fill) || !isset($base['color'])
            || null === $padding || !($this->pixels($padding[0]) > 0) || !$this->isKnown($rows, $element, $sheet)) return null;
        $isLink = 'a' === strtolower($element->tagName);
        if ($isLink) {
            foreach ($element->getElementsByTagName('*') as $child) {
                if (!in_array($child->tagName, array('span', 'strong', 'em', 'b', 'i', 'small', 'br'), true)) return null;
            }
            $vertical = CssValueSplitter::splitTopLevelWhitespace($base['padding-block'] ?? $base['padding-top'] ?? $base['padding'] ?? '');
            if ($this->pixels($vertical[0] ?? '') < 6 || $this->pixels($padding[0]) < 10) return null;
        }

        return array(array('media' => '', 'state' => '', 'style' => ($isLink ? 'border:0;font:inherit' : 'border:revert;font:revert') . ';border-radius:0;box-shadow:none;text-transform:none;letter-spacing:normal;text-decoration:none;align-content:center'), ...$rows);
    }

    /** @return list<Row>|null */
    private function field(DOMElement $element, string $sheet): ?array
    {
        list($rows, $base) = $this->reaching($element, $sheet, self::FIELD);
        $hasBorder = array() !== preg_grep('/^border(?!.*radius)/', array_keys($base));
        $fill = $base['background-color'] ?? $base['background'] ?? '';
        if (!$hasBorder || str_contains($fill, 'url(') || !$this->isKnown($rows, $element, $sheet)) return null;

        return array(array('media' => '', 'state' => '', 'style' => 'border-radius:0' . ('' === $fill ? '' : ';color:fieldtext')), ...$rows);
    }

    /** The outermost box with a greatest width that stands in the middle. @return list<Row>|null */
    private function width(DOMElement $element, string $sheet): ?array
    {
        list($rows, $base) = $this->reaching($element, $sheet, self::WIDTH);
        $margin = self::sides($base, 'margin');
        $limit = $base['max-width'] ?? '';
        $width = $base['width'] ?? '';
        // Accept a fluid wrapper only when it explicitly reserves space on both sides.
        if ('' === $limit && preg_match('/^min\((.+)\)$/i', $this->value($width), $match)) {
            $parts = CssValueSplitter::splitTopLevel($match[1], array(','));
            $limits = array_filter(array_map($this->pixels(...), $parts));
            if (2 === count($parts) && 1 === count($limits) && preg_grep('/^\s*(?:calc\(\s*)?100%\s+-\s+/', $parts)) {
                $limit = reset($limits) . 'px';
            }
        }
        if (array('auto', 'auto') !== $margin || !($this->pixels($limit) >= self::LEAST_WIDTH)) return null;
        for ($at = $element->parentNode; $at instanceof DOMElement; $at = $at->parentNode) if (null !== $this->look('width', $at, $sheet)) return null;

        $padding = self::sides($base, 'padding');
        $box = $base['box-sizing'] ?? 'content-box';
        if (('' === $width || '100%' === $width) && (null === $padding || 0.0 === $this->pixels($padding[0]))) {
            // The space at the sides is the one round the box.
            for ($at = $element->parentNode; $at instanceof DOMElement && 'body' !== $at->tagName; $at = $at->parentNode) {
                list($outer, $own) = $this->reaching($at, $sheet, '/^(?:padding(?:-(?:left|right|inline)(?:-(?:start|end))?)?|--.+)$/');
                $sides = self::sides($own, 'padding');
                if (null === $sides || 0.0 === $this->pixels($sides[0])) continue;
                $rows = array_merge($rows, $outer);
                $padding = $sides;
                $box = 'content-box';
                break;
            }
        }
        if (!$this->isKnown($rows, $element, $sheet) || (null === $padding && '' === $width)) return null;
        $flat = array();
        foreach ($rows as $row) {
            $style = array();
            foreach (CssRuleAnalyzer::declarationList($row['style']) as $one) {
                list($name, $value) = array($one['name'], $one['value'] . (($one['important'] ?? false) ? '!important' : ''));
                if (preg_match('/^(margin|padding)$/', $name)) {
                    $sides = self::sides(array($name => $one['value']), $name);
                    if (null === $sides) return null;
                    $style[] = $name . '-left:' . $sides[0] . ';' . $name . '-right:' . $sides[1];
                } elseif ('box-sizing' !== $name && !('width' === $name && '100%' === $value)) {
                    $style[] = $name . ':' . $value;
                }
            }
            if (array() !== $style) $flat[] = array('style' => implode(';', $style)) + $row;
        }

        return array(array('media' => '', 'state' => '', 'style' => 'max-width:none;width:auto;padding-left:0;padding-right:0;box-sizing:' . $box), ...$flat);
    }

    /**
     * The rules that reach an element, weakest first, and the values it has on a wide screen.
     *
     * @return array{list<Row>,array<string,string>}
     */
    private function reaching(DOMElement $element, string $sheet, string $properties): array
    {
        $key = $properties . $element->getNodePath();
        if (isset($this->cascade[$key])) return $this->cascade[$key];
        $found = array();
        foreach ($this->sheets[$sheet] as $rule) {
            $declarations = array_filter($rule['declarations'], static fn(string $name): bool => 1 === preg_match($properties, $name), ARRAY_FILTER_USE_KEY);
            if (array() !== $declarations && CssSelectorMatcher::matches($element, $rule['selector'], true)['matches']) $found[] = array('declarations' => $declarations, 'important' => false) + $rule;
        }
        usort($found, static fn(array $a, array $b): int => $a['order'] === $b['order'] ? 0 : (DeclarationCascade::wins($a, $b) ? 1 : -1));
        $style = $element->getAttribute('style');
        if (!self::complete($style)) throw new \DomainException();
        $inline = array_filter(self::declarations($style), static fn(string $name): bool => 1 === preg_match($properties, $name), ARRAY_FILTER_USE_KEY);
        if (array() !== $inline) $found[] = array('media' => '', 'state' => '', 'declarations' => $inline);

        $rows = $base = $held = array();
        foreach ($found as $rule) {
            $style = array();
            foreach ($rule['declarations'] as $name => $value) {
                if (self::UNKNOWN === $value) {
                    if ('/^--/' !== $properties) throw new \DomainException();
                    $base[$name] = self::UNKNOWN;
                    $held[$name] = true;
                    continue;
                }
                if (self::UNKNOWN === ($base[$name] ?? null)) continue;
                $style[] = ('height' === $name ? 'min-height' : $name) . ':' . $value;
                if ('' !== $rule['state'] || ('' !== $rule['media'] && !self::isWide($rule['media']))) continue;
                $isImportant = str_ends_with($value, '!important');
                if (isset($held[$name]) && !$isImportant) continue;
                if ($isImportant) $held[$name] = true;
                // A shorthand takes the place of what it sets.
                foreach (array_keys($base) as $set) if (str_starts_with($set, $name . '-')) unset($base[$set]);
                unset($base[$name]);
                $base[$name] = trim(str_replace('!important', '', $value));
            }
            $rows[] = array('media' => $rule['media'], 'state' => $rule['state'], 'style' => implode(';', $style));
        }

        return $this->cascade[$key] = array($rows, $base);
    }

    /** @return list<array{selector:array<string,mixed>,state:string,media:string,declarations:array<string,string>,layer:?int,specificity:array{int,int,int},order:int}> */
    private function rules(string $css): array
    {
        if (CssSyntaxScanner::closedAtEnd($css) !== $css) throw new \UnexpectedValueException();
        $rules = array();
        $selectors = 0;
        $flat = \Automattic\BlocksEngine\PhpTransformer\Css\CssNestingFlattener::flatten($css);
        $layers = array_flip((new AuthorCascadeLayerOrder())->names($flat));
        (new CssStylesheetTransformer())->visitStyleRules($flat, static function (string $prelude, string $body, array $conditions) use (&$rules, $layers, &$selectors): void {
            $uncertain = false;
            $media = '';
            $layer = null;
            foreach ($conditions as $condition) {
                if (preg_match('/^@layer\s*(.*)$/is', trim($condition), $match)) {
                    $layer = $layers[trim($match[1])] ?? 0;
                } elseif (preg_match('/^@media\s*(.+)$/is', trim($condition), $match)) {
                    if (!MediaCondition::targetsScreen($match[1])) return;
                    if (false !== strpbrk($match[1], '{}<')) $uncertain = true;
                    $media = '' === $media ? trim($match[1]) : MediaCondition::combine($media, trim($match[1]));
                    if (null === $media) return;
                } else {
                    return;
                }
            }
            $declarations = self::declarations($body);
            if (array() === $declarations) return;
            foreach (CssValueSplitter::splitTopLevel($prelude, array(',')) as $selector) {
                if (++$selectors > CssAnalysisLimits::MAX_SCANNED_SELECTORS) throw new \LengthException();
                $selector = trim($selector);
                $selector = (string) preg_replace('/:not\(\s*:(?:hover|active|focus|focus-visible|visited)\s*\)/i', '', $selector, -1, $negated);
                if ('' === $selector) $selector = '*';
                $focus = str_ends_with($selector, ':focus-visible');
                if ($focus) $selector = substr($selector, 0, -14);
                $parsed = CssSelectorMatcher::parse($selector);
                if (!$parsed['supported']) continue;
                $span = $parsed['pseudo_state_suffix_span'];
                $state = null === $span ? '' : substr(trim($selector), $span['start'], $span['end'] - $span['start']);
                $host = null === $span ? $selector : substr($selector, 0, $span['start']);
                if (preg_match('/:(?:hover|focus|active|visited)\b/i', $host) || str_contains($state, 'visited')) continue;
                if ($focus) $state .= ':focus-visible';
                $weight = CssSelectorMatcher::specificityCounts($parsed);
                $rules[] = array('selector' => $parsed, 'state' => $state, 'media' => $media, 'declarations' => $uncertain || $negated ? array_fill_keys(array_keys($declarations), self::UNKNOWN) : $declarations, 'layer' => $layer, 'specificity' => array($weight['ids'], $weight['classes'], $weight['types']), 'order' => count($rules));
            }
        });

        return $rules;
    }

    /** @return array<string,string> */
    private static function declarations(string $css): array
    {
        $declarations = array();
        foreach (CssRuleAnalyzer::declarationList($css) as $one) {
            $value = $one['value'];
            if (!self::plain($value) || (str_starts_with($one['name'], '--') && str_contains($value, 'var('))) {
                $declarations[$one['name']] = self::UNKNOWN;
            } elseif (($declarations[$one['name']] ?? '') !== self::UNKNOWN) {
                $declarations[$one['name']] = $value . (($one['important'] ?? false) ? '!important' : '');
            }
        }

        return $declarations;
    }

    private static function plain(string $value): bool
    {
        if (false !== strpbrk($value, '{}<') || preg_match('/url\s*\(/i', $value)) return false;
        return self::complete($value);
    }

    private static function complete(string $value): bool
    {
        if (str_ends_with(rtrim($value), '\\')) return false;
        $state = CssSyntaxScanner::state();
        for ($i = 0, $length = strlen($value); $i < $length;) {
            $i = CssSyntaxScanner::consume($value, $i, $state) ?? $i + 1;
        }

        return CssSyntaxScanner::isComplete($state);
    }

    /** Custom properties inherit from the nearest declaring ancestor. @return array<string,string> */
    private function properties(DOMElement $element, string $sheet): array
    {
        $variables = array();
        for ($at = $element; $at instanceof DOMElement; $at = $at->parentNode) {
            list(, $local) = $this->reaching($at, $sheet, '/^--/');
            $variables += $local;
        }

        return $variables;
    }

    /** Whether every variable of the rules is there on any page. @param list<Row> $rows */
    private function isKnown(array $rows, DOMElement $element, string $sheet): bool
    {
        $css = implode(';', array_column($rows, 'style'));
        preg_match_all('/(?<![\w-])(--[\w-]+)\s*:/', $css, $set);
        preg_match_all('/var\(\s*(--[\w-]+)\s*([,)])/', $css, $used, PREG_SET_ORDER);
        if (array() === $used) return true;
        $local = $this->properties($element, $sheet);
        foreach ($used as $one) {
            $name = $one[1];
            if (self::UNKNOWN === ($local[$name] ?? null)) return false;
            if (in_array($name, $set[1], true)) continue;
            if (($local[$name] ?? null) !== ($this->variables[$name] ?? null)) return false;
            if (',' !== $one[2] && !isset($this->variables[$name])) return false;
        }

        return true;
    }

    /** @param array<string,string>|null $variables */
    private function value(string $value, ?array $variables = null): string
    {
        $variables ??= $this->variables;
        for ($turn = 0; $turn < 5 && str_contains($value, 'var('); ++$turn) $value = (string) preg_replace_callback('/var\(\s*(--[\w-]+)\s*(?:,([^()]*))?\)/', fn(array $match): string => $variables[$match[1]] ?? trim($match[2] ?? $match[0]), $value);

        if (str_contains($value, self::UNKNOWN)) throw new \DomainException();

        return trim($value);
    }

    /** About how many pixels a length is, or null when that depends on the page. */
    private function pixels(string $value): ?float
    {
        $value = $this->value($value);
        if (preg_match('/^clamp\((.+)\)$/i', $value, $match)) $value = trim(CssValueSplitter::splitTopLevel($match[1], array(','))[2] ?? '');
        return CssLength::toPx($value, 16.0, 16.0);
    }

    /** Left and right of a margin or padding, or null when neither is set. @param array<string,string> $values @return array{string,string}|null */
    private static function sides(array $values, string $name): ?array
    {
        $left = $right = null;
        foreach ($values as $property => $value) {
            $parts = CssValueSplitter::splitTopLevelWhitespace($value);
            if ($property === $name && array() !== $parts) list($right, $left) = array($parts[1] ?? $parts[0], $parts[3] ?? $parts[1] ?? $parts[0]);
            elseif ($property === $name . '-inline' && array() !== $parts) list($left, $right) = array($parts[0], $parts[1] ?? $parts[0]);
            elseif (in_array($property, array($name . '-left', $name . '-inline-start'), true)) $left = $value;
            elseif (in_array($property, array($name . '-right', $name . '-inline-end'), true)) $right = $value;
        }

        return null === $left || null === $right ? null : array($left, $right);
    }

    /** Whether a condition holds on a screen 1300 pixels wide, as far as its widths tell. */
    private static function isWide(string $media): bool
    {
        if (preg_match('/prefers-|print|orientation|hover|pointer/i', $media)) return false;
        preg_match_all('/(min|max)-width\s*:\s*([\d.]+)(px|r?em)/i', $media, $limits, PREG_SET_ORDER);
        foreach ($limits as $limit) {
            $pixels = (float) $limit[2] * ('px' === strtolower($limit[3]) ? 1 : 16);
            if ('min' === strtolower($limit[1]) ? 1300 < $pixels : 1300 > $pixels) return false;
        }

        return array() !== $limits;
    }

    /** Whether the element is in the site's header, footer or a menu. */
    private static function isChrome(DOMElement $element): bool
    {
        for ($at = $element; $at instanceof DOMElement; $at = $at->parentNode) {
            if (in_array($at->tagName, array('main', 'section', 'article'), true)) return false;
            if (in_array($at->tagName, array('header', 'footer', 'nav'), true)) return true;
        }

        return false;
    }
}
