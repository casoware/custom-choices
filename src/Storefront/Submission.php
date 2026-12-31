<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use Casoware\CustomChoices\Quote\Preselection;
use Casoware\CustomChoices\Storefront\Fields\NumberFormat;
use stdClass;

/**
 * The fields of the form as a selection. It decides nothing: whatever it does not know goes into the selection as it
 * came, for the evaluation to refuse. assets/src/configurator/fields does the same in the browser.
 *
 * | Field                                               | Part of the selection                            |
 * |-----------------------------------------------------|--------------------------------------------------|
 * | `quantity`, `variation_id`, `attribute_*`            | of WooCommerce: host quantity, variation, attributes |
 * | `cwchoice[hostId]`, `cwchoice[definitionRevision]`   | the same                                         |
 * | `cwchoice[answers][node]`, `[answers][node][]`       | an answer; several of them                       |
 * | `cwchoice[numbers][node]`                            | a number as the shop writes them                 |
 * | `cwchoice[toggles][node]`                            | an answer that is 1 for true or 0 for false      |
 * | `cwchoice[bindingAttributes][path][axis]`            | the same                                         |
 * | `cwchoice[choices][path][product]`                   | a chosen product: `product` or `product:variation` |
 * | `cwchoice[choices][path][units]`                     | its units                                        |
 * | `cwchoice[choices][path][attributes][product][axis]` | its attributes                                   |
 * | `cwchoice[choices][path][independent]`               | 1 for true or 0 for false                        |
 * | `cwchoice[choices][path][answers]` and so on         | answers about it                                 |
 */
