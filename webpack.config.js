const path = require( 'path' );
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const WooCommerceDependencyExtractionPlugin = require( '@woocommerce/dependency-extraction-webpack-plugin' );

module.exports = {
	...defaultConfig,
	entry: {
		configurator: './assets/src/configurator/index.ts',
		editor: './assets/src/editor/index.tsx',
		cart: './assets/src/cart/index.ts',
		'cart-classic': './assets/src/cart-classic/index.ts',
		'mini-cart': './assets/src/mini-cart/index.ts',
		'block/index': './assets/src/block/index.ts',
		'product-panel': './assets/src/product-panel/index.ts',
		import: './assets/src/import/index.ts',
		refund: './assets/src/refund/index.ts',
		'pick-list': './assets/src/pick-list/index.ts',
	},
	output: {
		...defaultConfig.output,
		path: path.resolve( __dirname, 'build' ),
	},
	plugins: [
		...defaultConfig.plugins.filter(
			( plugin ) =>
				plugin.constructor.name !== 'DependencyExtractionWebpackPlugin'
		),
		new WooCommerceDependencyExtractionPlugin(),
	],
};
