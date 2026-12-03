export default [
    { ignores: ['**/vendor/**', '**/node_modules/**', '**/var/**'] },
    {
        files: ['**/*.js', '**/*.mjs'],
        languageOptions: { ecmaVersion: 'latest', sourceType: 'module' },
        rules: {
            'constructor-super': 'error',
            'no-dupe-args': 'error',
            'no-dupe-class-members': 'error',
            'no-duplicate-case': 'error',
            'no-func-assign': 'error',
            'no-import-assign': 'error',
            'no-unreachable': 'error',
            'valid-typeof': 'error',
        },
    },
    {
        // PHP binds placeholders and injects helper definitions before the
        // editor runs these scripts.
        files: ['resources/editor/**/*.js'],
        languageOptions: {
            sourceType: 'script',
            globals: {
                wp: 'readonly',
                __BLOCK_ATTRIBUTES__: 'readonly',
                __BOOLEAN_ATTRIBUTES__: 'readonly',
                __CONTROL_HELPERS__: 'readonly',
                __GEOMETRY_VALUE_PATTERN__: 'readonly',
                __HOST_ATTRIBUTES__: 'readonly',
                __INDICATOR_POLICY__: 'readonly',
                __INNER_BLOCKS_CARRIER_CLASS__: 'readonly',
                __LABEL_TAGS__: 'readonly',
                __ROLE__: 'readonly',
                __ROOT_GEOMETRY_PROPERTIES__: 'readonly',
                __SLIDESHOW_CONTROLS_STYLE__: 'readonly',
                __STATIC_POLICY__: 'readonly',
                __STORE__: 'readonly',
                __VIEWPORT_ENTRANCE__: 'readonly',
                controlState: 'readonly',
                dataMarkup: 'readonly',
                initialChecked: 'readonly',
                initialValue: 'readonly',
                rawHtmlRoot: 'readonly',
                safeData: 'readonly',
            },
        },
        rules: {
            'curly': 'off',
            'no-nested-ternary': 'off',
            'no-var': 'off',
            'object-shorthand': 'off',
        },
    },
    {
        files: ['resources/editor/*/index.js'],
        languageOptions: { globals: { escapeAttribute: 'readonly', styleObject: 'readonly' } },
    },
    {
        // Included functions are used by the composed scripts, not the snippets.
        files: ['resources/editor/shared/*.js'],
        rules: { 'no-unused-vars': 'off' },
    },
    {
        files: ['resources/editor/{accessible-link,authored-native-form}/index.js'],
        languageOptions: { globals: { safeEditorUrl: 'readonly' } },
    },
    {
        files: ['resources/editor/{copy-to-clipboard,theme-toggle}/index.js'],
        languageOptions: { globals: { safeIcon: 'readonly' } },
    },
    {
        // The injected passive-icon helper reads this option.
        files: ['resources/editor/copy-to-clipboard/index.js'],
        rules: { 'no-unused-vars': ['error', { varsIgnorePattern: '^allowImageIcon$' }] },
    },
    {
        files: ['resources/editor/shared/passive-icon.js'],
        languageOptions: {
            globals: {
                __PASSIVE_ICON_POLICY__: 'readonly',
                allowImageIcon: 'readonly',
                DOMParser: 'readonly',
                safeEditorUrl: 'readonly',
            },
        },
    },
    {
        // Legacy edit callbacks are passed directly to registerBlockType.
        files: ['resources/editor/{accessible-link,author-layout,captured-dialog,description-list,layout-shell,linked-responsive-content}/index.js'],
        rules: { 'react-hooks/rules-of-hooks': 'off' },
    },
    {
        files: ['resources/editor/{author-layout,authored-carousel,theme-toggle}/index.js'],
        rules: { 'no-shadow': 'off' },
    },
    {
        files: ['resources/editor/{authored-input,authored-select,authored-textarea}/index.js'],
        rules: { 'no-unused-expressions': 'off' },
    },
    {
        files: ['resources/editor/authored-input/index.js'],
        rules: { 'no-redeclare': 'off' },
    },
    {
        files: ['resources/editor/authored-carousel/index.js'],
        rules: { '@wordpress/no-unused-vars-before-return': 'off' },
    },
    {
        files: ['resources/editor/{collection-filter,theme-toggle}/index.js'],
        rules: { 'no-unused-vars': 'off' },
    },
    {
        files: ['resources/editor/collection-filter/index.js'],
        rules: { 'dot-notation': 'off' },
    },
];