final readonly class Submission {
	private function __construct( private stdClass $selection ) {}

	/**
	 * @param array<mixed> $fields Of the request, without slashes.
	 */
	public static function from_fields( array $fields, NumberFormat $format = new NumberFormat() ): self {
		$given     = is_array( $fields['cwchoice'] ?? null ) ? $fields['cwchoice'] : array();
		$selection = array_diff_key( $given, array_flip( array( 'toggles', 'numbers', 'answers', 'bindingAttributes', 'choices' ) ) );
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
		$selection['answers']  = self::answers( $given, $format );
		$attributes            = array_filter( array_map( self::filled( ... ), self::map( $given['bindingAttributes'] ?? array() ) ), static fn( mixed $values ): bool => array() !== $values );

		if ( array() !== $attributes ) {
			$selection['bindingAttributes'] = (object) array_map( self::object( ... ), $attributes );
		}

		$selection['choices'] = array();

		foreach ( self::map( $given['choices'] ?? array() ) as $path => $choice ) {
			if ( ! is_array( $choice ) ) {
				$selection['choices'][] = $choice;
			} elseif ( '' !== ( $choice['product'] ?? '' ) ) {
				$selection['choices'][] = (object) self::choice( (string) $path, $choice, $format );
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

	/** Without a host, so that nobody takes it for a choice. */
	public static function none(): self {
		return new self( new stdClass() );
	}

	/**
	 * What is chosen when the form opens: what the merchant preselected, and what everybody has to take. Or none().
	 *
	 * @param list<array<string, mixed>> $controls Of the form.
	 */
	public static function of_defaults( int $product_id, string $revisions, array $controls ): self {
		return ( new self(
			(object) array(
				'hostId'             => $product_id,
				'quantity'           => 1,
				'definitionRevision' => $revisions,
				'answers'            => new stdClass(),
				'choices'            => array(),
			)
		) )->with_defaults( $controls ) ?? self::none();
	}

	/**
	 * The same with what is preselected in some questions, where they have no answer.
	 *
	 * @param list<array<string, mixed>> $controls Of the form, those questions.
	 * @return self|null Null when nothing is.
	 */
	public function with_defaults( array $controls ): ?self {
		$selection = Preselection::add( $this->selection, $controls );

		return null === $selection ? null : new self( $selection );
	}

	/** Whether every answer and every product of another one is still in this one. */
	public function contains( self $other ): bool {
		return array() === array_diff_assoc( $other->flat(), $this->flat() );
	}

	/**
	 * @return array<string, string> What was chosen as JSON, by its place.
	 */
	private function flat(): array {
		$choices = array_filter( (array) ( $this->selection->choices ?? array() ), static fn( mixed $choice ): bool => $choice instanceof stdClass );
		$found   = array();

		foreach ( array( '' => $this->selection ) + array_column( $choices, null, 'path' ) as $path => $part ) {
			foreach ( get_object_vars( $part ) as $name => $value ) {
				foreach ( 'answers' === $name && $value instanceof stdClass ? get_object_vars( $value ) : array( '' => $value ) as $node => $answer ) {
					if ( 'choices' !== $name ) {
						$found[ "$path $name $node" ] = (string) wp_json_encode( $answer );
					}
				}
			}
		}

		return $found;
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

	public function with_quantity( int $quantity ): self {
		$selection           = clone $this->selection;
		$selection->quantity = $quantity;

		return new self( $selection );
	}

	/** For another choice of the variation. */
	public function without_variation(): self {
		$selection = clone $this->selection;
		unset( $selection->variationId, $selection->attributes );

		return new self( $selection );
	}

	/**
	 * @param string|null $option The only one to take out of several; null for the whole answer.
	 */
	public function without_answer( string $path, ?string $option = null ): self {
		$copy    = self::from_json( $this->json() );
		$slash   = strrpos( $path, '/' );
		$answers = false === $slash ? $copy->selection->answers ?? null : $copy->choice_at( substr( $path, 0, $slash ) )->answers ?? null;
		$node    = false === $slash ? $path : substr( $path, $slash + 1 );

		if ( $answers instanceof stdClass && isset( $answers->{$node} ) ) {
			$left = null === $option ? array() : array_values( array_diff( array_filter( (array) $answers->{$node}, is_string( ... ) ), array( $option ) ) );

			if ( array() === $left ) {
				unset( $answers->{$node} );
			} else {
				$answers->{$node} = $left;
			}
		}

		return $copy;
	}

	/**
	 * @param string $path Of a chosen product, or of a slot for all products in it.
	 */
	public function without_choices( string $path ): self {
		$copy = self::from_json( $this->json() );
		$gone = array_keys( $copy->choices( $path ) );

		$copy->selection->choices = array_values( array_filter( (array) ( $copy->selection->choices ?? array() ), static fn( mixed $choice ): bool => ! in_array( $choice->path ?? null, $gone, true ) ) );

		return $copy;
	}

	/**
	 * With another number of units of a chosen product.
	 *
	 * @param string $path Of that product.
	 */
	public function with_units( string $path, int $units ): self {
		$copy   = self::from_json( $this->json() );
		$choice = $copy->choice_at( $path );

		if ( null !== $choice ) {
			$choice->units = $units;
		}

		return $copy;
	}

	/**
	 * What was chosen for the products that answers add: only of these.
	 *
	 * @param list<string> $paths Of the products.
	 */
	public function with_attributes_of( array $paths ): self {
		$copy  = self::from_json( $this->json() );
		$given = (array) ( $copy->selection->bindingAttributes ?? array() );
		$left  = array_intersect_key( $given, array_flip( $paths ) );

		unset( $copy->selection->bindingAttributes );

		if ( array() !== $left ) {
			$copy->selection->bindingAttributes = (object) $left;
		}

		return $copy;
	}

	/**
	 * @return array<string, list<string>> Axes by path of the product.
	 */
	public function attributes_of_answers(): array {
		$given = array_filter( (array) ( $this->selection->bindingAttributes ?? array() ), static fn( mixed $values ): bool => $values instanceof stdClass );

		return array_map( static fn( stdClass $values ): array => array_map( strval( ... ), array_keys( get_object_vars( $values ) ) ), $given );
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

	/**
	 * What a position in the selection is about, as the evaluation names it: `answers/{node}`, `choices/{index}/path`,
	 * `choices/{index}/answers/{node}` or `bindingAttributes/{path}`.
	 *
	 * @return array{string, string} `answer`, `choice` or `binding`, and the path of it.
	 */
	public function path_at( string $position ): array {
		list( $part, $rest ) = explode( '/', $position, 2 ) + array( '', '' );

		if ( 'choices' !== $part ) {
			return array( 'bindingAttributes' === $part ? 'binding' : 'answer', $rest );
		}

		list( $index, $rest ) = explode( '/', $rest, 2 ) + array( '', '' );
		$choice               = $this->selection->choices[ (int) $index ]->path ?? '';

		return 'path' === $rest ? array( 'choice', $choice ) : array( 'answer', $choice . substr( $rest, strlen( 'answers' ) ) );
	}

	private function choice_at( string $path ): ?stdClass {
		return $this->choices( $path )[ $path ] ?? null;
	}

	/**
	 * @param array<mixed> $given
	 * @return array<string, mixed>
	 */
	private static function choice( string $path, array $given, NumberFormat $format ): array {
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
		$answers         = self::answers( $given, $format );

		if ( array() !== $attributes ) {
			$choice['attributes'] = self::object( $attributes );
		}

		if ( isset( $given['independent'] ) ) {
			$choice['independent'] = self::boolean( $given['independent'] );
		}

		if ( array() !== (array) $answers ) {
			$choice['answers'] = $answers;
		}

		return $choice + array_diff_key( $given, array_flip( array( 'product', 'units', 'attributes', 'independent', 'answers', 'toggles', 'numbers' ) ) );
	}

	/**
	 * @param array<mixed> $given
	 */
	private static function answers( array $given, NumberFormat $format ): object {
		$numbers = array_map( static fn( mixed $value ): mixed => is_string( $value ) ? $format->read( $value ) : $value, self::map( $given['numbers'] ?? array() ) );
		$answers = self::filled( self::map( $given['answers'] ?? array() ) ) + array_map( self::boolean( ... ), self::map( $given['toggles'] ?? array() ) ) + self::filled( $numbers );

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
