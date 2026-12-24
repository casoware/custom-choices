import { defineConfig, devices } from '@playwright/test';

export default defineConfig( {
	testDir: '.',
	testMatch: 'capture.ts',
	outputDir: '../../test-results/capture',
	workers: 1,
	reporter: 'line',
	timeout: 180_000,
	expect: { timeout: 15_000 },
	use: {
		...devices[ 'Desktop Chrome' ],
		viewport: { width: 1280, height: 900 },
		baseURL: 'http://shop.test',
		colorScheme: 'light',
		reducedMotion: 'reduce',
	},
} );
