/**
 * Jest config (legacy WordPress defaults, see node_modules/@wordpress/scripts/docs/vitest-migration.md).
 */
const preset = require( '@wordpress/jest-preset-default/jest-preset' );

module.exports = {
	preset: '@wordpress/jest-preset-default',
	setupFilesAfterEnv: [
		...preset.setupFilesAfterEnv,
		'@testing-library/jest-dom',
	],
	roots: [ '<rootDir>/wp-zero-audit/src' ],
	transform: {
		'\\.[jt]sx?$': [
			'babel-jest',
			{ presets: [ '@wordpress/babel-preset-default' ] },
		],
	},
};
