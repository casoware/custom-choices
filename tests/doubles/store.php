<?php
/**
 * What makes the store a test store: captured mail, watched outgoing requests, a clock that can be
 * held, and a control route for tests that run outside PHP. WordPress loads this folder as must-use plugins.
 *
 * Doubles are switched by the options "cwchoice_test_<name>". Without the option a double does nothing.
 *
 * | Option       | Values                                 | Effect                                                    |
 * |--------------|----------------------------------------|-----------------------------------------------------------|
 * | gateway      | paid, declined_once, lost_response     | Payment method "cwchoice_test" (gateway.php)              |
 * | refund       | declined, unsupported, lost_response   | That payment method does not return money, or does and fails afterwards (gateway.php) |
 * | refund_race  | 1                                      | A refund waits for a second one (refund.php)              |
 * | carrier      | 1                                      | Shipping method that quotes by weight and value (carrier.php) |
 * | price_owner  | 1                                      | Charges the options in "_product_addons" (price-owner.php) |
 * | listener     | throws                                 | Recorded-group listener that fails (recorded-group.php)   |
 * | consumer     | 1                                      | Recorded-group consumer that deduplicates (recorded-group.php) |
 * | fail_add     | product or variation ID                | Adding that product to a cart fails (interruption.php)    |
 * | kill_on      | hook name                              | The web process dies when the hook runs (interruption.php) |
 * | kill_before  | text of a statement                    | The web process dies before it is sent (interruption.php) |
 * | drop_before  | text of a statement                    | The database connection ends before it is sent (interruption.php) |
 * | pause_on     | hook name                              | The first web request waits there (interruption.php)      |
 * | pause_before | text of a statement                    | The first web request waits before it (interruption.php)  |
 * | clock        | Unix time                              | Holds the clock of the plugin                             |
 * | meet         | number of checkouts                    | They wait for each other before holding stock (checkout.php) |
 * | no_hold      | 1                                      | No checkout holds stock (checkout.php)                    |
 * | statements   | 1                                      | Log channel "statements": one entry per web request with the number of its database statements and those on the tables of the plugin |
 */

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Doubles;

use Automattic\WooCommerce\Enums\OrderStatus;
use Casoware\CustomChoices\Clock;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\StoreCatalog;
use DateTimeImmutable;
use WC_Coupon;
use WC_Order;
use WC_Order_Item;
use WC_Order_Item_Product;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Lines that tests read back. They are files, so they survive a rolled back transaction and a killed process.
 */
final class Log {
	public const FOLDER = WP_CONTENT_DIR . '/cwchoice-test';

	/**
	 * @param array<string, mixed> $entry
	 */
	public static function add( string $channel, array $entry ): void {
		file_put_contents( self::FOLDER . "/$channel.jsonl", wp_json_encode( $entry ) . "\n", FILE_APPEND | LOCK_EX );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public static function read( string $channel ): array {
		$file = self::FOLDER . '/' . sanitize_key( $channel ) . '.jsonl';

		return is_file( $file ) ? array_map( static fn( string $line ): array => json_decode( $line, true, 512, JSON_THROW_ON_ERROR ), (array) file( $file, FILE_IGNORE_NEW_LINES ) ) : array();
	}

	public static function clear(): void {
		array_map( unlink( ... ), (array) glob( self::FOLDER . '/*.jsonl' ) );
		array_map( unlink( ... ), (array) glob( self::FOLDER . '/*.log' ) );
	}

	/**
	 * What the plugin must never cause: requests to other systems, and PHP errors in its own files.
	 *
	 * @return list<string>
	 */
	public static function violations(): array {
		$found = array_map( static fn( array $request ): string => "Outgoing request: {$request['url']}", self::read( 'outgoing' ) );
		$log   = self::FOLDER . '/debug.log';

		foreach ( is_file( $log ) ? (array) file( $log, FILE_IGNORE_NEW_LINES ) : array() as $line ) {
			if ( str_contains( (string) $line, '/casoware-custom-choices/src/' ) || str_contains( (string) $line, 'Casoware\\CustomChoices' ) ) {
				$found[] = "PHP error: $line";
			}
		}

		return $found;
	}
}

function option( string $name ): string {
	return (string) get_option( "cwchoice_test_$name", '' );
}

// Every web request may change the store. The next test class that expects a fresh one resets it first.
if ( 'cli' !== PHP_SAPI ) {
	touch( Log::FOLDER . '/dirty' );
}

add_filter(
	'pre_wp_mail',
	static function ( mixed $sent, array $mail ): bool {
		Log::add( 'mail', array_intersect_key( $mail, array_flip( array( 'to', 'subject', 'message' ) ) ) );
		return true;
	},
	10,
	2
);

// WordPress blocks the request itself. Only those that the plugin starts are a defect; its updater may ask GitHub.
add_filter(
	'pre_http_request',
	static function ( mixed $response, array $arguments, string $url ): mixed {
		if ( wp_parse_url( $url, PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
			foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions
				$file = $frame['file'] ?? '';

				if ( str_contains( $file, '/casoware-custom-choices/' ) && ! str_contains( $file, '/tests/' ) && ! str_contains( $file, '/vendor/' ) && ! str_contains( $file, '/src/Updater/' ) ) {
					Log::add( 'outgoing', array( 'url' => $url ) );
					break;
				}
			}
		}

		return $response;
	},
	10,
	3
);

// WooCommerce celebrates the first paid order with a dialog over its screen.
add_filter( 'wc_order_milestone_egg_enabled', '__return_false' );

if ( 'cli' !== PHP_SAPI && '' !== option( 'statements' ) ) {
	$statements = array(
		'all' => 0,
		'own' => array(),
	);

	add_filter(
		'query',
		static function ( string $query ) use ( &$statements ): string {
			++$statements['all'];

			if ( str_contains( $query, 'cwchoice_' ) && ! str_contains( $query, 'cwchoice_test' ) ) {
				$statements['own'][] = $query;
			}

			return $query;
		}
	);
	add_action(
		'shutdown',
		static function () use ( &$statements ): void {
			Log::add( 'statements', array( 'page' => sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ) ) + $statements );
		},
		PHP_INT_MAX
	);
}

