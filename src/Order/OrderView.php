<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Order;

use Casoware\CustomChoices\Cart\AnswerText;
use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Engine\Plan\Answer;
use WC_Order;
use WC_Order_Item;

/**
 * An order for its customer: order pages, emails and every other place that lists items the way WooCommerce does.
 *
 * All of it comes from the snapshot, so it stays when products and definitions change or go. The answers are shown as
 * metadata of the items, in place of those that LineAnswers stored there for other systems. Private answers never appear here, also not in emails to staff,
 * because an email can end up anywhere.
 */
final class OrderView {
	/** The parts of a build are indented below it. */
	public const STYLE = 'cwchoice-order';

	private bool $is_editor = false;

	public function __construct( private readonly SnapshotRepository $snapshots ) {}

	public function register(): void {
		add_filter( 'woocommerce_order_item_name', array( $this, 'name' ), 10, 2 );
		add_filter( 'woocommerce_order_item_permalink', array( $this, 'permalink' ), 10, 2 );
		add_filter( 'woocommerce_order_item_class', array( $this, 'row_class' ), 10, 2 );
		add_filter( 'woocommerce_order_item_get_formatted_meta_data', array( $this, 'answers' ), 10, 2 );
		add_action( 'woocommerce_order_item_meta_end', array( $this, 'name_host' ), 10, 4 );

		// Staff can edit what is listed there, and saving would store the answers there. StaffView shows them.
		add_action( 'woocommerce_before_order_itemmeta', array( $this, 'enter_editor' ), PHP_INT_MAX );
		add_action( 'woocommerce_after_order_itemmeta', array( $this, 'leave_editor' ), 0 );

		add_action( 'woocommerce_order_details_before_order_table', array( $this, 'enqueue' ) );
		add_action( 'before_woocommerce_pay', array( $this, 'enqueue' ) );
		add_filter( 'woocommerce_email_styles', array( $this, 'email_styles' ) );
	}

	/** What the customer calls a part of the build comes before its name, as on the product page. */
	public function name( string $name, WC_Order_Item $item ): string {
		$label = $this->line( $item )['label'] ?? '';

		if ( '' === $label || $label === $item->get_name() ) {
			return $name;
		}

		/* translators: 1: name of a choice, 2: name of the product that was chosen. */
		return sprintf( __( '%1$s: %2$s', 'casoware-custom-choices' ), esc_html( $label ), $name );
	}

	/** A part is not offered on its own here, and many cannot be bought alone at all. */
	public function permalink( string $url, WC_Order_Item $item ): string {
		return self::is_part( $item ) ? '' : $url;
	}

	public function row_class( string $classes, WC_Order_Item $item ): string {
		return self::is_part( $item ) ? "$classes cwchoice-part" : $classes;
	}

	/**
	 * @param array<int|string, object> $entries By ID of the metadata.
	 * @return array<int|string, object>
	 */
	public function answers( array $entries, WC_Order_Item $item ): array {
		$meta     = ItemMeta::of( $item );
		$snapshot = null === $meta ? null : $this->snapshots->of_item( $item );

		if ( null === $meta || null === $snapshot ) {
			return $entries;
		}

		foreach ( LineAnswers::of( $item ) as $stored ) {
			unset( $entries[ $stored->id ] );
		}

		if ( $this->is_editor ) {
			return $entries;
		}

		foreach ( Snapshot::about( $meta->path, $snapshot->public_answers() ) as $answer ) {
			if ( Answer::OMITTED !== $answer['outcome'] ) {
				$text = $snapshot->text( $answer );

				$entries[ "cwchoice-{$answer['path']}" ] = (object) array(
					'key'           => $answer['path'],
					'value'         => $text,
					'display_key'   => esc_html( $answer['label'] ),
					'display_value' => nl2br( esc_html( AnswerText::literal( $text ) ) ),
				);
			}
		}

		return $entries;
	}

	/** Nothing is indented in plain text. */
	public function name_host( mixed $item_id, WC_Order_Item $item, mixed $order, bool $is_plain = false ): void {
		$meta = ItemMeta::of( $item );

		if ( ! $is_plain || null === $meta || Group::HOST === $meta->path || ! $order instanceof WC_Order ) {
			return;
		}

		$host = $this->snapshots->items( $order )[ $meta->group ][ Group::HOST ] ?? null;

		if ( null !== $host ) {
			/* translators: %s: name of the product that the item was chosen for. */
			echo "\n- " . esc_html( sprintf( __( 'Part of: %s', 'casoware-custom-choices' ), $host->get_name() ) );
		}
	}

	public function enter_editor(): void {
		$this->is_editor = true;
	}

	public function leave_editor(): void {
		$this->is_editor = false;
	}

	public function enqueue(): void {
		wp_register_style( self::STYLE, false, array(), CWCHOICE_VERSION );

		if ( ! wp_style_is( self::STYLE ) ) {
			// The class counts more than once to win over the tables of themes.
			wp_add_inline_style( self::STYLE, '.cwchoice-part.cwchoice-part.cwchoice-part > td:first-child { padding-inline-start: 2.5em; }' );
			wp_enqueue_style( self::STYLE );
		}
	}

	public function email_styles( string $css ): string {
		// Many mail programs do not know logical properties. The class counts three times to win over the template.
		return $css . sprintf( "\n.cwchoice-part.cwchoice-part.cwchoice-part > td:first-child { padding-%s: 32px !important; }\n", is_rtl() ? 'right' : 'left' );
	}

	/** Whether the item belongs to a build and is not its main product. */
	public static function is_part( WC_Order_Item $item ): bool {
		$meta = ItemMeta::of( $item );

		return null !== $meta && Group::HOST !== $meta->path;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function line( WC_Order_Item $item ): ?array {
		$meta = ItemMeta::of( $item );

		return null === $meta ? null : $this->snapshots->of_item( $item )?->lines()[ $meta->path ] ?? null;
	}
}
