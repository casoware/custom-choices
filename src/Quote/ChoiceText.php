<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

use Casoware\CustomChoices\Engine\Plan;
use Casoware\CustomChoices\Engine\Plan\Answer;
use Casoware\CustomChoices\Engine\Plan\ControlView;

/**
 * What the shopper calls a product that an answer adds: by the question and the answer, never by the name of the
 * product. Whoever prints it escapes it.
 */
final readonly class ChoiceText {
	/**
	 * @param string $id       The same for every product that comes with this answer.
	 * @param string $question Label of the control.
	 * @param string $answer   The chosen option, or the number that was entered. Empty when the question says it all, such
	 *                         as "Gift wrap", and for a private answer.
	 * @param string $control  Path of the question.
	 * @param bool   $has_prices Whether an option of the question costs something. Then the form shows an amount at each.
	 */
	private function __construct(
		public string $id,
		public string $question,
		public string $answer,
		public string $control,
		public bool $has_prices,
	) {}

	/**
	 * @param string $path Of the product.
	 * @return self|null Null for the main product, for one that was picked from a list, and when nobody knows it.
	 */
	public static function of( string $path, ?Plan $plan ): ?self {
		$control = self::control_of( $path, $plan );

		if ( null === $control ) {
			return null;
		}

		$given = self::given( $control, $plan );

		if ( null === $given || $given->is_private ) {
			return self::about( $control );
		}

		foreach ( $control->details['options'] ?? array() as $option ) {
			if ( in_array( $option['id'], (array) $given->value, true ) && in_array( $path, self::paths( $control, $option['products'] ), true ) ) {
				return self::about( $control, $option );
			}
		}

		return self::about( $control, answer: 'number' === $control->type && is_string( $given->value ) ? str_replace( '.', wc_get_price_decimal_separator(), $given->value ) : '' );
	}

	/**
	 * The same for the answer to a question that takes one option, also when that adds no product.
	 *
	 * @return self|null Null without an answer.
	 */
	public static function of_answer( ControlView $control, Plan $plan ): ?self {
		$given = self::given( $control, $plan );

		foreach ( $control->details['options'] ?? array() as $option ) {
			if ( in_array( $option['id'], (array) $given?->value, true ) ) {
				return self::about( $control, true === $given?->is_private ? null : $option );
			}
		}

		return null;
	}

	/** The question whose answer adds a product. */
	public static function control_of( string $path, ?Plan $plan ): ?ControlView {
		foreach ( $plan->controls ?? array() as $control ) {
			$is_list  = in_array( $control->kind, OfferedProducts::LISTS, true );
			$products = array_merge( $is_list ? array() : $control->details['products'] ?? array(), ...array_column( $control->details['options'] ?? array(), 'products' ) );

			if ( in_array( $path, self::paths( $control, $products ), true ) ) {
				return $control;
			}
		}

		return null;
	}

	private static function given( ControlView $control, ?Plan $plan ): ?Answer {
		return array_values( array_filter( $plan->answers ?? array(), static fn( Answer $answer ): bool => $control->path === $answer->path ) )[0] ?? null;
	}

	/**
	 * @param array<string, mixed>|null $option The chosen one, when it may be told.
	 */
	private static function about( ControlView $control, ?array $option = null, string $answer = '' ): self {
		$has_prices = array() !== array_filter( array_column( array_merge( ...array_column( $control->details['options'] ?? array(), 'products' ) ), 'unitAmount' ) );

		return new self( null === $option ? $control->path : "$control->path {$option['id']}", $control->label, $option['label'] ?? $answer, $control->path, $has_prices );
	}

	/** Both in one text. */
	public function text(): string {
		/* translators: 1: a question, 2: the answer. */
		return in_array( $this->answer, array( '', $this->question ), true ) ? $this->question : sprintf( __( '%1$s: %2$s', 'casoware-custom-choices' ), $this->question, $this->answer );
	}

	/** The choice where nothing else says which product it belongs to. */
	public static function with_product( string $product, string $choice ): string {
		/* translators: 1: name of the main product, 2: a choice that was made for it, such as "Color: Red". */
		return '' === $product ? $choice : sprintf( __( '%1$s (%2$s)', 'casoware-custom-choices' ), $product, $choice );
	}

	/**
	 * @param list<array<string, mixed>> $products That the answers of a control add.
	 * @return list<string>
	 */
	private static function paths( ControlView $control, array $products ): array {
		$scope = substr( $control->path, 0, (int) strrpos( "/$control->path", '/' ) );

		return array_map( static fn( array $product ): string => $scope . $product['role'], $products );
	}
}