// Queued actions run when a test asks for it, never in the background of a page.
add_filter( 'action_scheduler_allow_async_request_runner', '__return_false' );

// The runner counts its time from the start of the process, and a whole suite runs in one. After a quarter of the limit
// it would stop with the first action, because it expects the next ones to take as long as everything before.
add_filter( 'action_scheduler_maximum_execution_time_likely_to_be_exceeded', '__return_false' );
add_filter( 'action_scheduler_queue_runner_time_limit', static fn(): int => HOUR_IN_SECONDS );

function run_actions(): int {
	return (int) \ActionScheduler_QueueRunner::instance()->run( 'cwchoice-test' );
}

add_action(
	'plugins_loaded',
	static function (): void {
		if ( '' !== option( 'clock' ) ) {
			Clock::fix( new DateTimeImmutable( '@' . option( 'clock' ) ) );
		}
	},
	0
);

/**
 * @return array<string, mixed>
 */
function describe_order( WC_Order $order ): array {
	return array(
		'id'       => $order->get_id(),
		'status'   => $order->get_status(),
		'payment'  => $order->get_payment_method(),
		'customer' => $order->get_customer_id(),
		'email'    => $order->get_billing_email(),
		'currency' => $order->get_currency(),
		'lines'    => array_values(
			array_map(
				static fn( WC_Order_Item $item ): array => $item instanceof WC_Order_Item_Product ? array(
					'productId'   => $item->get_product_id(),
					'variationId' => $item->get_variation_id(),
					'quantity'    => $item->get_quantity(),
					'subtotal'    => wc_format_decimal( $item->get_subtotal(), wc_get_price_decimals() ),
					'total'       => wc_format_decimal( $item->get_total(), wc_get_price_decimals() ),
				) : array(),
				$order->get_items()
			)
		),
		'shipping' => wc_format_decimal( $order->get_shipping_total(), wc_get_price_decimals() ),
		'tax'      => wc_format_decimal( $order->get_total_tax(), wc_get_price_decimals() ),
		'total'    => wc_format_decimal( $order->get_total(), wc_get_price_decimals() ),
	);
}

/**
 * Every order that a customer placed, oldest first.
 *
 * @return list<WC_Order>
 */
function placed_orders(): array {
	return array_values(
		(array) wc_get_orders(
			array(
				'type'    => 'shop_order',
				'status'  => array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-' . OrderStatus::CHECKOUT_DRAFT ) ),
				'limit'   => -1,
				'orderby' => 'ID',
				'order'   => 'ASC',
			)
		)
	);
}

/**
 * Switch doubles, or any other option of the store. Null removes an option.
 *
 * @param array<string, mixed> $options
 */
function set_options( array $options ): void {
	foreach ( $options as $name => $value ) {
		if ( null === $value ) {
			delete_option( $name );
		} else {
			update_option( $name, $value );
		}
	}

	// Carts keep their shipping quotes until the shipping settings change.
	\WC_Cache_Helper::get_transient_version( 'shipping', true );
}

/** Make the shortcode pages ("classic") or the block pages ("block") the cart and checkout of the store. */
function use_checkout( string $kind ): void {
	foreach ( array( 'cart', 'checkout' ) as $page ) {
		update_option( "woocommerce_{$page}_page_id", get_option( "cwchoice_test_{$kind}_{$page}_page_id" ) );
	}
}

/** Show products with the "Add to Cart + Options" block, or with the form that the theme comes with. */
function use_product_page( string $kind ): void {
	foreach ( get_posts(
		array(
			'post_type'   => 'wp_template',
			'name'        => 'single-product',
			'numberposts' => -1,
		)
	) as $template ) {
		wp_delete_post( $template->ID, true );
	}

	if ( 'block' === $kind ) {
		$id = wp_insert_post(
			array(
				'post_type'    => 'wp_template',
				'post_status'  => 'publish',
				'post_name'    => 'single-product',
				'post_title'   => 'Single Product',
				'post_content' => wp_slash( '<!-- wp:template-part {"slug":"header"} /--><!-- wp:group {"tagName":"main","layout":{"type":"constrained"}} --><main class="wp-block-group"><!-- wp:woocommerce/store-notices /--><!-- wp:post-title {"level":1} /--><!-- wp:woocommerce/add-to-cart-with-options /--></main><!-- /wp:group -->' ),
			)
		);
		wp_set_object_terms( $id, get_stylesheet(), 'wp_theme' );
	}
}

