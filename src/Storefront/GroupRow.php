<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use Casoware\CustomChoices\Cart\AnswerText;
use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Cart\GroupCart;
use Casoware\CustomChoices\Cart\GroupState;
use Casoware\CustomChoices\Quote\OfferedProducts;
use Casoware\CustomChoices\Quote\PriceText;

/**
 * What the cart says about one row of a group. The text is plain: whoever prints it escapes it.
 */
final readonly class GroupRow {
	private function __construct(
		public Group $group,
		public string $path,
	) {}

	/**
	 * @param mixed $row Of the cart.
	 * @return self|null Null for an ordinary row.
	 */
	public static function of( GroupCart $groups, mixed $row ): ?self {
		if ( ! is_array( $row ) || ! isset( $row['cwchoice'], $row['key'] ) || null === WC()->cart ) {
			return null;
		}

		foreach ( $groups->groups() as $group ) {
			if ( isset( $group->paths[ $row['key'] ] ) ) {
				return new self( $group, $group->paths[ $row['key'] ] );
			}
		}

		return null;
	}

	/** The same for every copy of the row in this request. */
	public function id(): string {
		return "{$this->group->id}/{$this->path}";
	}

	public function is_host(): bool {
		return Group::HOST === $this->path;
	}

	/** The name of the main product that a part belongs to; empty for the main product and when it is missing. */
	public function belongs_to(): string {
		return $this->is_host() || null === $this->group->host_key ? '' : wp_strip_all_tags( WC()->cart->get_cart_item( $this->group->host_key )['data']->get_name() );
	}

	/** The choice that a part was made in, when the same product is in the group more than once. Empty otherwise. */
	public function use(): string {
		$plan = $this->group->assessment?->offer?->plan;
		$line = $this->is_host() ? null : $plan?->line( $this->path );

		// A plan with an issue has no lines.
		if ( null === $line && ! $this->is_host() && null !== $plan ) {
			$products = array_map( static fn( string $key ): int => WC()->cart->get_cart_item( $key )['data']->get_id(), array_flip( $this->group->paths ) );

			return count( array_keys( $products, $products[ $this->path ], true ) ) > 1 ? OfferedProducts::control_of( $this->path, $plan )->label ?? '' : '';
		}

		foreach ( null === $line ? array() : $plan->lines as $other ) {
			if ( $other->path !== $line->path && $other->product->concrete_id() === $line->product->concrete_id() ) {
				return $line->label;
			}
		}

		return '';
	}

	/**
	 * What the shopper answered about the product of the row.
	 *
	 * @return array<string, array{label: string, text: string}> By path.
	 */
	public function answers(): array {
		$answers = array();

		foreach ( $this->group->answers( $this->path ) as $answer ) {
			$text = AnswerText::of( $answer, get_woocommerce_currency(), null );

			if ( '' !== $text ) {
				$answers[ $answer['path'] ] = array(
					'label' => $answer['label'],
					'text'  => $text,
				);
			}
		}

		return $answers;
	}

	/** What all rows of the group cost together, as the cart shows its prices. Empty when the main product is alone. */
	public function total(): string {
		$total = 0.0;

		foreach ( array_keys( $this->group->paths ) as $key ) {
			$row    = WC()->cart->get_cart_item( (string) $key );
			$total += (float) ( $row['line_subtotal'] ?? 0 ) + ( WC()->cart->display_prices_including_tax() ? (float) ( $row['line_subtotal_tax'] ?? 0 ) : 0 );
		}

		return count( $this->group->paths ) > 1 ? self::write( $total ) : '';
	}

	/** Why the group cannot be paid for as it is, for the main product. Empty when it can. */
	public function problem(): string {
		return $this->is_host() || null === $this->group->host_key ? (string) $this->group->assessment?->explanation() : '';
	}

	/** What the group would cost, when all that is wrong is its price. */
	public function new_price(): string {
		$plan = GroupState::Changed === $this->group->state() ? $this->group->assessment?->offer?->plan : null;

		if ( null === $plan || ! $this->is_host() ) {
			return '';
		}

		$text  = new PriceText( $plan->prices->decimals, 'cart' );
		$total = 0;

		foreach ( $plan->lines as $line ) {
			$total += $line->independent ? 0 : $text->displayed( $line->amount, $line->product->concrete_id() );
		}

		return $text->write( $total );
	}

	private static function write( float $amount ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES, 'UTF-8' );
	}
}
