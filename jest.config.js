/**
 * Jest configuration (ADR-0001). @wordpress/scripts 38 defaults to Vitest; this project
 * keeps Jest via `wp-scripts test-unit-jest` and the upstream "tested legacy combination".
 * Discovery is limited to the admin test folder so PHP fixtures and vendor code are never
 * scanned.
 *
 * DataViews (ADR-0022) and the libraries it bundles ship ES modules, so Jest transforms
 * them too; jsdom lacks `ResizeObserver`, which `admin/tests/setup.ts` stubs.
 */
const ESM_PACKAGES = [
	'@wordpress',
	'@base-ui',
	'@ariakit',
	'@daypicker',
	'react-day-picker',
	'date-fns',
	'@date-fns',
	'colorjs\\.io',
	'change-case',
	'framer-motion',
	'motion-dom',
	'motion-utils',
	'uuid',
];

module.exports = {
	preset: '@wordpress/jest-preset-default',
	transform: {
		'\\.[jt]sx?$': [
			'babel-jest',
			{ presets: [ '@wordpress/babel-preset-default' ] },
		],
	},
	transformIgnorePatterns: [
		`/node_modules/(?!(${ ESM_PACKAGES.join( '|' ) })/)`,
	],
	moduleNameMapper: {
		'\\.css$': '<rootDir>/admin/tests/style-stub.js',
	},
	setupFiles: [ '<rootDir>/admin/tests/setup.ts' ],
	roots: [ '<rootDir>/admin' ],
	testMatch: [ '<rootDir>/admin/tests/**/*.test.[jt]s?(x)' ],
};
