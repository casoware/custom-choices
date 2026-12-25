<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Casoware\CustomChoices\Refund\Account;
use Casoware\CustomChoices\Refund\Balance;
use Casoware\CustomChoices\Refund\Preview;
use Casoware\CustomChoices\Refund\Receipt;
use Casoware\CustomChoices\Refund\RefundPlanner;
use Casoware\CustomChoices\Refund\Schedule;
use Casoware\CustomChoices\Refund\ScheduledLine;
use Casoware\CustomChoices\Refund\Way;
use WC_Order;
use WC_Order_Item_Tax;

/**
 * The refund of configured products on the order screen: a button beside the one of WooCommerce, and what opens below
 * the items. RefundActions sends the parts of the panel; the script only puts them in place.
 *
 * It is inside the form of the order, so nothing in it has a name: WooCommerce would store it with the order.
 */
final readonly class RefundPanel {
	private const HANDLE = 'cwchoice-refund';

	public function __construct( private RefundPlanner $planner ) {}

	public function register(): void {
		add_action( 'woocommerce_order_item_add_action_buttons', array( $this, 'button' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/** WooCommerce prints this place again after each change of the items. */
	public function button( mixed $order ): void {
		if ( ! $order instanceof WC_Order || ! RefundPlanner::may_refund() || ! $this->planner->has_groups( $order ) ) {
			return;
		}

		// WooCommerce offers its own refund under the same condition.
		$is_open = (float) $order->get_total() > (float) $order->get_total_refunded() || $order->get_item_count() > $order->get_item_count_refunded();

		if ( ! apply_filters( 'woocommerce_admin_order_should_render_refunds', $is_open, $order->get_id(), $order ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Of WooCommerce.
			return;
		}

		printf(
			'<button type="button" class="button cwchoice-refund-open" data-order="%d" data-nonce="%s" aria-expanded="false">%s</button>',
			(int) $order->get_id(),
			esc_attr( wp_create_nonce( RefundActions::nonce( $order->get_id() ) ) ),
			esc_html__( 'Refund configured product', 'casoware-custom-choices' )
		);
	}

	public function enqueue(): void {
		if ( ! OrderUtil::is_order_edit_screen() || ! RefundPlanner::may_refund() ) {
			return;
		}

		$asset = require dirname( CWCHOICE_FILE ) . '/build/refund.asset.php';

		wp_enqueue_script( self::HANDLE, plugins_url( 'build/refund.js', CWCHOICE_FILE ), $asset['dependencies'], $asset['version'], true );
		wp_set_script_translations( self::HANDLE, 'casoware-custom-choices' );
		wp_add_inline_script( self::HANDLE, 'window.cwchoiceRefund = ' . wp_json_encode( array( 'url' => admin_url( 'admin-ajax.php' ) ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES ) . ';', 'before' );
		wp_enqueue_style( self::HANDLE, plugins_url( 'build/style-refund.css', CWCHOICE_FILE ), array(), $asset['version'] );
		wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
	}

	/**
	 * What can be refunded of one group.
	 *
	 * @param array<string, Account> $accounts Of the order, not empty.
	 * @param string                 $group    The first one when the order does not have it.
	 */
	public static function form( array $accounts, string $group ): string {
		$account = $accounts[ $group ] ?? $accounts[ array_key_first( $accounts ) ];

		ob_start();
		printf( '<h3 tabindex="-1">%s</h3>', esc_html__( 'Refund configured product', 'casoware-custom-choices' ) );

		if ( count( $accounts ) > 1 ) {
			self::groups( $accounts, $account );
		} else {
			printf( '<input type="hidden" data-cwchoice-group value="%s">', esc_attr( $account->group ) );
		}

		foreach ( array_unique( array_map( RefundText::doubt( ... ), $account->doubts ) ) as $text ) {
			printf( '<p class="cwchoice-refund-note">%s</p>', esc_html( $text ) );
		}

		foreach ( $account->unfinished as $refund_id ) {
			printf( '<p class="cwchoice-refund-note">%s</p>', esc_html( self::unfinished( $refund_id ) ) );
		}

		$ways = $account->ways();

		if ( null === $account->schedule || null === $account->balance || array() === $ways ) {
			if ( null !== $account->balance && ( $account->balance->is_empty() || array() === $account->doubts ) ) {
				printf( '<p>%s</p>', esc_html__( 'Everything has been refunded.', 'casoware-custom-choices' ) );
			}

			printf( '<p class="cwchoice-refund-actions">%s</p>', self::cancel() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Markup from here.

			return (string) ob_get_clean();
		}

		self::ways( $account, $account->schedule, $account->balance, $ways );
		self::lines( $account, $account->schedule, $account->balance, in_array( Way::Units, $ways, true ) );
		self::options();
		printf(
			'<p class="cwchoice-refund-actions"><button type="button" class="button button-primary" data-cwchoice-do="preview">%s</button> %s</p>',
			esc_html__( 'Preview', 'casoware-custom-choices' ),
			self::cancel() // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Markup from here.
		);

		return (string) ob_get_clean();
	}

	/** What the refund will do, with the buttons that do it. */
	public static function preview( WC_Order $order, Preview $preview ): string {
		$schedule = $preview->schedule;
		$money    = static fn( int $minor ): string => RefundText::money( $minor, $schedule );
		$rates    = array();

		foreach ( $preview->shares as $share ) {
			$rates += array_filter( $share->amounts->taxes );
		}

		$rates = array_intersect_key( self::rates( $order ) + array_map( static fn(): string => __( 'Tax', 'casoware-custom-choices' ), $rates ), $rates );

		ob_start();
		printf( '<h3 tabindex="-1">%s</h3><div class="cwchoice-refund-scroll"><table class="widefat"><thead><tr><th scope="col">%s</th><th scope="col">%s</th><th scope="col">%s</th>', esc_html__( 'Preview of the refund', 'casoware-custom-choices' ), esc_html__( 'Item', 'casoware-custom-choices' ), esc_html__( 'Units', 'casoware-custom-choices' ), esc_html__( 'Without tax', 'casoware-custom-choices' ) );

		foreach ( $rates as $label ) {
			printf( '<th scope="col">%s</th>', esc_html( $label ) );
		}

		printf( '<th scope="col">%s</th></tr></thead><tbody>', esc_html__( 'Total', 'casoware-custom-choices' ) );

		foreach ( $preview->shares as $path => $share ) {
			$cells = array( 0 === $share->units ? '–' : (string) $share->units, $money( $share->amounts->net ) );

			foreach ( array_keys( $rates ) as $rate ) {
				$cells[] = $money( $share->amounts->taxes[ $rate ] ?? 0 );
			}

			self::row( $preview->account->items[ $path ]->get_name(), array( ...$cells, $money( $share->amounts->gross() ) ) );
		}

		printf( '</tbody><tfoot><tr><th scope="row" colspan="%d">%s</th><td>%s</td></tr></tfoot></table></div>', count( $rates ) + 3, esc_html__( 'Refund', 'casoware-custom-choices' ), esc_html( $money( $preview->gross() ) ) );
		printf( '<ul><li>%s</li><li>%s</li></ul>', esc_html( self::stock( $preview ) ), esc_html( self::rest( $preview ) ) );

		$gateway = RefundPlanner::gateway( $order );
		$buttons = '';

		if ( 0 === $preview->gross() ) {
			$buttons = self::confirm( __( 'Return without money', 'casoware-custom-choices' ), false );
		} else {
			if ( null !== $gateway ) {
				/* translators: 1: amount, 2: name of the payment method. */
				$buttons = self::confirm( sprintf( __( 'Refund %1$s via %2$s', 'casoware-custom-choices' ), $money( $preview->gross() ), '' === (string) $gateway->method_title ? $gateway->get_title() : $gateway->method_title ), true );
			}

			/* translators: %s: amount. */
			$buttons .= self::confirm( sprintf( __( 'Refund %s manually', 'casoware-custom-choices' ), $money( $preview->gross() ) ), false ) . self::tip( __( 'The shop only notes the refund. You return the money yourself.', 'casoware-custom-choices' ) );
		}

		printf(
			'<p class="cwchoice-refund-actions" data-cwchoice-version="%s">%s <button type="button" class="button" data-cwchoice-do="back">%s</button></p>',
			esc_attr( $preview->version ),
			$buttons, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in confirm().
			esc_html__( 'Back', 'casoware-custom-choices' )
		);

		return (string) ob_get_clean();
	}

	public static function receipt( Receipt $receipt, Schedule $schedule ): string {
		$text = $receipt->is_done
			? sprintf(
				/* translators: 1: number of the refund, 2: amount. */
				__( 'Refund #%1$d of %2$s is done.', 'casoware-custom-choices' ),
				$receipt->refund_id,
				RefundText::money( $receipt->gross, $schedule )
			)
			: self::unfinished( $receipt->refund_id );

		return sprintf(
			'<h3 tabindex="-1">%s</h3><p class="cwchoice-refund-actions"><button type="button" class="button button-primary" data-cwchoice-do="reload">%s</button></p>',
			esc_html( $text ),
			esc_html__( 'Show the order', 'casoware-custom-choices' )
		);
	}

	/**
	 * What staff call the lines.
	 *
	 * @return array<string, string> By path.
	 */
	public static function names( Account $account ): array {
		return array_map( static fn( object $item ): string => $item->get_name(), $account->items );
	}

	/**
	 * @param array<string, Account> $accounts
	 */
	private static function groups( array $accounts, Account $chosen ): void {
		printf( '<p><label>%s <select data-cwchoice-group>', esc_html__( 'Product', 'casoware-custom-choices' ) );

		foreach ( array_values( $accounts ) as $index => $account ) {
			$host = $account->items[ Schedule::HOST ] ?? $account->items[ array_key_first( $account->items ) ];

			/* translators: 1: position in the order, 2: name of a product, 3: number of units. */
			printf( '<option value="%s"%s>%s</option>', esc_attr( $account->group ), selected( $account->group, $chosen->group, false ), esc_html( sprintf( __( '%1$d. %2$s × %3$d', 'casoware-custom-choices' ), $index + 1, $host->get_name(), $host->get_quantity() ) ) );
		}

		echo '</select></label></p>';
	}

	/**
	 * @param list<Way> $ways
	 */
	private static function ways( Account $account, Schedule $schedule, Balance $balance, array $ways ): void {
		printf( '<fieldset class="cwchoice-refund-ways"><legend class="screen-reader-text">%s</legend>', esc_html__( 'What to refund', 'casoware-custom-choices' ) );

		foreach ( $ways as $index => $way ) {
			$label = match ( $way ) {
				Way::Units  => __( 'Units', 'casoware-custom-choices' ),
				/* translators: %s: amount. */
				Way::Whole  => sprintf( __( 'Everything that is left, %s', 'casoware-custom-choices' ), RefundText::money( $balance->gross(), $schedule ) ),
				Way::Amount => __( 'An amount', 'casoware-custom-choices' ),
			};

			printf( '<label><input type="radio" data-cwchoice-way value="%s"%s> %s</label>', esc_attr( $way->value ), checked( 0, $index, false ), esc_html( $label ) );

			if ( Way::Amount === $way ) {
				printf(
					'<span class="cwchoice-refund-amount"><input type="text" inputmode="decimal" class="wc_input_price" data-cwchoice-amount autocomplete="off" aria-label="%s"%s> %s</span>',
					/* translators: 1: currency, 2: largest amount. */
					esc_attr( sprintf( __( 'Amount in %1$s with tax, at most %2$s', 'casoware-custom-choices' ), $schedule->currency, RefundText::money( $account->most(), $schedule ) ) ),
					disabled( 0 !== $index, true, false ),
					/* translators: %s: amount. */
					self::tip( sprintf( __( 'At most %s, with tax. It is taken from every item in proportion to what is left of it. No unit is returned.', 'casoware-custom-choices' ), RefundText::money( $account->most(), $schedule ) ) ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in tip().
				);
			}
		}

		echo '</fieldset>';
	}

	private static function lines( Account $account, Schedule $schedule, Balance $balance, bool $has_units ): void {
		$host = $schedule->lines[ Schedule::HOST ]->units ?? 1;

		printf( '<div class="cwchoice-refund-scroll"><table class="widefat"><thead><tr><th scope="col">%s</th><th scope="col">%s</th>', esc_html__( 'Item', 'casoware-custom-choices' ), esc_html__( 'Left', 'casoware-custom-choices' ) );
		echo $has_units ? '<th scope="col">' . esc_html__( 'Return', 'casoware-custom-choices' ) . '</th>' : '';
		printf( '<th scope="col">%s</th></tr></thead><tbody>', esc_html__( 'Left to refund', 'casoware-custom-choices' ) );

		foreach ( $schedule->lines as $path => $line ) {
			$left = $balance->left[ $path ];
			$name = $account->items[ $path ]->get_name();

			printf( '<tr><th scope="row"%s>%s</th><td>%d</td>', Schedule::HOST === $path ? '' : ' class="cwchoice-refund-part"', esc_html( $name ), (int) $left->units );
			echo $has_units ? '<td>' . self::units( $line, $left->units, $host, $name ) . '</td>' : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in units().
			printf( '<td>%s</td></tr>', esc_html( RefundText::money( $left->amounts->gross(), $schedule ) ) );
		}

		echo '</tbody></table></div>';
	}

	/** A field for the units, or why there is none. */
	private static function units( ScheduledLine $line, int $left, int $host, string $name ): string {
		if ( $line->is_last() ) {
			return esc_html__( 'at the end', 'casoware-custom-choices' ) . self::tip( __( 'Charged once. It is refunded with the last unit of what it belongs to.', 'casoware-custom-choices' ) );
		}

		return sprintf(
			'<input type="number" min="0" max="%1$d" step="1" value="0" data-cwchoice-units="%2$s"%3$s aria-label="%4$s"%5$s>',
			$left,
			esc_attr( $line->path ),
			// How many come back with one unit of the main product. What the customer could leave out can be kept.
			$line->per_host && ! $line->optional && Schedule::HOST !== $line->path ? sprintf( ' data-cwchoice-each="%d"', intdiv( $line->units, $host ) ) : '',
			/* translators: %s: name of a product. */
			esc_attr( sprintf( __( 'Units to return: %s', 'casoware-custom-choices' ), $name ) ),
			disabled( $left, 0, false )
		);
	}

	private static function options(): void {
		echo '<p class="cwchoice-refund-options">';

		if ( 'yes' === get_option( 'woocommerce_manage_stock' ) ) {
			printf(
				'<label><input type="checkbox" data-cwchoice-restock%s> %s</label>',
				checked( (bool) apply_filters( 'woocommerce_restock_refunded_items', true ), true, false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Of WooCommerce.
				esc_html__( 'Put returned units back into stock', 'casoware-custom-choices' )
			);
		}

		printf(
			'<label>%s <input type="text" data-cwchoice-reason autocomplete="off"></label>%s</p>',
			esc_html__( 'Reason (optional)', 'casoware-custom-choices' ),
			self::tip( __( 'The customer can read the reason.', 'casoware-custom-choices' ) ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in tip().
		);
	}

	/**
	 * @param list<string> $cells
	 */
	private static function row( string $name, array $cells ): void {
		printf( '<tr><th scope="row">%s</th>', esc_html( $name ) );

		foreach ( $cells as $cell ) {
			printf( '<td>%s</td>', esc_html( $cell ) );
		}

		echo '</tr>';
	}

	private static function stock( Preview $preview ): string {
		if ( array() === $preview->stocked ) {
			return __( 'Stock does not change.', 'casoware-custom-choices' );
		}

		$names = array_map(
			/* translators: 1: name of a product, 2: number of units. */
			static fn( string $path, int $units ): string => sprintf( __( '%1$s × %2$d', 'casoware-custom-choices' ), $preview->account->items[ $path ]->get_name(), $units ),
			array_keys( $preview->stocked ),
			$preview->stocked
		);

		/* translators: %s: names of products with their units. */
		return sprintf( __( 'Back into stock: %s', 'casoware-custom-choices' ), implode( ', ', $names ) );
	}

	private static function rest( Preview $preview ): string {
		/* translators: %s: amount. */
		return sprintf( __( 'Left of this product afterwards: %s', 'casoware-custom-choices' ), RefundText::money( $preview->rest->gross(), $preview->schedule ) );
	}

	private static function confirm( string $label, bool $at_gateway ): string {
		return sprintf( '<button type="button" class="button button-primary" data-cwchoice-do="confirm" data-cwchoice-gateway="%d">%s</button> ', $at_gateway ? 1 : 0, esc_html( $label ) );
	}

	/** The tooltip of WooCommerce, with a role: without one, a screen reader may skip its text. */
	private static function tip( string $text ): string {
		return str_replace( '<span ', '<span role="note" ', wc_help_tip( $text ) );
	}

	private static function cancel(): string {
		return sprintf( '<button type="button" class="button" data-cwchoice-do="cancel">%s</button>', esc_html__( 'Cancel', 'casoware-custom-choices' ) );
	}

	private static function unfinished( int $refund_id ): string {
		/* translators: %d: number of a refund. */
		return sprintf( __( 'Refund #%d was interrupted after it was noted. Check whether the payment provider returned the money and whether the units are back in stock.', 'casoware-custom-choices' ), $refund_id );
	}

	/**
	 * Names of the taxes of an order.
	 *
	 * @return array<int, string> By rate.
	 */
	private static function rates( WC_Order $order ): array {
		$labels = array();

		foreach ( $order->get_items( 'tax' ) as $tax ) {
			if ( $tax instanceof WC_Order_Item_Tax ) {
				$labels[ $tax->get_rate_id() ] = $tax->get_label();
			}
		}

		return $labels;
	}
}
