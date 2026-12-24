import { defineConfig, devices } from '@playwright/test';

// Runs in the "browser" container of a test store: bin/test-env up, then npm run e2e.
export default defineConfig( {
	testDir: 'tests/e2e',
	// Two stores can run the suite at the same time.
	outputDir: `test-results/playwright-${ process.env.CWCHOICE_SLOT }`,
	// The tests share one store, which every test restores before it starts.
	workers: 1,
	fullyParallel: false,
	forbidOnly: !! process.env.CI,
	retries: 0,
	reporter: 'list',
	timeout: 60_000,
	expect: { timeout: 15_000 },
	use: {
		...devices[ 'Desktop Chrome' ],
		baseURL: 'http://shop.test',
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
	},
} );
