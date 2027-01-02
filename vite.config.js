import { defineConfig } from 'vite';
import tailwindcss from '@tailwindcss/vite';
import laravel from 'laravel-vite-plugin';
import { existsSync, globSync, readFileSync } from 'node:fs';
import { resolve } from 'node:path';

function isPluginEnabled(pluginName) {
    const manifestPath = resolve('plugins', pluginName, 'plugin.json');
    if (!existsSync(manifestPath)) {
        return false;
    }

    try {
        const plugin = JSON.parse(readFileSync(manifestPath, 'utf8'));
        return plugin?.meta?.status === 'enabled';
    } catch {
        return false;
    }
}

function getEnabledPluginAssets() {
    const files = [
        ...globSync('plugins/*/resources/css/**/*.css'),
        ...globSync('plugins/*/resources/js/**/*.js'),
    ];

    return files.filter((file) => {
        const normalized = file.replaceAll('\\', '/');
        const pluginName = normalized.split('/')[1];
        return isPluginEnabled(pluginName);
    });
}

export default defineConfig({
    build: {
        chunkSizeWarningLimit: 1000,
    },
    plugins: [
        laravel({
            input: [
                ...globSync('resources/css/**/*.css'),
                ...globSync('resources/js/**/*.js'),
                ...getEnabledPluginAssets(),
            ],
            refresh: true,
        }),
        tailwindcss(),
    ],
});
