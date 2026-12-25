<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;
use DOMText;
use DOMComment;

/** Recognizes Core's comment form by its endpoint or its own field contract, not arbitrary contact forms. */
final class WordPressCommentForm
{
    /** Field ids the labels of Core's rendered comment form name. */
    private const LABELLED_FIELDS = array('comment', 'author', 'email', 'url', 'wp-comment-cookies-consent');

    public static function matches(DOMElement $element): bool
    {
        if ('form' !== strtolower($element->tagName)) return false;
        if ('commentform' !== $element->getAttribute('id') && !SourceDom::hasClass($element, 'comment-form')) return false;
        $fields = array();
        foreach ($element->getElementsByTagName('*') as $control) {
            if (in_array(strtolower($control->tagName), array('input', 'textarea'), true)) $fields[$control->getAttribute('name')] = true;
        }
        // Logged-in forms omit author/email/url. The comment and destination
        // fields are always present; none of their captured values are reused.
        if (!isset($fields['comment'], $fields['comment_post_ID'])) return false;
        $path = parse_url($element->getAttribute('action'), PHP_URL_PATH);
        if (is_string($path) && preg_match('~(?:^|/)wp-comments-post\.php$~', $path)) return true;
        // Security plugins rename the endpoint. Core's form id and its reply
        // field together still name the form.
        return 'commentform' === $element->getAttribute('id') && isset($fields['comment_parent']);
    }

    /**
     * The title Core prints directly before its form. Themes choose its markup,
     * so it is known by the cancel link Core puts inside it, or by Core's own
     * heading when replies are not threaded.
     */
    public static function isReplyTitle(DOMElement $element): bool
    {
        if (null === self::cancelLink($element) && ('reply-title' !== $element->getAttribute('id') || !preg_match('/^h[1-6]$/i', $element->tagName))) return false;
        $next = $element->nextSibling;
        while ($next instanceof DOMComment || ($next instanceof DOMText && '' === trim($next->textContent))) $next = $next->nextSibling;
        return $next instanceof DOMElement && self::matches($next);
    }

    /**
     * The form's source title for the block that renders it. Null when Core's
     * own title already says and is the same.
     *
     * @return array{text: string, tag: string, style?: string}|null
     */
    public static function replyTitle(DOMElement $form): ?array
    {
        $title = $form->previousElementSibling;
        if (null === $title || !self::isReplyTitle($title)) return null;
        $text = $title->textContent;
        $cancel = self::cancelLink($title)?->textContent ?? '';
        // Core prints the link last in the title.
        if ('' !== $cancel && false !== ($at = strrpos($text, $cancel))) $text = substr_replace($text, '', $at, strlen($cancel));
        $record = array('text' => trim(preg_replace('/\s+/u', ' ', $text) ?? $text), 'tag' => strtolower($title->tagName));
        $style = trim($title->getAttribute('style'));
        if ('' !== $style) $record['style'] = $style;
        return array('text' => 'Leave a Reply', 'tag' => 'h3') === $record ? null : $record;
    }

    private static function cancelLink(DOMElement $element): ?DOMElement
    {
        foreach ($element->getElementsByTagName('a') as $link) {
            if ('cancel-comment-reply-link' === $link->getAttribute('id')) return $link;
        }
        return null;
    }

    /**
     * Selectors, inside the form Core renders, for the labels and submit button
     * among these source elements. A label is addressed by the Core field it
     * names, so a rule for one field's label does not reach the others; a rule
     * for every label of the form addresses every rendered label.
     *
     * @param list<DOMElement> $elements
     * @return array{labels: list<string>, submit: string|null}
     */
    public static function renderedControls(array $elements): array
    {
        $labels = array();
        $submit = null;
        $forms = new \SplObjectStorage();
        foreach ($elements as $element) {
            $tag = strtolower($element->tagName);
            $isLabel = 'label' === $tag;
            // A button without a type submits its form; an input does not.
            $type = strtolower(trim($element->getAttribute('type')));
            $isSubmit = 'submit' === $type ? in_array($tag, array('input', 'button'), true) : 'button' === $tag && '' === $type;
            if (!$isLabel && !$isSubmit) continue;
            $form = SourceDom::ancestorElement($element, 'form');
            if (null === $form || !self::matches($form)) continue;
            if (!$isLabel) {
                $submit = 'input[type="submit"]';
                continue;
            }
            $forms[$form] = (isset($forms[$form]) ? $forms[$form] : 0) + 1;
            $field = $element->getAttribute('for');
            if (in_array($field, self::LABELLED_FIELDS, true)) $labels[] = 'label[for="' . $field . '"]';
        }
        foreach ($forms as $form) {
            $count = $form->getElementsByTagName('label')->length;
            // A sole label says nothing about the labels of other fields.
            if ($count === $forms[$form] && ($count > 1 || array() === $labels)) return array('labels' => array('label'), 'submit' => $submit);
        }
        return array('labels' => array_values(array_unique($labels)), 'submit' => $submit);
    }
}
