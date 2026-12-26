<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Casoware\CustomChoices\Refund\Account;
use Casoware\CustomChoices\Refund\Attempt;
use Casoware\CustomChoices\Refund\Balance;
use Casoware\CustomChoices\Refund\Obstacle;
use Casoware\CustomChoices\Refund\Payment;
use Casoware\CustomChoices\Refund\Preview;
use Casoware\CustomChoices\Refund\Receipt;
use Casoware\CustomChoices\Refund\RefundPlanner;
use Casoware\CustomChoices\Refund\Restock;
use Casoware\CustomChoices\Refund\Schedule;
use Casoware\CustomChoices\Refund\ScheduledLine;
use Casoware\CustomChoices\Refund\Verdict;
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

		$has_attempts = $this->planner->has_attempts( $order );

		// WooCommerce offers its own refund under the same condition.
		$is_open = (float) $order->get_total() > (float) $order->get_total_refunded() || $order->get_item_count() > $order->get_item_count_refunded();

		if ( ! apply_filters( 'woocommerce_admin_order_should_render_refunds', $is_open, $order->get_id(), $order ) && ! $has_attempts ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Of WooCommerce.
			return;
		}

		printf(
			'<button type="button" class="button cwchoice-refund-open" data-order="%d" data-nonce="%s" data-cwchoice-interrupted="%d" aria-expanded="false">%s</button>',
			(int) $order->get_id(),
			esc_attr( wp_create_nonce( RefundActions::nonce( $order->get_id() ) ) ),
			(int) $has_attempts,
			$has_attempts ? esc_html__( 'Refund configured product (answer needed)', 'casoware-custom-choices' ) : esc_html__( 'Refund configured product', 'casoware-custom-choices' )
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

		foreach ( $account->attempts as $attempt ) {
			self::attempt( $account, $attempt );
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
		$names    = $preview->account->names();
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

			self::row( $names[ $path ], array( ...$cells, $money( $share->amounts->gross() ) ) );
		}

		printf( '</tbody><tfoot><tr><th scope="row" colspan="%d">%s</th><td>%s</td></tr></tfoot></table></div>', count( $rates ) + 3, esc_html__( 'Refund', 'casoware-custom-choices' ), esc_html( $money( $preview->gross() ) ) );
		$back  = Restock::back( $preview->account, Restock::units( $preview->shares ) );
		$facts = array( self::stock( Restock::missing( $preview->account, $preview->stocked ), $names ), self::rest( $preview ) );

		if ( array() !== $back ) {
			/* translators: %s: names of products with their units. */
			array_unshift( $facts, sprintf( __( 'In stock again already, because of a refund that failed: %s', 'casoware-custom-choices' ), RefundText::goods( $back, $names ) ) );
		}

		printf( '<ul><li>%s</li></ul>', implode( '</li><li>', array_map( esc_html( ... ), $facts ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped here.

		self::obstacles( $preview->account, $preview->obstacles );

		$is_asked = array() !== $preview->account->attempts;
		$gateway  = $is_asked ? null : RefundPlanner::gateway( $order );
		$method   = RefundText::method( $preview->payment );
		$buttons  = '';

		if ( null !== $gateway && 0 !== $preview->gross() ) {
			/* translators: %s: name of the payment method, and the number of the payment. */
			printf( '<p>%s</p>', esc_html( sprintf( __( 'The payment provider that would return the money: %s', 'casoware-custom-choices' ), RefundText::payment( $preview->payment ) ) ) );
		}

		if ( 0 === $preview->gross() ) {
			$buttons = self::confirm( __( 'Return without money', 'casoware-custom-choices' ), false );
		} else {
			if ( null !== $gateway ) {
				/* translators: 1: amount, 2: name of the payment method. */
				$buttons = self::confirm( sprintf( __( 'Refund %1$s via %2$s', 'casoware-custom-choices' ), $money( $preview->gross() ), $method ), true );
			}

			/* translators: %s: amount. */
			$buttons .= self::confirm( sprintf( __( 'Refund %s manually', 'casoware-custom-choices' ), $money( $preview->gross() ) ), false ) . self::tip( __( 'The shop only notes the refund. You return the money yourself.', 'casoware-custom-choices' ) );
		}

		if ( $is_asked && 0 !== $preview->gross() ) {
			/* translators: %s: name of the payment method. */
			printf( '<p class="cwchoice-refund-note">%s</p>', esc_html( sprintf( __( 'An earlier refund of this product is still open, so the money cannot be returned via %s here.', 'casoware-custom-choices' ), $method ) ) );
		}

		printf(
			'<p class="cwchoice-refund-actions" data-cwchoice-version="%s">%s <button type="button" class="button" data-cwchoice-do="back">%s</button></p>',
			esc_attr( $preview->version ),
			$buttons, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in confirm().
			esc_html__( 'Back', 'casoware-custom-choices' )
		);

		return (string) ob_get_clean();
	}

	/** @param string $amount That was refunded. */
	public static function receipt( Receipt $receipt, string $amount ): string {
		$text = $receipt->is_done
			/* translators: 1: number of the refund, 2: amount. */
			? sprintf( __( 'Refund #%1$d of %2$s is done.', 'casoware-custom-choices' ), $receipt->refund_id, $amount )
			: self::unfinished( $receipt->refund_id );

		return self::settled( $text, $receipt->is_stocked );
	}

	/**
	 * What was done, after which the order looks different.
	 *
	 * @param bool $is_stocked See Receipt.
	 */
	public static function settled( string $text, bool $is_stocked ): string {
		return sprintf(
			'<h3 tabindex="-1">%s</h3>%s<p class="cwchoice-refund-actions"><button type="button" class="button button-primary" data-cwchoice-do="reload">%s</button></p>',
			esc_html( $text ),
			$is_stocked ? '' : sprintf( '<p class="cwchoice-refund-note">%s</p>', esc_html( RefundText::unstocked() ) ),
			esc_html__( 'Show the order', 'casoware-custom-choices' )
		);
	}

	/** What staff have to look up about a refund that was interrupted, and a button for each answer. */
	private static function attempt( Account $account, Attempt $attempt ): void {
		$order    = $account->order;
		$names    = $account->names();
		$current  = Payment::of( $order );
		$payment  = $attempt->payment ?? $current;
		$method   = RefundText::method( $payment );
		$gone     = array_diff_key( $attempt->shares, $account->lines_of( $attempt ) );
		$parts    = array();
		$restock  = Restock::missing( $account, Restock::of_attempt( $account, $attempt ), $attempt->refund_id );
		$recorded = __( 'This records the refund here. The payment provider is not asked again.', 'casoware-custom-choices' ) . ' ' . self::stock( $restock, $names )
			. ( null === $attempt->refund_id ? '' : ' ' . __( 'Check the status of the order and the email to the customer afterwards.', 'casoware-custom-choices' ) );
		$facts    = array(
			__( 'Amount', 'casoware-custom-choices' ) => RefundText::money( $attempt->gross(), $attempt ),
			__( 'Date', 'casoware-custom-choices' )   => RefundText::moment( $attempt ),
			/* translators: The number that the payment provider gave the payment. */
			__( 'Payment method', 'casoware-custom-choices' ) => $method,
			__( 'Transaction ID of the payment', 'casoware-custom-choices' ) => '' === $payment->transaction ? __( 'not known', 'casoware-custom-choices' ) : $payment->transaction,
		);

		if ( $current->method !== $payment->method || $current->transaction !== $payment->transaction ) {
			$facts[ __( 'The order names another payment now', 'casoware-custom-choices' ) ] = RefundText::payment( $current );
		}

		foreach ( $attempt->shares as $path => $share ) {
			/* translators: 1: name of a product, 2: number of units. */
			$parts[] = 0 === $share->units ? $names[ $path ] ?? $path : sprintf( __( '%1$s × %2$d', 'casoware-custom-choices' ), $names[ $path ] ?? $path, $share->units );
		}

		$facts[ __( 'Items', 'casoware-custom-choices' ) ] = implode( ', ', $parts );

		if ( array() !== $gone ) {
			$facts[ __( 'Deleted or changed since', 'casoware-custom-choices' ) ] = implode( ', ', array_map( static fn( string $path ): string => $names[ $path ] ?? $path, array_keys( $gone ) ) );
		}

		if ( null !== $attempt->refund_id ) {
			$facts[ __( 'Refund in the shop', 'casoware-custom-choices' ) ] = "#$attempt->refund_id";
		}

		if ( '' !== $attempt->detail ) {
			$facts[ __( 'Message', 'casoware-custom-choices' ) ] = $attempt->detail;
		}

		printf( '<div class="cwchoice-refund-attempt" data-cwchoice-attempt="%s"><p><strong>%s</strong>', esc_attr( $attempt->id ), esc_html( RefundText::attempt( $attempt, $order ) ) );

		if ( ! $attempt->is_paid ) {
			/* translators: %s: name of the payment method. */
			echo ' ' . esc_html( sprintf( __( 'Look at your account with %s for this refund, and then answer here:', 'casoware-custom-choices' ), $method ) );
		}

		echo '</p><dl>';

		foreach ( $facts as $name => $value ) {
			printf( '<div><dt>%s</dt><dd>%s</dd></div>', esc_html( $name ), esc_html( $value ) );
		}

		echo '</dl>';

		if ( $account->can_record( $attempt ) ) {
			self::obstacles( $account, array_intersect_key( Restock::obstacles( $account, $attempt->shares ), $attempt->stocked ) );
			self::answer( Verdict::Paid, $attempt->is_paid ? __( 'Complete the refund', 'casoware-custom-choices' ) : __( 'The money was returned', 'casoware-custom-choices' ), $recorded );
		}

		if ( RefundText::is_unrecorded( $account, $attempt ) ) {
			$reason = $attempt->currency === $account->order->get_currency()
				/* translators: %s: amount. */
				? sprintf( __( 'Items were deleted or changed since, and the order has only %s left to refund, so WooCommerce cannot record it.', 'casoware-custom-choices' ), RefundText::money( max( 0, $account->limit ), $attempt ) )
				: __( 'The order is in another currency now, so WooCommerce cannot record it.', 'casoware-custom-choices' );
			self::answer( Verdict::Noted, __( 'The money was returned', 'casoware-custom-choices' ), $reason . ' ' . __( 'This button closes the question with a note on the order.', 'casoware-custom-choices' ) );
		} elseif ( $account->can_record( $attempt ) && ! $account->is_whole( $attempt ) ) {
			self::answer( Verdict::Noted, __( 'The money was returned, and the order has a refund for it', 'casoware-custom-choices' ), __( 'Choose this if somebody noted the money with another refund since. This button only closes the question.', 'casoware-custom-choices' ) );
		} elseif ( ! $account->is_whole( $attempt ) ) {
			self::answer( Verdict::Noted, __( 'The money was returned, and the order has a refund for it', 'casoware-custom-choices' ), __( 'The order has changed since: it does not have these units and amounts left, so the refund cannot be recorded here. If the order has no refund for this money yet, delete the refund that took its place, or note the money with the refund of WooCommerce first. This button only closes the question.', 'casoware-custom-choices' ) );
		}

		if ( ! $attempt->is_paid ) {
			self::answer(
				Verdict::NotPaid,
				__( 'The money was not returned', 'casoware-custom-choices' ),
				null === $attempt->refund_id
					? __( 'Nothing is recorded, and you can refund it again.', 'casoware-custom-choices' )
					/* translators: %d: number of a refund. */
					: sprintf( __( 'Refund #%d is deleted, and you can refund it again.', 'casoware-custom-choices' ), $attempt->refund_id )
			);
		}

		/* translators: %s: name of the payment method. */
		printf( '<p>%s</p></div>', esc_html( sprintf( __( 'Until then, no money of this product goes back via %s from here. Do not use the refund of WooCommerce for that, either: the money could be returned twice. If somebody is refunding this order right now, wait for their result.', 'casoware-custom-choices' ), $method ) ) );
	}

	/**
	 * @param array<string, Obstacle> $obstacles By path.
	 */
	private static function obstacles( Account $account, array $obstacles ): void {
		$names = $account->names();

		foreach ( array_intersect_key( $obstacles, $account->sold ) as $path => $obstacle ) {
			printf( '<p class="cwchoice-refund-note">%s</p>', esc_html( RefundText::obstacle( $obstacle, $names[ $path ], $account->sold[ $path ] ) ) );
		}
	}

	private static function answer( Verdict $verdict, string $label, string $effect ): void {
		printf( '<p class="cwchoice-refund-actions"><button type="button" class="button" data-cwchoice-do="settle" data-cwchoice-verdict="%s">%s</button> <span>%s</span></p>', esc_attr( $verdict->value ), esc_html( $label ), esc_html( $effect ) );
	}

	/**
	 * @param array<string, Account> $accounts
	 */
	private static function groups( array $accounts, Account $chosen ): void {
		printf( '<p><label>%s <select data-cwchoice-group>', esc_html__( 'Product', 'casoware-custom-choices' ) );

		foreach ( array_values( $accounts ) as $index => $account ) {
			$host  = $account->items[ Schedule::HOST ] ?? $account->items[ array_key_first( $account->items ) ?? '' ] ?? null;
			$names = $account->names();
			$text  = null === $host
				/* translators: 1: position in the order, 2: name of a product. */
				? sprintf( __( '%1$d. %2$s (deleted)', 'casoware-custom-choices' ), $index + 1, $names[ Schedule::HOST ] ?? __( 'Product', 'casoware-custom-choices' ) )
				/* translators: 1: position in the order, 2: name of a product, 3: number of units. */
				: sprintf( __( '%1$d. %2$s × %3$d', 'casoware-custom-choices' ), $index + 1, $host->get_name(), $host->get_quantity() );

			printf( '<option value="%s"%s>%s</option>', esc_attr( $account->group ), selected( $account->group, $chosen->group, false ), esc_html( $text ) );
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
		$host  = $schedule->lines[ Schedule::HOST ]->units ?? 1;
		$names = $account->names();

		printf( '<div class="cwchoice-refund-scroll"><table class="widefat"><thead><tr><th scope="col">%s</th><th scope="col">%s</th>', esc_html__( 'Item', 'casoware-custom-choices' ), esc_html__( 'Left', 'casoware-custom-choices' ) );
		echo $has_units ? '<th scope="col">' . esc_html__( 'Return', 'casoware-custom-choices' ) . '</th>' : '';
		printf( '<th scope="col">%s</th></tr></thead><tbody>', esc_html__( 'Left to refund', 'casoware-custom-choices' ) );

		foreach ( $schedule->lines as $path => $line ) {
			$left = $balance->left[ $path ];
			$name = $names[ $path ];
			// How many come back with one unit of the main product.
			$each = $schedule->goes_with_host( $path ) ? intdiv( $line->units, $host ) : 0;

			printf( '<tr><th scope="row"%s>%s</th><td>%d</td>', Schedule::HOST === $path ? '' : ' class="cwchoice-refund-part"', esc_html( $name ), (int) $left->units );
			echo $has_units ? '<td>' . self::units( $line, $left->units, $each, $name ) . '</td>' : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in units().
			printf( '<td>%s</td></tr>', esc_html( RefundText::money( $left->amounts->gross(), $schedule ) ) );
		}

		echo '</tbody></table></div>';
	}

	/** A field for the units, or why there is none. */
	private static function units( ScheduledLine $line, int $left, int $each, string $name ): string {
		if ( $line->is_last() ) {
			return esc_html__( 'at the end', 'casoware-custom-choices' ) . self::tip( __( 'Charged once. It is refunded with the last unit of what it belongs to.', 'casoware-custom-choices' ) );
		}

		return sprintf(
			'<input type="number" min="0" max="%1$d" step="1" value="0" data-cwchoice-units="%2$s"%3$s aria-label="%4$s"%5$s>',
			$left,
			esc_attr( $line->path ),
			$each > 0 ? sprintf( ' data-cwchoice-each="%d"', $each ) : '',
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

	/**
	 * @param array<string, int>    $stocked By path.
	 * @param array<string, string> $names   By path.
	 */
	private static function stock( array $stocked, array $names ): string {
		if ( array() === $stocked ) {
			return __( 'Stock does not change.', 'casoware-custom-choices' );
		}

		/* translators: %s: names of products with their units. */
		return sprintf( __( 'Back into stock: %s', 'casoware-custom-choices' ), RefundText::goods( $stocked, $names ) );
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
