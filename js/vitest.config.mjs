import { fileURLToPath } from 'node:url';

// Flarum's build compiles JSX to Mithril's m(); flarum-tsconfig leaves it as `preserve`, so say so for the tests.
// Flarum's own modules aren't installed here: components under test get the stubs in test/stubs.
export default {
  esbuild: { jsx: 'transform', jsxFactory: 'm', jsxFragment: "'['" },
  oxc: { jsx: { runtime: 'classic', pragma: 'm', pragmaFrag: "'['" } },
  resolve: { alias: [{ find: /^flarum\/(.*)$/, replacement: fileURLToPath(new URL('./test/stubs/flarum/$1', import.meta.url)) }] },
};
