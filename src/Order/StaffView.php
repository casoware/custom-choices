<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Order;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Casoware\CustomChoices\Cart\AnswerText;
use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Engine\Definition\Fulfillment;
use Casoware\CustomChoices\Engine\Plan\Answer;
use Casoware\CustomChoices\Naming;
use WC_Order;
use WC_Order_Item;
use WC_Product;

/**
 * An order on the screen of the staff. Each build shows every answer, private ones, codes and instructions included,
 * and each part says how it is supplied.
 */
final readonly class StaffView {
	public function __construct( private SnapshotRepository $snapshots ) {}

	public function register(): void {
		add_filter( 'woocommerce_admin_html_order_item_class', array( $this, 'row_class' ), 10, 2 );
		add_action( 'woocommerce_after_order_itemmeta', array( $this, 'show' ), 10, 3 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public function row_class( string $classes, WC_Order_Item $item ): string {
		return OrderView::is_part( $item ) ? "$classes cwchoice-part" : $classes;
	}

	/** Below the metadata of an item. */
	public function show( mixed $item_id, WC_Order_Item $item, mixed $product ): void {
		$meta = ItemMeta::of( $item );

		if ( Completeness::lacks_parts( $item ) && SnapshotRepository::is_staff() ) {
			self::warn( Completeness::text() );
		}

		if ( null === $meta || ! SnapshotRepository::is_staff() ) {
			return;
		}

		$snapshot = $this->snapshots->of_item( $item );

		if ( null === $snapshot ) {
			if ( Group::HOST === $meta->path ) {
				self::warn( __( 'The recorded choices cannot be read. They are damaged, or a newer version of Custom Choices stored them.', 'casoware-custom-choices' ) );
			}
			return;
		}

		$line    = $snapshot->lines()[ $meta->path ] ?? array();
		$answers = Snapshot::about( $meta->path, $snapshot->answers() );
		$sku     = $line['product']['effectiveSku'] ?? '';
		$supply  = $snapshot->supply( $meta->path );

		echo '<div class="cwchoice-item">';

		if ( null !== $supply ) {
			echo '<div>' . esc_html( self::fulfillment( $supply ) ) . '</div>';
		}

		// WooCommerce shows the SKU of today, and none when the product is gone.
		if ( '' !== $sku && ( ! $product instanceof WC_Product || $product->get_sku() !== $sku ) ) {
			/* translators: %s: SKU of a product at the time of the order. */
			echo '<div>' . esc_html( sprintf( __( 'SKU when ordered: %s', 'casoware-custom-choices' ), $sku ) ) . '</div>';
		}

		if ( array() !== $answers ) {
			echo '<table class="display_meta"><tbody>';

			foreach ( $answers as $answer ) {
				self::show_answer( $snapshot, $answer );
			}

			echo '</tbody></table>';
		}

		if ( Group::HOST === $meta->path ) {
			$this->show_missing( $item->get_order(), $snapshot );

			foreach ( $snapshot->data['independent'] ?? array() as $product ) {
				/* translators: 1: name of a product, 2: number of units. */
				echo '<div>' . esc_html( sprintf( __( 'Chosen as an item of its own: %1$s × %2$d', 'casoware-custom-choices' ), $product['name'], $product['units'] ) ) . '</div>';
			}

			/* translators: 1: titles and revisions of definitions, 2: ID of the configured product. */
			echo '<div class="cwchoice-build">' . esc_html( sprintf( __( 'Choices: %1$s. Build %2$s', 'casoware-custom-choices' ), Naming::revisions( $snapshot->data['selection']['definitionRevision'] ?? '' ), $meta->group ) ) . '</div>';
		}

		echo '</div>';
	}

	public function enqueue(): void {
		if ( ! OrderUtil::is_order_edit_screen() ) {
			return;
		}

		wp_register_style( OrderView::STYLE, false, array(), CWCHOICE_VERSION );
		wp_add_inline_style(
			OrderView::STYLE,
			'#woocommerce-order-items .woocommerce_order_items_wrapper table.woocommerce_order_items tr.cwchoice-part > td.name { padding-inline-start: 3em; }
			#woocommerce-order-items .cwchoice-item { margin-top: .5em; font-size: .92em; color: #50575e; }
			#woocommerce-order-items .cwchoice-item table { margin: 0; }
			#woocommerce-order-items .cwchoice-build { margin-top: .5em; color: #646970; overflow-wrap: anywhere; }'
		);
		wp_enqueue_style( OrderView::STYLE );
	}

	/**
	 * @param array<string, mixed> $answer
	 */
	private static function show_answer( Snapshot $snapshot, array $answer ): void {
		$notes = array( ...$answer['codes'] ?? array(), ...$answer['instructions'] ?? array() );

		if ( false !== ( $answer['private'] ?? true ) ) {
			$notes[] = __( 'private', 'casoware-custom-choices' );
		}

		$missing = true === ( $answer['erased'] ?? false ) ? __( 'removed', 'casoware-custom-choices' ) : __( 'not answered', 'casoware-custom-choices' );

		echo '<tr><th>' . esc_html( $answer['label'] ) . ':</th><td>';
		echo Answer::OMITTED === $answer['outcome'] ? '<em>' . esc_html( $missing ) . '</em>' : nl2br( esc_html( AnswerText::literal( $snapshot->text( $answer ) ) ) );
		echo array() === $notes ? '' : ' <small>(' . esc_html( implode( ', ', $notes ) ) . ')</small>';
		echo '</td></tr>';
	}

	/** Staff can delete items of an order; the build then is no longer what the customer chose. */
	private function show_missing( WC_Order $order, Snapshot $snapshot ): void {
		$items = $this->snapshots->items( $order )[ $snapshot->group_id() ] ?? array();

		foreach ( $snapshot->lines() as $path => $line ) {
			if ( ! $line['independent'] && ! isset( $items[ $path ] ) ) {
				/* translators: %s: name of a product. */
				self::warn( sprintf( __( 'No longer in this order: %s', 'casoware-custom-choices' ), $line['name'] ) );
			}
		}
	}

	private static function fulfillment( string $fulfillment ): string {
		return match ( Fulfillment::tryFrom( $fulfillment ) ) {
			Fulfillment::Installed => __( 'Installed in the main product', 'casoware-custom-choices' ),
			Fulfillment::Loose     => __( 'Supplied separately', 'casoware-custom-choices' ),
			Fulfillment::Virtual   => __( 'Service', 'casoware-custom-choices' ),
			null                   => $fulfillment,
		};
	}

	private static function warn( string $text ): void {
		echo '<div class="cwchoice-warning"><strong>' . esc_html( $text ) . '</strong></div>';
	}
}
