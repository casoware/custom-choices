<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use Casoware\CustomChoices\Cart\AnswerText;
use Casoware\CustomChoices\Cart\ChosenAttributes;
use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Cart\GroupCart;
use Casoware\CustomChoices\Cart\GroupState;
use Casoware\CustomChoices\Quote\ChoiceText;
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

	/** Whether another row shows it as one of its choices. Then shoppers do not see this one. */
	public function is_choice(): bool {
		return null !== $this->group->shown_in( $this->path );
	}

	/** Cart key of the row that shows it as a choice; empty for a row of its own. */
	public function shown_in(): string {
		return $this->is_choice() ? (string) array_search( $this->group->shown_in( $this->path ), $this->group->paths, true ) : '';
	}

	/**
	 * The parts that this row shows as its choices.
	 *
	 * @return array<string, string> Path by cart key.
	 */
	public function choices(): array {
		return array_filter( $this->group->paths, fn( string $path ): bool => $this->group->shown_in( $path ) === $this->path );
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
	 * What the shopper calls the product of the row when another row shows it, such as "Color: Red". Empty when nobody
	 * knows it.
	 */
	public function choice_text(): string {
		return $this->is_choice() ? ChoiceText::of( $this->path, $this->group->assessment?->offer?->plan )?->text() ?? '' : '';
	}

	/**
	 * What the shopper answered about the product of the row, with what comes with the answers: the attributes that were
	 * chosen, and the price that is there once for all units.
	 *
	 * @return list<array{label: string, text: string}>
	 */
	public function answers(): array {
		$plan    = $this->group->assessment?->offer?->plan;
		$choices = $this->choices();
		$answers = array();
		$chosen  = array();
		$once    = array();

		foreach ( array( $this->path, ...array_values( $choices ) ) as $owner ) {
			foreach ( $this->group->answers( $owner ) as $answer ) {
				$text = AnswerText::of( $answer, get_woocommerce_currency(), null );

				if ( '' !== $text ) {
					$answers[ $answer['path'] ] = array(
						'label' => $answer['label'],
						'text'  => $text,
					);
				}
			}
		}

		foreach ( $choices as $key => $path ) {
			$question = ChoiceText::control_of( $path, $plan );

			if ( null === $question ) {
				continue;
			}

			// A private answer is not told, only that something is in the price because of it.
			if ( ! isset( $answers[ $question->path ] ) ) {
				$answers[ $question->path ] = array(
					'label' => $question->label,
					'text'  => __( 'Yes', 'casoware-custom-choices' ),
				);
			} else {
				$chosen[ $question->path ] = array( ...$chosen[ $question->path ] ?? array(), ...ChosenAttributes::of( $this->group->selection, $path, (int) WC()->cart->get_cart_item( $key )['product_id'] ) );
			}

			$once[ $question->path ] = ( $once[ $question->path ] ?? 0 ) + ( RowPrice::of( $this )->once[ $path ] ?? 0 );
		}

		foreach ( array_filter( $once ) as $question => $amount ) {
			/* translators: 1: an answer, 2: price that is charged once, whatever the quantity is. */
			$answers[ $question ]['text'] = sprintf( __( '%1$s (%2$s once)', 'casoware-custom-choices' ), $answers[ $question ]['text'], self::write( $amount ) );
		}

		return array_merge( ...array_map( static fn( string $question, array $answer ): array => array( $answer, ...$chosen[ $question ] ?? array() ), array_map( strval( ... ), array_keys( $answers ) ), $answers ) );
	}

	/** What all rows of the group cost together, as the cart shows its prices. Empty when the shopper sees only one. */
	public function total(): string {
		$total = 0.0;

		foreach ( array_keys( $this->group->paths ) as $key ) {
			$row    = WC()->cart->get_cart_item( (string) $key );
			$total += (float) ( $row['line_subtotal'] ?? 0 ) + ( WC()->cart->display_prices_including_tax() ? (float) ( $row['line_subtotal_tax'] ?? 0 ) : 0 );
		}

		return array() === array_filter( $this->group->paths, fn( string $path ): bool => Group::HOST !== $path && null === $this->group->shown_in( $path ) ) ? '' : self::write( $total );
	}

	/** Why the group cannot be paid for as it is, for the main product. Empty when it can. */
	public function problem(): string {
		return $this->is_host() || null === $this->group->host_key ? implode( ' ', array_filter( array( (string) $this->group->assessment?->explanation(), ...$this->new_choice_prices() ) ) ) : '';
	}

	/**
	 * Which choices without a row of their own cost something else now, when that is what is wrong.
	 *
	 * @return list<string>
	 */
	private function new_choice_prices(): array {
		$plan = 'quote_changed' === $this->group->assessment?->reason?->code() ? $this->group->assessment->offer?->plan : null;

		if ( null === $plan ) {
			return array();
		}

		$text  = new PriceText( $plan->prices->decimals, 'cart' );
		$texts = array();
		$more  = array();

		foreach ( $plan->lines as $line ) {
			$before = $this->group->amounts[ $line->path ] ?? null;

			if ( null !== $before && $before !== $line->amount && null !== $this->group->shown_in( $line->path ) ) {
				$amounts = array_map( static fn( int $amount ): int => $text->displayed( $amount, $line->product->concrete_id() ), array( $line->amount, $before ) );
				$name    = ChoiceText::of( $line->path, $plan )?->text() ?? $line->label;

				if ( null !== ChoiceText::control_of( $line->path, $plan )?->reference ) {
					$more[ $name ] = ( $more[ $name ] ?? 0 ) + $amounts[0] - $amounts[1];
					continue;
				}

				/* translators: 1: name of a product, 2: price now, 3: price in an earlier order. */
				$texts[] = sprintf( __( '%1$s: %2$s instead of %3$s', 'casoware-custom-choices' ), $name, ...array_map( $text->write( ... ), $amounts ) );
			}
		}

		foreach ( array_filter( $more ) as $name => $amount ) {
			$texts[] = $text->changed( (string) $name, $amount );
		}

		return $texts;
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
