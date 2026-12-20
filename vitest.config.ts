import { defineConfig } from 'vitest/config'
import vue from '@vitejs/plugin-vue'
import path from 'node:path'

export default defineConfig({
	plugins: [vue()],
	test: {
		globals: true,
		environment: 'happy-dom',
		// happy-dom 21 makes iframe page loading opt-in, which leaves
		// iframes without a contentWindow; the editor-frame tests need one.
		environmentOptions: {
			happyDOM: { settings: { enableIframePageLoading: true } },
		},
		// @nextcloud/files@3 (aliased as -legacy) imports a named export from
		// the CJS-only `cancelable-promise`; let Vite transform it instead of
		// loading it as native ESM.
		server: { deps: { inline: ['@nextcloud/files-legacy'] } },
		include: ['tests/js/**/*.test.ts', 'src/**/*.test.ts'],
		coverage: {
			provider: 'v8',
			reporter: ['text', 'lcov'],
			reportsDirectory: 'coverage/js',
			include: [
				'src/editor/editor-frame.ts',
				'js/embedding/EmbeddingClient.js',
				'src/elpx/elpx-loader.ts',
				'src/viewer/ElpxViewer.vue',
				'src/files/files-api.ts',
				'src/files/mime.ts',
			],
			thresholds: {
				lines: 90,
				functions: 90,
				branches: 90,
				statements: 90,
			},
		},
	},
	resolve: {
		alias: {
			'@': path.resolve(__dirname, 'src'),
		},
	},
})
