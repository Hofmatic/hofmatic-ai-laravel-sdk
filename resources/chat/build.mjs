import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
import { dirname, resolve } from 'node:path';
import { copyFileSync, mkdirSync } from 'node:fs';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '../..');
const deps = resolve(process.env.HOFMATIC_CHAT_BUILD_ROOT || here);
const { build } = createRequire(resolve(deps, 'package.json'))('esbuild');
await build({
    absWorkingDir: here, entryPoints: ['browser.tsx'], outfile: resolve(root, 'dist/chat.js'),
    nodePaths: [resolve(deps, 'node_modules')], bundle: true, minify: true,
    format: 'esm', jsx: 'automatic', legalComments: 'eof', target: 'es2022',
    define: { 'process.env.NODE_ENV': '"production"' },
});
if (process.env.HOFMATIC_CHAT_COMPONENT_DIR) {
    const target = resolve(process.env.HOFMATIC_CHAT_COMPONENT_DIR);
    mkdirSync(target, { recursive: true });
    copyFileSync(resolve(here, 'index.tsx'), resolve(target, 'index.tsx'));
}