/** Take a product or variation out of every stored cart, as other code or a damaged session does. */
function lose_rows( int $product ): void {
	global $wpdb;

	// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Behind the back of WooCommerce is the point.
	foreach ( $wpdb->get_results( "SELECT session_id, session_value FROM {$wpdb->prefix}woocommerce_sessions" ) as $row ) {
		$session         = maybe_unserialize( $row->session_value );
		$session['cart'] = maybe_serialize( array_filter( (array) maybe_unserialize( $session['cart'] ?? '' ), static fn( mixed $line ): bool => is_array( $line ) && ! in_array( $product, array( $line['product_id'], $line['variation_id'] ), true ) ) );
		$wpdb->update( "{$wpdb->prefix}woocommerce_sessions", array( 'session_value' => maybe_serialize( $session ) ), array( 'session_id' => $row->session_id ) );
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery

	wp_cache_flush();
}

/**
 * The control route. It has no permission check, because this folder only exists in test stores.
 */
add_action(
	'rest_api_init',
	static function (): void {
		$routes = array(
			'reset'        => static function (): array {
				require (string) getenv( 'CWCHOICE_CHECKOUT' ) . '/tests/env/reset.php';
				return array();
			},
			'options'      => static function ( WP_REST_Request $request ): array {
				set_options( (array) $request->get_json_params() );
				return array();
			},
			'catalog'      => static function ( WP_REST_Request $request ): array {
				require_once getenv( 'CWCHOICE_CHECKOUT' ) . '/tests/Support/StoreCatalog.php';
				StoreCatalog::patch( (array) $request->get_json_params() );
				return array();
			},
			'checkout'     => static function ( WP_REST_Request $request ): array {
				use_checkout( (string) $request['kind'] );
				return array();
			},
			'product-page' => static function ( WP_REST_Request $request ): array {
				use_product_page( (string) $request['kind'] );
				return array();
			},
			'coupon'       => static function ( WP_REST_Request $request ): array {
				$coupon = new WC_Coupon();
				$coupon->set_props( (array) $request->get_json_params() );
				return array( 'id' => $coupon->save() );
			},
			'page'         => static function ( WP_REST_Request $request ): array {
				$content = array( 'post_content' => (string) $request['content'] );
				$id      = null === $request['product']
					? wp_insert_post(
						wp_slash(
							$content + array(
								'post_type'   => 'page',
								'post_status' => 'publish',
								'post_name'   => (string) $request['slug'],
								'post_title'  => ucfirst( (string) $request['slug'] ),
							)
						)
					)
					: wp_update_post( wp_slash( $content + array( 'ID' => (int) $request['product'] ) ) );
				return array( 'id' => $id );
			},
			'definition'   => static function ( WP_REST_Request $request ): array {
				spl_autoload_register(
					static function ( string $name ): void {
						if ( str_starts_with( $name, 'Casoware\\CustomChoices\\Tests\\Support\\' ) ) {
							require getenv( 'CWCHOICE_CHECKOUT' ) . '/tests/Support/' . substr( $name, strlen( 'Casoware\\CustomChoices\\Tests\\Support\\' ) ) . '.php';
						}
					}
				);
				if ( is_array( $request['nodes'] ) ) {
					DefinitionStore::publish_next( (string) $request['key'], array_intersect_key( get_object_vars( json_decode( $request->get_body() ) ), array_flip( array( 'nodes', 'rules' ) ) ) );
				} else {
					DefinitionStore::publish( (string) $request['key'], null === $request['placement'] ? array() : array( 'placement' => (string) $request['placement'] ) );
				}
				return array();
			},
			'lost-row'     => static function ( WP_REST_Request $request ): array {
				lose_rows( (int) $request['product'] );
				return array();
			},
			'actions'      => static fn(): array => array( 'ran' => run_actions() ),
			'state'        => static fn( WP_REST_Request $request ): array => array(
				'time'       => Clock::now()->getTimestamp(),
				'orders'     => array_map( describe_order( ... ), placed_orders() ),
				'stock'      => (object) array_map( static fn( mixed $id ): ?int => wc_get_product( $id )->get_stock_quantity(), array_combine( (array) $request['stock'], (array) $request['stock'] ) ),
				'violations' => Log::violations(),
			),
			'log'          => static fn( WP_REST_Request $request ): array => Log::read( (string) $request['channel'] ),
		);

		foreach ( $routes as $name => $callback ) {
			register_rest_route(
				'cwchoice-test/v1',
				"/$name",
				array(
					'methods'             => in_array( $name, array( 'state', 'log' ), true ) ? 'GET' : 'POST',
					'callback'            => $callback,
					'permission_callback' => '__return_true',
				)
			);
		}
	}
);
