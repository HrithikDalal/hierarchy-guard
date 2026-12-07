/**
 * Vitest, run by wp-scripts test-unit-js: the scripts under src/ are JSX in
 * .js files, as wp-scripts builds them, so tests can render the components.
 */
export default {
	oxc: {
		include: /src\/.*\.js$/,
		exclude: [],
		lang: 'jsx',
		jsx: { runtime: 'automatic' },
	},
};
