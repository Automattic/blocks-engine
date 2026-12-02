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
        // Preserve the extracted nowdoc verbatim; EditorScript binds the placeholder.
        files: ['resources/editor/copy-to-clipboard/index.js'],
        languageOptions: { globals: { __BLOCK_ATTRIBUTES__: 'readonly' } },
        rules: {
            'curly': 'off',
            'no-nested-ternary': 'off',
            'no-var': 'off',
            'object-shorthand': 'off',
        },
    },
];
