<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Privacy;

use Casoware\CustomChoices\Cart\AnswerText;
use Casoware\CustomChoices\Order\Snapshot;
use Casoware\CustomChoices\Order\SnapshotRepository;
use WC_Order;
use WP_User;

/**
 * What a customer entered into the choices of products, for the tools of WordPress that export and erase the data of
 * a person.
 *
 * Orders follow WooCommerce: whenever it takes the personal data out of an order, because somebody asked for it or
 * because the order is old enough, the private answers go with it. Whether it does so is its own setting.
 */
final readonly class PersonalData {
	private const ID = 'casoware-custom-choices';

	private SavedCarts $carts;

	public function __construct( private SnapshotRepository $snapshots ) {
		$this->carts = new SavedCarts();
	}

	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'add_exporter' ) );

		// Before WooCommerce, after which nobody finds the orders of the customer any more.
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'add_eraser' ), 5 );
		add_action( 'woocommerce_privacy_before_remove_order_personal_data', array( $this, 'forget' ) );
	}

	public function add_exporter( mixed $exporters ): mixed {
		return (array) $exporters + array(
			self::ID => array(
				'exporter_friendly_name' => __( 'Choices of configured products', 'casoware-custom-choices' ),
				'callback'               => array( $this, 'export' ),
			),
		);
	}

	public function add_eraser( mixed $erasers ): mixed {
		return (array) $erasers + array(
			self::ID => array(
				'eraser_friendly_name' => __( 'Choices of configured products', 'casoware-custom-choices' ),
				'callback'             => array( $this, 'erase' ),
			),
		);
	}

	/**
	 * Everything that the customer entered, private answers included. Codes and instructions for production are not his.
	 *
	 * @return array{data: list<array<string, mixed>>, done: bool}
	 */
	public function export( string $email, int $page = 1 ): array {
		$orders = CustomerOrders::page( $email, $page );
		$user   = get_user_by( 'email', $email );
		$data   = 1 === $page && $user instanceof WP_User ? $this->carts->export( $user->ID ) : array();

		foreach ( $orders as $order ) {
			foreach ( array_filter( $this->snapshots->all( $order ) ) as $group => $snapshot ) {
				$answers = self::answers( $snapshot );

				if ( array() !== $answers ) {
					$data[] = array(
						'group_id'    => 'cwchoice_orders',
						'group_label' => __( 'Choices of ordered products', 'casoware-custom-choices' ),
						'item_id'     => "cwchoice-order-{$order->get_id()}-$group",
						'data'        => array( self::order_number( $order ), ...$answers ),
					);
				}
			}
		}

		return array(
			'data' => $data,
			'done' => count( $orders ) < CustomerOrders::PAGE,
		);
	}

	/**
	 * Saved carts, and what has to be said about orders. WooCommerce takes the orders themselves, see forget().
	 *
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	public function erase( string $email, int $page = 1 ): array {
		$orders   = CustomerOrders::page( $email, $page );
		$user     = get_user_by( 'email', $email );
		$messages = array();

		foreach ( $orders as $order ) {
			if ( in_array( null, $this->snapshots->all( $order ), true ) ) {
				/* translators: %s: number of an order. */
				$messages[] = sprintf( __( 'The choices in order %s cannot be read, so private answers in them were not removed.', 'casoware-custom-choices' ), $order->get_order_number() );
			}
		}

		return array(
			'items_removed'  => 1 === $page && $user instanceof WP_User && $this->carts->erase( $user->ID ),
			'items_retained' => array() !== $messages,
			'messages'       => $messages,
			'done'           => count( $orders ) < CustomerOrders::PAGE,
		);
	}

	/** WooCommerce is taking the personal data out of an order, and stores it afterwards. */
	public function forget( mixed $order ): void {
		if ( $order instanceof WC_Order && ! $this->snapshots->forget_private( $order ) ) {
			wc_get_logger()->error( "The private answers in the order {$order->get_id()} could not be removed, because its choices cannot be read.", array( 'source' => self::ID ) );
		}
	}

	/**
	 * @return list<array{name: string, value: string}>
	 */
	private static function answers( Snapshot $snapshot ): array {
		$answers = array();

		foreach ( $snapshot->answers() as $answer ) {
			$text = $snapshot->text( $answer );

			if ( '' !== $text ) {
				$answers[] = array(
					'name'  => (string) $answer['label'],
					'value' => esc_html( AnswerText::literal( $text ) ),
				);
			}
		}

		return $answers;
	}

	/**
	 * @return array{name: string, value: string}
	 */
	private static function order_number( WC_Order $order ): array {
		return array(
			'name'  => __( 'Order number', 'casoware-custom-choices' ),
			'value' => esc_html( $order->get_order_number() ),
		);
	}
}
