<?php
declare(strict_types=1);

// Contract suite: shared setup ($assert, $compiler, assertion helpers) comes from the runner.
require __DIR__ . '/support/Runner.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$themeToggleSource = '<html class="dark"><body><button class="theme-toggle-btn" aria-label="Toggle theme"><svg class="lucide lucide-sun" data-lucide="sun" viewBox="0 0 24 24"><path d="M12 1v2"></path></svg><span class="theme-toggle-label">Light Mode</span></button></body></html>';
$themeToggleResult = (new HtmlTransformer())->transform($themeToggleSource, array('static_css' => '.dark .theme-toggle-btn{color:white}:root:not(.dark) .theme-toggle-btn{color:black}'))->toArray();
$themeToggleDefinition = $themeToggleResult['source_reports']['generated_blocks'][0] ?? array();
$assert(
    'custom/theme-toggle' === ($themeToggleResult['blocks'][0]['blockName'] ?? null)
        && str_contains((string) ($themeToggleResult['serialized_blocks'] ?? ''), 'theme-toggle-btn')
        && str_contains((string) ($themeToggleResult['serialized_blocks'] ?? ''), '<svg')
        && str_contains((string) ($themeToggleResult['serialized_blocks'] ?? ''), '<path d="M12 1v2"></path>')
        && str_contains((string) ($themeToggleResult['serialized_blocks'] ?? ''), 'lucide-moon')
        && 'file:./view.js' === ($themeToggleDefinition['block_json']['viewScriptModule'] ?? null)
        && array('@wordpress/interactivity') === ($themeToggleDefinition['script_dependencies']['view.js'] ?? null),
    'corroborated dark-root theme controls lower to an editable companion with preserved authored markup and an Interactivity API runtime asset'
);
$themeToggleWithoutLightState = (new HtmlTransformer())->transform($themeToggleSource, array('static_css' => '.dark .theme-toggle-btn{color:white}'))->toArray();
$assert(
    'custom/theme-toggle' !== ($themeToggleWithoutLightState['blocks'][0]['blockName'] ?? null),
    'theme-looking buttons without both root CSS states remain ordinary buttons'
);

// Companion-plugin payload producer (issue #491 slice 2): generated blocks are
// packaged into a payload whose shape matches the SSI #492 scaffold() consumer.
$companion = $compiler->compile(
    array(
        'site'  => array( 'name' => 'Acme Co', 'slug' => 'acme' ),
        'files' => array(
            'index.html'             => '<main><section class="hero"><h1>Hi</h1></section></main>',
            'blocks/hero/block.json' => json_encode(
                array(
                    'apiVersion'   => 3,
                    'name'         => 'acme/hero',
                    'title'        => 'Hero',
                    'category'     => 'design',
                    'render'       => 'file:./render.php',
                    'viewScript'   => 'file:./view.js',
                    'style'        => 'file:./style.css',
                    'editorScript' => 'file:./index.js',
                ),
                JSON_UNESCAPED_SLASHES
            ),
            'blocks/hero/render.php' => '<?php echo "<div>hero</div>";',
            'blocks/hero/view.js'    => 'console.log("hero island");',
            'blocks/hero/style.css'  => '.wp-block-acme-hero{padding:2rem}',
            'blocks/hero/index.js'   => 'import metadata from "./block.json";',
        ),
    )
)->toArray();
$companionPayload = $companion['source_reports']['companion_plugin_payload'] ?? null;
$assert(is_array($companionPayload), 'companion_plugin_payload is emitted when a generated block is present');
$assert('blocks-engine/wordpress-companion-plugin/v1' === ($companionPayload['schema'] ?? ''), 'companion payload stamps the producer-owned WordPress contract');
$assert('acme' === ($companionPayload['site_slug'] ?? ''), 'companion payload derives site_slug from the artifact');
$assert('Acme Co' === ($companionPayload['site_name'] ?? ''), 'companion payload derives site_name from the artifact');
$assert(array() === ($companionPayload['preserved_js'] ?? null), 'companion payload exposes an empty preserved_js slot');
$assert(1 === count($companionPayload['blocks'] ?? array()), 'companion payload carries one block');
$companionBlock = $companionPayload['blocks'][0] ?? array();
$assert('hero' === ($companionBlock['name'] ?? ''), 'companion block name is the local slug for SSI namespacing');
$assert('acme/hero' === ($companionBlock['block_json']['name'] ?? ''), 'companion block carries the decoded block.json');
$assert(!array_key_exists('render', $companionBlock) && !array_key_exists('render', $companionBlock['block_json']), 'companion blocks do not include artifact-authored renderers');
$assert(str_contains((string) ($companionBlock['view_js'] ?? ''), 'hero island'), 'companion block carries view JS content');
$assert(str_contains((string) ($companionBlock['assets']['style.css'] ?? ''), 'padding'), 'companion block carries non-render/view assets');
$assert(isset($companionBlock['assets']['index.js']), 'companion block carries editor script asset');
$assert(! isset($companionBlock['assets']['render.php']), 'render is not duplicated into the assets map');
$assert(! isset($companionBlock['assets']['view.js']), 'view JS is not duplicated into the assets map');
$assert(! isset($companionBlock['assets']['block.json']), 'block.json is not duplicated into the assets map');

