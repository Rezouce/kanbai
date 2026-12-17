import { builtinModules } from 'node:module';
import js from '@eslint/js';
import prettier from 'eslint-config-prettier';
import { defineConfig, globalIgnores } from 'eslint/config';
import vue from 'eslint-plugin-vue';
import globals from 'globals';
import tseslint from 'typescript-eslint';

export default defineConfig(
  globalIgnores(['**/dist/', '**/coverage/', '**/test-results/', '**/playwright-report/']),
  js.configs.recommended,
  tseslint.configs.recommendedTypeChecked,
  vue.configs['flat/recommended'],
  {
    languageOptions: {
      parserOptions: {
        projectService: true,
        tsconfigRootDir: import.meta.dirname,
        extraFileExtensions: ['.vue'],
      },
    },
  },
  {
    files: ['**/*.vue'],
    languageOptions: {
      parserOptions: { parser: tseslint.parser },
    },
  },
  {
    rules: {
      // An assertion tells the compiler what to believe: external data goes through zod, the rest
      // through a type guard or a typed value.
      '@typescript-eslint/no-unsafe-type-assertion': 'error',
      'no-restricted-syntax': [
        'error',
        {
          selector:
            ':matches(TSAsExpression, TSTypeAssertion) > :matches(TSAsExpression, TSTypeAssertion).expression[typeAnnotation.type="TSUnknownKeyword"]',
          message:
            '`x as unknown as T` silences the type checker. Parse the value, or build a typed one.',
        },
      ],
    },
  },
  {
    // Tests written before the rule, which still read JSON bodies with `as`. Drop a package from
    // this list once its tests parse what they read.
    files: [
      'packages/{cli,core,forges,poker-server,server,web}/**/*.test.ts',
      'packages/{core,forges,server}/test/**',
      'packages/web/src/testing/**',
    ],
    rules: { '@typescript-eslint/no-unsafe-type-assertion': 'off' },
  },
  {
    // One map holds the kept state of every key: its type is the caller's, and only the caller
    // knows it.
    files: ['packages/web/src/composables/useKeptState.ts'],
    rules: { '@typescript-eslint/no-unsafe-type-assertion': 'off' },
  },
  {
    files: ['packages/web/src/**'],
    languageOptions: { globals: globals.browser },
    rules: {
      // The web app runs in the browser and depends only on the server's types (for `hc`). Node
      // types are loaded by its tsconfig, because the server sources it type-checks use them.
      'no-restricted-imports': 'off',
      '@typescript-eslint/no-restricted-imports': [
        'error',
        {
          // `paths` match the whole import name. Gitignore-style `patterns` would also match any
          // folder of the same name (`./components/console/Panel.vue`), so they are regexes here.
          paths: [
            {
              name: '@kanbai/server',
              message: 'Import only types from @kanbai/server (import type { AppType }).',
              allowTypeImports: true,
            },
            ...['@kanbai/core', '@kanbai/forges', 'kanbai'].map((name) => ({
              name,
              message: 'The web app depends only on @kanbai/server types.',
            })),
            // Bare names too (`path`, `fs/promises`): the Node types declare them.
            ...builtinModules.map((name) => ({
              name,
              message: 'The web app runs in the browser.',
            })),
          ],
          patterns: [
            {
              regex: '^@kanbai/(core|forges|server)/',
              message: 'The web app depends only on @kanbai/server types, from its entry point.',
            },
            { regex: '^node:', message: 'The web app runs in the browser.' },
          ],
        },
      ],
      'no-restricted-globals': [
        'error',
        ...['process', 'Buffer', 'global', '__dirname', '__filename', 'require'].map((name) => ({
          name,
          message: 'The web app runs in the browser.',
        })),
      ],
    },
  },
  {
    files: ['packages/poker-web/src/**', 'packages/markdown/src/**'],
    languageOptions: { globals: globals.browser },
  },
  {
    files: ['packages/poker-web/src/**'],
    rules: {
      // The room's web app bundles `@kanbai/poker-server/protocol` only, and takes the server's
      // app type for `hc`. Node types are loaded for the server sources that type comes from.
      'no-restricted-imports': 'off',
      '@typescript-eslint/no-restricted-imports': [
        'error',
        {
          paths: [
            {
              name: '@kanbai/poker-server',
              message:
                'Import only types from @kanbai/poker-server (import type { PokerAppType }).',
              allowTypeImports: true,
            },
            ...['@kanbai/core', '@kanbai/forges', '@kanbai/server', 'kanbai'].map((name) => ({
              name,
              message: 'The poker web app reaches KanbAI through the poker server only.',
            })),
            ...builtinModules.map((name) => ({
              name,
              message: 'The poker web app runs in the browser.',
            })),
          ],
          patterns: [
            {
              regex: '^@kanbai/poker-server/(?!protocol$)',
              message: 'The poker web app imports @kanbai/poker-server/protocol only.',
            },
            {
              regex: '^@kanbai/(core|forges|server)/',
              message: 'The poker web app reaches KanbAI through the poker server only.',
            },
            { regex: '^node:', message: 'The poker web app runs in the browser.' },
          ],
        },
      ],
      'no-restricted-globals': [
        'error',
        ...['process', 'Buffer', 'global', '__dirname', '__filename', 'require'].map((name) => ({
          name,
          message: 'The poker web app runs in the browser.',
        })),
      ],
    },
  },
  {
    files: ['**/*.{js,ts}'],
    ignores: ['packages/web/src/**', 'packages/poker-web/src/**', 'packages/markdown/src/**'],
    languageOptions: { globals: globals.node },
  },
  {
    files: ['**/*.js'],
    extends: [tseslint.configs.disableTypeChecked],
  },
  prettier,
);
