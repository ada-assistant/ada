import tseslint from 'typescript-eslint'

export default tseslint.config(
  { ignores: ['node_modules', 'playwright-report', 'test-results', 'shots', '.auth'] },
  ...tseslint.configs.recommended,
)