$authoredControlsCompanion = $compiler->compile(
    array(
        'files' => array(
            'index.html' => '<link rel="stylesheet" href="controls.css"><main><select class="authored-select"><option>One</option></select><input class="authored-input" type="text"></main>',
            'controls.css' => '.authored-select{appearance:none;border:1px solid}.authored-input{border:1px solid;padding:1rem}',
        ),
    )
)->toArray();
$authoredControlsPayload = $authoredControlsCompanion['source_reports']['companion_plugin_payload'] ?? array();
$authoredControlBlocks = $authoredControlsPayload['blocks'] ?? array();
$assert(array( 'authored-select', 'authored-input' ) === array_column($authoredControlBlocks, 'name'), 'styled authored controls compile into companion entries using only their canonical short slugs');
$authoredSelectCompanion = $authoredControlBlocks[0] ?? array();
$authoredInputCompanion = $authoredControlBlocks[1] ?? array();
$assert('custom/authored-select' === ($authoredSelectCompanion['block_json']['name'] ?? null), 'authored-select companion metadata uses its canonical block name');
$assert(array( 'index.js' => array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-rich-text' ) ) === ($authoredSelectCompanion['script_dependencies'] ?? null), 'authored-select companion dependency metadata survives payload compilation');
preg_match_all("/registerBlockType\\(\\s*'([^']+)'/", (string) ($authoredSelectCompanion['assets']['index.js'] ?? ''), $authoredSelectRegistrations);
$assert(array( 'custom/authored-select' ) === ($authoredSelectRegistrations[1] ?? array()), 'authored-select companion editor script registers only its canonical block name');
$assert('custom/authored-input' === ($authoredInputCompanion['block_json']['name'] ?? null), 'authored-input companion metadata uses its canonical block name');
$assert(array( 'index.js' => array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-data', 'wp-element', 'wp-rich-text' ) ) === ($authoredInputCompanion['script_dependencies'] ?? null), 'authored-input companion dependency metadata survives payload compilation');
preg_match_all("/registerBlockType\\(\\s*'([^']+)'/", (string) ($authoredInputCompanion['assets']['index.js'] ?? ''), $authoredInputRegistrations);
$assert(array( 'custom/authored-input' ) === ($authoredInputRegistrations[1] ?? array()), 'authored-input companion editor script registers only its canonical block name');

$scriptCompanion = $compiler->compile(
    array(
        'site' => array( 'name' => 'Runtime Site', 'slug' => 'runtime-site' ),
        'files' => array(
            'index.html' => '<main><p class="status">Ready</p></main><script>document.querySelector(".status").dataset.ready="true";</script>',
        ),
    )
)->toArray();
$scriptPayload = $scriptCompanion['source_reports']['companion_plugin_payload'] ?? array();
$assert(array() === ($scriptPayload['blocks'] ?? array()), 'script-only companion payload does not invent a custom block');
$scriptOnlyPlan = $scriptCompanion['source_reports']['wordpress_site_plan'] ?? array();
$scriptOnlyThemeScripts = array_merge(...array_map(static fn (array $page): array => $page['document_metadata']['scripts'] ?? array(), $scriptOnlyPlan['pages'] ?? array()));
$assert(array() === ($scriptPayload['preserved_js'] ?? array()) && 1 === count($scriptOnlyThemeScripts), 'theme-declared inline script stays once in the theme and is not duplicated in the companion payload');

$rootedScriptCompanion = $compiler->compile(
    array(
        'site' => array( 'name' => 'Rooted Runtime Site', 'slug' => 'rooted-runtime-site' ),
        'root' => 'website',
        'entrypoint' => 'website/index.html',
        'files' => array(
            array( 'path' => 'website/index.html', 'content' => '<main><canvas id="canvas"></canvas></main><script src="/script.js"></script><script src="/.netlify/scripts/rum.js"></script>' ),
            array( 'path' => 'website/script.js', 'content' => 'const canvas = document.getElementById("canvas"); canvas.getContext("2d"); let totalAmplitude = 0; // Scale particles based on amplitude.' ),
            array( 'path' => 'website/.netlify/scripts/rum.js', 'content' => 'window.netlifyRum=true;' ),
        ),
    )
)->toArray();
$rootedScriptPayload = $rootedScriptCompanion['source_reports']['companion_plugin_payload'] ?? array();
$rootedPreservedJs = $rootedScriptPayload['preserved_js'] ?? array();
$assert(array() === $rootedPreservedJs, 'theme-declared root-relative first-party script is not duplicated in the companion payload');
$rootedPlan = $rootedScriptCompanion['source_reports']['wordpress_site_plan'] ?? array();
$rootedPageMarkup = (string) ($rootedPlan['pages'][0]['canonical_block_markup'] ?? '');
$assert(str_contains($rootedPageMarkup, '<canvas id="canvas"></canvas>'), 'root-relative first-party canvas runtime preserves its script-addressable markup');
$rootedPlanWriteSources = array_column($rootedPlan['writes'] ?? array(), 'source_path');
$assert(in_array('website/script.js', $rootedPlanWriteSources, true), 'theme-owned root-relative first-party script remains in the theme plan');
$assert(!in_array('website/.netlify/scripts/rum.js', $rootedPlanWriteSources, true), 'dropped telemetry script is not written into the theme plan');
$rootedPlanScripts = array_merge(...array_map(static fn(array $page): array => $page['document_metadata']['scripts'] ?? array(), $rootedPlan['pages'] ?? array()));
$assert(1 === count($rootedPlanScripts) && isset($rootedPlanScripts[0]['asset_reference']), 'theme loading retains the first-party declaration and removes dropped telemetry');

$companionNoSite = $compiler->compile(
    array(
        'files' => array(
            'index.html'             => '<main><p>Card</p></main>',
            'blocks/card/block.json' => json_encode(array( 'apiVersion' => 3, 'name' => 'x/card', 'render' => 'file:./render.php' )),
            'blocks/card/render.php' => '<?php echo "card";',
        ),
    )
)->toArray();
$companionNoSitePayload = $companionNoSite['source_reports']['companion_plugin_payload'] ?? null;
$assert(is_array($companionNoSitePayload), 'companion payload is emitted even without site identity');
$assert(! isset($companionNoSitePayload['site_slug']), 'companion payload omits site_slug when the artifact carries none (SSI fills it)');

$companionAbsent = $compiler->compile(
    array( 'files' => array( 'index.html' => '<main><h1>Plain</h1><p>No blocks</p></main>' ) )
)->toArray();
$assert(! array_key_exists('companion_plugin_payload', $companionAbsent['source_reports']), 'companion_plugin_payload is absent when no generated blocks exist');

$descriptionListArtifact = ( new ArtifactCompiler() )->compile(array(
    'site' => array( 'slug' => 'description-lists' ),
    'files' => array(
        'index.html' => '<main><dl><dt>Home</dt><dd>Primary</dd></dl></main>',
        'contact.html' => '<main><dl><dt>Office</dt><dd>North Hall</dd></dl></main>',
        'about.html' => '<main><dl><dt>Office</dt><dd>North Hall</dd></dl></main>',
    ),
))->toArray();
$descriptionListPayload = $descriptionListArtifact['source_reports']['companion_plugin_payload'] ?? array();
$descriptionListBlocks = $descriptionListPayload['blocks'] ?? array();
$assert(1 === count($descriptionListBlocks), 'multi-page description lists project one deduplicated companion definition');
$assert('ssi-description-lists/description-list' === ($descriptionListBlocks[0]['block_json']['name'] ?? null), 'companion payload projects the generated description-list block metadata under the site-derived namespace');
$assert(str_contains((string) ($descriptionListBlocks[0]['assets']['index.js'] ?? ''), 'registerBlockType'), 'companion payload projects the installable editor asset');
$assert(array( 'index.js' => array( 'wp-blocks', 'wp-block-editor', 'wp-element' ) ) === ($descriptionListBlocks[0]['script_dependencies'] ?? null), 'description-list companion dependency metadata survives payload compilation');
$assert('semantic-description-list' === ($descriptionListArtifact['source_reports']['gutenberg_gaps'][0]['id'] ?? null), 'multi-page artifacts aggregate the Gutenberg gap once');
$assert('https://github.com/WordPress/gutenberg/pull/20760' === ($descriptionListArtifact['source_reports']['gutenberg_gaps'][0]['references'][1] ?? null), 'gap diagnostic records the stalled Gutenberg implementation context');

$accessibleLink = ( new HtmlTransformer() )->transform(
    '<main><a class="button whatsapp-link" href="https://wa.me/15551234567" target="_blank" rel="noreferrer" role="button" data-cta data-kind="primary-action" aria-describedby="contact-help" aria-label="Contactar por WhatsApp"><svg aria-hidden="true"><path d="M0 0h1v1z"></path></svg><span>Crème 東京</span></a></main>'
)->toArray();
$accessibleLinkBlock = $accessibleLink['blocks'][0] ?? array();
$accessibleLinkAttrs = $accessibleLinkBlock['attrs'] ?? array();
$accessibleLinkDefinition = $accessibleLink['source_reports']['generated_blocks'][0] ?? array();
$accessibleLinkMarkup = (string) ($accessibleLink['serialized_blocks'] ?? '');
$assert(
    'custom/accessible-link' === ($accessibleLinkBlock['blockName'] ?? '')
    && 'https://wa.me/15551234567' === ($accessibleLinkAttrs['href'] ?? '')
    && 'Contactar por WhatsApp' === ($accessibleLinkAttrs['accessibleLabel'] ?? '')
    && str_starts_with((string) ($accessibleLinkAttrs['content'] ?? ''), '<img')
    && str_contains((string) ($accessibleLinkAttrs['content'] ?? ''), '<span>Crème 東京</span>')
    && 'button' === ($accessibleLinkAttrs['sourceAttributes']['role'] ?? '')
    && '' === ($accessibleLinkAttrs['sourceAttributes']['data-cta'] ?? null)
    && 'primary-action' === ($accessibleLinkAttrs['sourceAttributes']['data-kind'] ?? '')
    && 'contact-help' === ($accessibleLinkAttrs['sourceAttributes']['aria-describedby'] ?? '')
    && str_contains((string) ($accessibleLinkBlock['innerHTML'] ?? ''), 'data-cta=""')
    && 'noreferrer' === ($accessibleLinkAttrs['rel'] ?? '')
    && ! str_contains($accessibleLinkMarkup, '<!-- wp:html')
    && array() === ($accessibleLink['fallbacks'] ?? array())
    && 'custom/accessible-link' === ($accessibleLinkDefinition['block_json']['name'] ?? ''),
    'A stylable link with a distinct accessible name becomes an editable typed companion with separate URL, accessible label, visible content, and materialized icon content instead of an HTML fallback.'
);

fwrite(STDOUT, "companion-blocks contract passed.\n");
