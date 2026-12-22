/** @type {import('tailwindcss').Config} */
module.exports = {
	content: [ './admin-ui/**/*.{js,jsx}' ],
	// Scope all utilities to .bilimd-ui so WP admin table elements are never affected.
	important: '.bilimd-ui',
	theme: {
		extend: {
			colors: {
				'wp-blue': '#3858e9',
				'wp-blue-hover': '#2d47c4',
			},
		},
	},
	plugins: [],
	// Preflight off: WP admin has its own base styles.
	corePlugins: {
		preflight: false,
	},
};
