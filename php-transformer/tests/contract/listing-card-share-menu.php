<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;

foreach (array('button', 'control-box', 'mismatched-control-box') as $form) {
    $controlBox = 'button' !== $form;
    $mismatched = 'mismatched-control-box' === $form;
    $files = array('index.html' => '<main><h1>Field journal</h1></main>');
    $cards = '';
    foreach (array('river', 'wood') as $slug) {
        $title = ucfirst($slug);
        $href = '/notes/' . $slug . '/';
        $body = 'Notes from the ' . $slug . '.';
        $trigger = '<button class="sharing-button" id="show-' . $slug . '" aria-controls="options-' . $slug . '">Share</button>';
        $panelAttributes = '';
        $panelId = ($mismatched ? 'unrelated-' : 'options-') . $slug;
        if ($controlBox) {
            // A neutral reduction of an icon-only control with an adopted panel.
            $trigger = '<button class="sharing-button" role="button" aria-label="Share" aria-haspopup="true" id="show-' . $slug . '" aria-controls="options-' . $slug . '" data-blocks-engine-capture-dialog-trigger="options-' . $slug . '"><div id="icon-' . $slug . '"><svg viewBox="0 0 10 10"><circle cx="5" cy="5" r="4"/></svg></div></button>';
            $panelAttributes = ' data-blocks-engine-captured-dialog="true" data-blocks-engine-resting="authored" data-blocks-engine-presentation="dropdown" data-blocks-engine-triggers="show-' . $slug . '"';
        }
        $share = '<div class="post-share-buttons"><div class="sharing" data-title="' . $title . '">'
            . $trigger . '<div class="share-buttons-container"><ul class="share-buttons" id="' . $panelId . '"' . $panelAttributes . '><li id="get-link-' . $slug . '">Get link</li><li>Email</li></ul></div></div></div>';
        $cards .= '<article><h2><a href="' . $href . '">' . $title . '</a></h2><div>' . $share . '<p>' . $body . '</p></div></article>';
        $files[ltrim($href, '/') . 'index.html'] = '<html><head><title>' . $title . '</title><meta property="og:type" content="article"><meta property="article:published_time" content="2026-05-02T12:00:00Z"><meta name="description" content="' . $body . '"></head><body><main><h1>' . $title . '</h1>' . $share . '<p>' . $body . '</p><p>Additional survey findings.</p><a rel="tag" href="/tag/field-notes/">Field Notes</a></main></body></html>';
    }
    $files['tag/field-notes/index.html'] = '<style>button,input{line-height:1.15}</style><main><h1>Field Notes</h1><section>' . $cards . '</section></main>';
    $result = (new ArtifactCompiler())->compile(array('class_namespace' => 'journal', 'entrypoint' => 'index.html', 'files' => $files));
    $plan = $result->toWordPressSitePlanView()['wordpress_site_plan'];
    $template = array_column($plan['templates'], 'canonical_block_markup', 'slug')['tag-field-notes'] ?? '';
    if ($mismatched) {
        if (str_contains($template, 'wp:query ') || !str_contains($template, 'blocksEngineDialog')) {
            throw new RuntimeException('A control box with an unrelated dialog must stay static.');
        }
        continue;
    }
    if ($controlBox) {
        $compiledPages = $result->toArray()['source_reports']['compiled_site']['pages'];
        $source = array_column($compiledPages, 'block_markup', 'source_path')['tag/field-notes/index.html'];
        if (!str_contains($source, 'blocksEngineControlBox') || !str_contains($source, 'blocksEngineDialog') || str_contains($source, '<button')) {
            throw new RuntimeException('The fixture must lower to a control-box trigger with an adopted dialog, not a button.');
        }
        if (!preg_match('~<summary aria-label="Share" style="line-height:1.15">[^<]*(?:(?!</summary>).)*<img\b~s', $template)) {
            throw new RuntimeException('The control-box disclosure must render its labelled artwork in the summary, with the line height of the site’s buttons.');
        }
        $document = new DOMDocument();
        @$document->loadHTML($template . '<details class="wp-block-details"><summary>Ordinary disclosure</summary></details>');
        $summary = (new DOMXPath($document))->query('//summary[@aria-label="Share"]')->item(0);
        $ordinary = (new DOMXPath($document))->query('//summary[not(@aria-label)]')->item(0);
        $bootstrap = array_column($plan['writes'], 'payload', 'target_path')['functions.php']['data'];
        // Check the delivered CSS in each context, using the emitted markup
        // so class pruning or publishing cannot silently break the rule.
        preg_match("~wp_add_inline_style\\( '[^']+', '([^']*\\.wp-block-query[^']*)'~", $bootstrap, $front);
        preg_match("~'block_editor_settings_all'.*?'css' => '([^']*)'[^\n]*'__unstableType' => 'theme'~s", $bootstrap, $editor);
        foreach (array('front end' => $front[1] ?? '', 'editor' => $editor[1] ?? '') as $context => $css) {
            foreach (array('' => 'list-style:none', '::-webkit-details-marker' => 'display:none') as $pseudo => $declaration) {
                preg_match_all('~([^{}]+)' . preg_quote($pseudo, '~') . '\\{' . $declaration . '\\}~', $css, $rules);
                $matches = static fn(DOMElement $element): bool => (bool) array_filter($rules[1], static fn(string $selector): bool => CssSelectorMatcher::matches($element, CssSelectorMatcher::parse(trim($selector)))['matches']);
                if (!$summary instanceof DOMElement || !$ordinary instanceof DOMElement || !$matches($summary) || $matches($ordinary)) {
                    throw new RuntimeException('The share disclosure alone must hide its native marker in the ' . $context . '.');
                }
            }
        }
    }
    if (!str_contains($template, 'wp:query ') || !str_contains($template, '"inherit":true') || !str_contains($template, '<!-- wp:details ') || !str_contains($template, 'Get link') || !str_contains($template, 'Email')
        || preg_match('/(?:options|show|icon|get-link)-(?:river|wood)|blocksEngine(?:Dialog|ControlBox)|<!-- wp:post-content/', $template)) {
        throw new RuntimeException('The query must keep its ID-free ' . $form . ' disclosure, not render the single post’s menu or body.');
    }
}
echo "listing-card-share-menu: passed\n";
