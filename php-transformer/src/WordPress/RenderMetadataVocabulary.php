<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPress;

/** @internal Shared allow-lists for block conversion and generated theme rendering. */
final class RenderMetadataVocabulary
{
    public const GROUP_TAGS = array('div', 'header', 'footer', 'main', 'section', 'article', 'aside', 'nav', 'fieldset', 'form');

    /** Text-entry types whose only editable content is a single line of text. */
    public const NATIVE_TEXT_INPUT_TYPES = array('text', 'email', 'search', 'tel', 'url', 'password', 'number');
}
