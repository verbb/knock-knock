import { resolve } from 'node:path';

import { defineConfig } from 'vite';

const assets = resolve(import.meta.dirname, 'src/web/assets');

// Two separate bundles: the website-facing prompt stylesheet, which must stay free of control panel code, and
// the control panel bundle with Plugin Kit.
const builds = {
    frontend: () => {
        const root = resolve(assets, 'frontend');

        return {
            root,
            input: resolve(root, 'src/knock-knock.css'),
            build: {
                outDir: resolve(root, 'dist'),
                emptyOutDir: true,
                assetsDir: '',
                cssMinify: 'esbuild',
                cssTarget: ['chrome61', 'safari10'],
                rolldownOptions: {
                    output: {
                        assetFileNames: '[name][extname]',
                    },
                },
            },
        };
    },
    cp: () => ({
        root: resolve(assets, 'cp'),
        base: '',
        resolve: {
            // One copy of Lit and one custom-element registry for Plugin Kit's components.
            dedupe: ['lit', 'lit-element', 'lit-html', '@lit/reactive-element', '@verbb/plugin-kit-web', '@verbb/plugin-kit-core', '@verbb/plugin-kit-icons'],
        },
        build: {
            outDir: resolve(assets, 'cp/dist'),
            emptyOutDir: true,
            sourcemap: true,
            cssCodeSplit: false,
            rolldownOptions: {
                input: resolve(assets, 'cp/src/js/cp.ts'),
                output: {
                    entryFileNames: 'js/cp.js',
                    assetFileNames: (assetInfo) => assetInfo.names?.some((name) => name.endsWith('.css')) ? 'css/cp.css' : 'assets/[name][extname]',
                },
            },
        },
    }),
};

export default defineConfig(({ mode }) => {
    const build = builds[mode];

    if (!build) {
        throw new Error(`Unknown asset build mode: ${mode}`);
    }

    return build();
});
