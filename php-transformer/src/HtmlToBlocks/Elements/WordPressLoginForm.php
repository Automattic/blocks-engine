<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlLabel;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\NativeButtonChrome;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use DOMElement;

/**
 * Binds the parts of a source login form to the markup wp_login_form() prints
 * for them, so the author's own rules style WordPress's form.
 */
final class WordPressLoginForm
{
    /** Source part => the paragraph WordPress prints around its counterpart. */
    private const PARAGRAPHS = array( 'identity' => 'login-username', 'password' => 'login-password', 'remember' => 'login-remember', 'submit' => 'login-submit' );

    /** Theme button properties a source submit may leave to the browser. */
    private const BUTTON_TEXT = array( 'letter-spacing', 'text-transform', 'text-decoration', 'box-shadow' );

    /**
     * @param array{identity: DOMElement, password: DOMElement, submit: DOMElement, remember?: DOMElement} $parts
     * @return string The class that scopes the projected rules to this form.
     */
    public static function bind(DOMElement $form, array $parts, HtmlTransformerSession $session, StyleResolver $resolver): string
    {
        $marker = 'blocks-engine-login-form-' . substr(hash('sha256', $form->ownerDocument?->saveHTML($form) ?: ''), 0, 12);
        $projections = $session->authorSelectorProjectionState();
        $projections->guardRenderedLoginForm();
        $bound = array();
        // Two classes outrank the theme's button styles and Core's block styles
        // and keep the author's rules in their own order among themselves.
        $host = '.' . $marker . '.' . $marker;
        $bind = static function (DOMElement $element, string $target) use ($form, $host, $projections, &$bound): void {
            $path = $element->getNodePath() ?? '';
            $bound[$path] = true;
            if ( $element->parentNode?->isSameNode($form) ) {
                $projections->installInnerHostChild($element, $host, ':where(' . $target . ')');
            } else {
                $projections->installInnerSubject($path, $host . ' :where(' . $target . ')');
            }
        };

        $fields = self::fieldContainer($form, $parts);
        $boxless = array( '.wp-block-loginout.has-login-form' );
        if ( $fields->isSameNode($form) ) {
            $boxless[] = 'form';
        } else {
            $bind($fields, 'form');
        }
        // The lowest specificity that beats a bare type rule.
        $scope = '.' . $marker . ' ';
        $css = '';
        foreach ( self::PARAGRAPHS as $name => $class ) {
            $control = $parts[$name] ?? null;
            if ( null === $control ) {
                $css .= $scope . '.' . $class . '{margin:0}';
                continue;
            }
            $bind($control, '.' . $class . '>' . ('remember' === $name ? 'label>input' : 'input'));
            $label = 'submit' === $name ? null : FormControlLabel::element($control);
            $wrapper = self::ownWrapper($control, $fields, $label);
            if ( null !== $wrapper ) {
                $bind($wrapper, '.' . $class);
            }
            if ( null !== $label && $label !== $wrapper ) {
                $bind($label, '.' . $class . '>label');
            }
            // Without a source box of its own, the paragraph has none either:
            // its label and control stay items of the form's layout.
            $css .= match ( true ) {
                null === $wrapper => $scope . '.' . $class . '{display:contents}',
                $wrapper === $label => $scope . '.' . $class . '{display:inline;margin:0}',
                'p' === strtolower($wrapper->tagName) => '',
                default => $scope . '.' . $class . '{margin:0}',
            };
        }
        // WordPress prints nothing for the rest of the source form's controls.
        foreach ( $form->getElementsByTagName('*') as $element ) {
            if ( ! isset($bound[$element->getNodePath() ?? '']) && in_array(strtolower($element->tagName), array( 'input', 'label' ), true) ) {
                $projections->installInnerSubject($element->getNodePath() ?? '', $host . ' :where(.blocks-engine-login-form-omitted)');
            }
        }
        $css .= $scope . ':where(' . implode(',', $boxless) . '){display:contents}';
        $css .= self::browserSubmitRules($parts['submit'], $scope . ':where(.login-submit>input)', $resolver);
        $session->generatedSupportStylesheetState()->registerNativeButton($marker, $css);

        return $marker;
    }

    /** The innermost element that holds every part of the form. */
    private static function fieldContainer(DOMElement $form, array $parts): DOMElement
    {
        for ( $container = $parts['submit']->parentNode; $container instanceof DOMElement && ! $container->isSameNode($form); $container = $container->parentNode ) {
            if ( SourceDom::elementContains($container, $parts['identity']) && SourceDom::elementContains($container, $parts['password']) ) {
                return $container;
            }
        }

        return $form;
    }

    /** The outermost element that holds this control, its label, and no other control. */
    private static function ownWrapper(DOMElement $control, DOMElement $container, ?DOMElement $label): ?DOMElement
    {
        $wrapper = null;
        for ( $element = $control->parentNode; $element instanceof DOMElement && ! $element->isSameNode($container); $element = $element->parentNode ) {
            foreach ( $element->getElementsByTagName('*') as $other ) {
                if ( ! $other->isSameNode($control) && FormControlClassifier::isControlElement($other) && 'hidden' !== FormControlClassifier::controlType($other) ) {
                    break 2;
                }
            }
            if ( null === $label || SourceDom::elementContains($element, $label) || $element === $label ) {
                $wrapper = $element;
            }
        }
        // WordPress nests the remember checkbox in its label, inside the paragraph.
        return 'checkbox' === FormControlClassifier::controlType($control) && null !== $label && $wrapper === $label ? null : $wrapper;
    }

    /** What the source submit leaves to the browser, not to the theme's buttons. */
    private static function browserSubmitRules(DOMElement $submit, string $selector, StyleResolver $resolver): string
    {
        $families = array( 'background' => 'background', 'border' => 'border', 'radius' => 'border-radius' );
        $properties = array_values(array_intersect_key($families, array_flip(NativeButtonChrome::userAgentFamilies($submit, $resolver))));
        array_push($properties, ...NativeButtonChrome::userAgentFontProperties($submit, $resolver));
        $declared = $resolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($submit, null);
        if ( ! isset($declared['all']) ) {
            foreach ( array( 'color', 'padding', ...self::BUTTON_TEXT ) as $property ) {
                if ( array() === preg_grep('/^' . $property . '(?:-|$)/', array_keys($declared)) ) {
                    $properties[] = $property;
                }
            }
        }

        return array() === $properties ? '' : $selector . '{' . implode(';', array_map(static fn (string $property): string => $property . ':revert', $properties)) . '}';
    }
}
