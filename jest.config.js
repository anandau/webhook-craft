/**
 * Jest configuration (ADR-0001). @wordpress/scripts 38 defaults to Vitest; this project
 * keeps Jest via `wp-scripts test-unit-jest` and the upstream "tested legacy combination".
 * Discovery is limited to the admin test folder so PHP fixtures and vendor code are never
 * scanned.
 */
module.exports = {
	preset: '@wordpress/jest-preset-default',
	transform: {
		'\\.[jt]sx?$': [
			'babel-jest',
			{ presets: [ '@wordpress/babel-preset-default' ] },
		],
	},
	roots: [ '<rootDir>/admin' ],
	testMatch: [ '<rootDir>/admin/tests/**/*.test.[jt]s?(x)' ],
};
