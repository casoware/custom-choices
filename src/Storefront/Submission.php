<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use stdClass;

/**
 * The fields of the form as a selection. It decides nothing: whatever it does not know goes into the selection as it
 * came, for the evaluation to refuse. fields.ts does the same in the browser.
 *
 * | Field                                               | Part of the selection                            |
 * |-----------------------------------------------------|--------------------------------------------------|
 * | `quantity`, `variation_id`, `attribute_*`            | of WooCommerce: host quantity, variation, attributes |
 * | `cwchoice[hostId]`, `cwchoice[definitionRevision]`   | the same                                         |
 * | `cwchoice[answers][node]`                            | an answer                                        |
 * | `cwchoice[toggles][node]`                            | an answer that is 1 for true or 0 for false      |
 * | `cwchoice[bindingAttributes][path][axis]`            | the same                                         |
 * | `cwchoice[choices][path][product]`                   | a chosen product: `product` or `product:variation` |
 * | `cwchoice[choices][path][units]`                     | its units                                        |
 * | `cwchoice[choices][path][attributes][product][axis]` | its attributes                                   |
 * | `cwchoice[choices][path][independent]`               | 1 for true or 0 for false                        |
 * | `cwchoice[choices][path][answers]`, `[toggles]`      | answers about it                                 |
 */
