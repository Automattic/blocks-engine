<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPress;

/** @internal Shared allow-lists for block conversion and generated theme rendering. */
final class RenderMetadataVocabulary
{
    public const GROUP_TAGS = array('div', 'header', 'footer', 'main', 'section', 'article', 'aside', 'nav', 'fieldset', 'form');

    /** Text-entry types whose only editable content is a single line of text. */
    public const NATIVE_TEXT_INPUT_TYPES = array('text', 'email', 'search', 'tel', 'url', 'password', 'number');

    /** Paragraph metadata naming the control id a core paragraph labels: the theme publishes it as `<label for>`. */
    public const LABEL_FOR = 'blocksEngineLabelFor';

    /** Button metadata holding a copy control's payload, feedback and authored name: the theme publishes the copy contract on the button. */
    public const COPY_TO_CLIPBOARD = 'blocksEngineCopyToClipboard';

    /** Comments form metadata holding the source title's text, tag and inline style: the theme passes them to Core's form. */
    public const COMMENT_REPLY_TITLE = 'blocksEngineCommentReplyTitle';
    /** Marks the comments area that stands for a captured comment composer; true in the default device's copy. The theme renders one area per post. */
    public const COMMENT_AREA = 'blocksEngineCommentArea';

    /** Block metadata listing the preset-capable properties the source's own inline style declares and another device's style drops. Preset binding never gives them a preset class, which would outlive the swap; nothing renders it. */
    public const DEVICE_DROPPED_INLINE = 'blocksEngineDeviceDroppedInline';

    /** Tab list metadata listing, per tab, the attributes its button gets: core saves the buttons bare, so the theme publishes them there. */
    public const TAB_ATTRIBUTES = 'blocksEngineTabAttributes';

    /** The two synthetic content envelopes emitted for a captured dialog's distinct states. */
    public const DIALOG_CLOSED_CONTENT = 'captured-dialog-closed-content';
    public const DIALOG_OPEN_CONTENT = 'captured-dialog-open-content';
    public const DIALOG_STATE_CLASSES = array(self::DIALOG_CLOSED_CONTENT, self::DIALOG_OPEN_CONTENT);

    /** Class prefix on an entry of a captured dialog: hidden while the dialog is opened by its trigger with this number, counted from one. */
    public const DIALOG_HIDDEN_FOR_TRIGGER = 'captured-dialog-hidden-for-trigger-';

    /** Group metadata holding the class list of a dialog state envelope rendered around it. */
    public const DIALOG_STATE_WRAPPER = 'blocksEngineDialogStateWrapper';

    /** Marks a submenu that opens inside its menu, as the source's does, instead of over it: the theme keeps it open until its toggle closes it. */
    public const NAVIGATION_IN_FLOW_SUBMENU = 'blocks-engine-navigation-in-flow-submenu';

    /** Original block depth of a shell used solely to fit native Groups into the depth budget. */
    public const DEPTH_FOLD = 'blocksEngineDepthFold';
}