final readonly class Submission {
	private function __construct( private stdClass $selection ) {}

	/**
	 * @param array<mixed> $fields Of the request, without slashes.
	 */
	public static function from_fields( array $fields ): self {
		$given     = is_array( $fields['cwchoice'] ?? null ) ? $fields['cwchoice'] : array();
		$selection = array_diff_key( $given, array_flip( array( 'toggles', 'answers', 'bindingAttributes', 'choices' ) ) );
		$host      = array();

		foreach ( $fields as $name => $value ) {
			if ( str_starts_with( (string) $name, 'attribute_' ) && '' !== $value ) {
				$host[ substr( (string) $name, strlen( 'attribute_' ) ) ] = $value;
			}
		}

		if ( isset( $selection['hostId'] ) ) {
			$selection['hostId'] = self::integer( $selection['hostId'] );
		}

		if ( ! in_array( $fields['variation_id'] ?? '', array( '', '0' ), true ) ) {
			$selection['variationId'] = self::integer( $fields['variation_id'] );
		}

		if ( array() !== $host ) {
			$selection['attributes'] = (object) $host;
		}

		$selection['quantity'] = self::integer( in_array( $fields['quantity'] ?? '', array( '' ), true ) ? '1' : $fields['quantity'] );
		$selection['answers']  = self::answers( $given );
		$attributes            = array_filter( array_map( self::filled( ... ), self::map( $given['bindingAttributes'] ?? array() ) ), static fn( mixed $values ): bool => array() !== $values );

		if ( array() !== $attributes ) {
			$selection['bindingAttributes'] = (object) array_map( self::object( ... ), $attributes );
		}

		$selection['choices'] = array();

		foreach ( self::map( $given['choices'] ?? array() ) as $path => $choice ) {
			if ( ! is_array( $choice ) ) {
				$selection['choices'][] = $choice;
			} elseif ( '' !== ( $choice['product'] ?? '' ) ) {
				$selection['choices'][] = (object) self::choice( (string) $path, $choice );
			}
		}

		return new self( (object) $selection );
	}

	/**
	 * @param string $json A selection that was read before.
	 */
	public static function from_json( string $json ): self {
		$selection = json_decode( $json );

		return new self( $selection instanceof stdClass ? $selection : new stdClass() );
	}

	public static function none(): self {
		return new self( new stdClass() );
	}

	public function json(): string {
		return (string) wp_json_encode( $this->selection, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	public function host_id(): int {
		return is_int( $this->selection->hostId ?? null ) ? $this->selection->hostId : 0;
	}

	public function variation_id(): ?int {
		return is_int( $this->selection->variationId ?? null ) ? $this->selection->variationId : null;
	}

	public function with_variation( int $variation_id ): self {
		$selection              = clone $this->selection;
		$selection->variationId = $variation_id;

		return new self( $selection );
	}

	/** As it was entered, also when it is no number. */
	public function quantity(): int|string {
		$quantity = $this->selection->quantity ?? 1;

		return is_int( $quantity ) || is_string( $quantity ) ? $quantity : 1;
	}

	/**
	 * Of the host.
	 *
	 * @return array<string, string> By axis.
	 */
	public function attributes(): array {
		return array_filter( (array) ( $this->selection->attributes ?? array() ), is_string( ... ) );
	}

	/**
	 * @param string $path Of the question.
	 * @return mixed Null when there is no answer.
	 */
	public function answer( string $path ): mixed {
		$slash   = strrpos( $path, '/' );
		$answers = false === $slash ? $this->selection->answers ?? null : $this->choice_at( substr( $path, 0, $slash ) )->answers ?? null;
		$node    = false === $slash ? $path : substr( $path, $slash + 1 );

		return $answers instanceof stdClass ? $answers->{$node} ?? null : null;
	}

	/**
	 * What was chosen for a product that an option or a toggle adds.
	 *
	 * @param string $path Of that product.
	 */
	public function binding_attribute( string $path, string $axis ): string {
		$value = $this->selection->bindingAttributes->{$path}->{$axis} ?? '';

		return is_string( $value ) ? $value : '';
	}

	/**
	 * The products chosen in a slot, which can hold several.
	 *
	 * @param string $slot Path of the slot.
	 * @return array<string, stdClass> By path.
	 */
	public function choices( string $slot ): array {
		$found   = array();
		$choices = $this->selection->choices ?? null;

		foreach ( is_array( $choices ) ? $choices : array() as $choice ) {
			$path = $choice instanceof stdClass && is_string( $choice->path ?? null ) ? $choice->path : '';

			if ( $path === $slot || str_starts_with( $path, "$slot/" ) ) {
				$found[ $path ] = $choice;
			}
		}

		return $found;
	}

	private function choice_at( string $path ): ?stdClass {
		return $this->choices( $path )[ $path ] ?? null;
	}

	/**
	 * @param array<mixed> $given
	 * @return array<string, mixed>
	 */
	private static function choice( string $path, array $given ): array {
		list( $product, $variation ) = array( ...explode( ':', is_string( $given['product'] ) ? $given['product'] : 'none', 2 ), null );

		$key    = $given['product'];
		$choice = array(
			'path'      => $path,
			'productId' => self::integer( $product ),
		);

		if ( null !== $variation ) {
			$choice['variationId'] = self::integer( $variation );
		}

		$choice['units'] = self::integer( $given['units'] ?? '1' );
		$attributes      = self::filled( is_string( $key ) && is_array( $given['attributes'] ?? null ) ? $given['attributes'][ $key ] ?? array() : array() );
		$answers         = self::answers( $given );

		if ( array() !== $attributes ) {
			$choice['attributes'] = self::object( $attributes );
		}

		if ( isset( $given['independent'] ) ) {
			$choice['independent'] = self::boolean( $given['independent'] );
		}

		if ( array() !== (array) $answers ) {
			$choice['answers'] = $answers;
		}

		return $choice + array_diff_key( $given, array_flip( array( 'product', 'units', 'attributes', 'independent', 'answers', 'toggles' ) ) );
	}

	/**
	 * @param array<mixed> $given
	 */
	private static function answers( array $given ): object {
		$answers = self::filled( self::map( $given['answers'] ?? array() ) ) + array_map( self::boolean( ... ), self::map( $given['toggles'] ?? array() ) );

		return (object) array_map( static fn( mixed $answer ): mixed => is_array( $answer ) && array_is_list( $answer ) ? $answer : self::object( $answer ), $answers );
	}

	/**
	 * @return array<mixed>
	 */
	private static function map( mixed $value ): array {
		return is_array( $value ) ? $value : array( 'value' => $value );
	}

	/** Without what was left empty. */
	private static function filled( mixed $values ): mixed {
		return is_array( $values ) ? array_filter( $values, static fn( mixed $value ): bool => '' !== $value ) : $values;
	}

	private static function object( mixed $value ): mixed {
		return is_array( $value ) ? (object) $value : $value;
	}

	private static function boolean( mixed $value ): mixed {
		return match ( $value ) {
			'1'     => true,
			'0'     => false,
			default => $value,
		};
	}

	private static function integer( mixed $value ): mixed {
		return is_string( $value ) && 1 === preg_match( '/^(0|[1-9][0-9]{0,14})$/D', $value ) ? (int) $value : $value;
	}
}
