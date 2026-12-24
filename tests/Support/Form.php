<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Support;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use stdClass;

/** The add form of a product page, as a browser without JavaScript reads and sends it. */
final readonly class Form {
	private function __construct( private DOMXPath $page ) {}

	public static function read( string $html ): self {
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="UTF-8">' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$page = new DOMXPath( $document );

		if ( 0 === $page->query( '//form[contains(@class, "cart")]' )->length ) {
			throw new RuntimeException( 'The page has no add form.' );
		}

		return new self( $page );
	}

	/**
	 * What the form sends right now: nothing that is disabled, unchecked, or a button.
	 *
	 * @return array<string, mixed> Nested as PHP reads them.
	 */
	public function fields(): array {
		$pairs = array();

		foreach ( $this->page->query( '(//form[contains(@class, "cart")])[1]//*[(self::input or self::select or self::textarea) and @name and not(@disabled) and not(ancestor::fieldset[@disabled])]' ) as $control ) {
			if ( ! $control instanceof DOMElement || ( in_array( $control->getAttribute( 'type' ), array( 'checkbox', 'radio' ), true ) && ! $control->hasAttribute( 'checked' ) ) ) {
				continue;
			}

			$value = $control->getAttribute( 'value' );

			if ( 'select' === $control->nodeName ) {
				$chosen = $this->page->query( './/option[@selected]', $control )->item( 0 ) ?? $this->page->query( './/option', $control )->item( 0 );
				$value  = $chosen instanceof DOMElement ? $chosen->getAttribute( 'value' ) : '';
			}

			$pairs[] = rawurlencode( $control->getAttribute( 'name' ) ) . '=' . rawurlencode( $value );
		}

		parse_str( implode( '&', $pairs ), $fields );

		return $fields;
	}

	/**
	 * What the page says is wrong.
	 *
	 * @return list<string>
	 */
	public function errors(): array {
		return $this->texts( '//*[@data-cwchoice-messages]//li' );
	}

	/**
	 * @return list<string>
	 */
	public function texts( string $path ): array {
		return array_map( static fn( object $node ): string => trim( (string) preg_replace( '/\s+/u', ' ', $node->textContent ) ), iterator_to_array( $this->page->query( $path ), false ) );
	}

	/**
	 * A selection as the fields of the form.
	 *
	 * @return array<string, mixed>
	 */
	public static function fields_of( stdClass $selection ): array {
		$fields = array();

		foreach ( get_object_vars( $selection ) as $name => $value ) {
			if ( 'variationId' === $name ) {
				$fields['variation_id'] = (string) $value;
			} elseif ( 'quantity' === $name ) {
				$fields['quantity'] = (string) $value;
			} elseif ( 'attributes' === $name ) {
				foreach ( get_object_vars( $value ) as $axis => $term ) {
					$fields[ "attribute_$axis" ] = $term;
				}
			} elseif ( 'answers' === $name ) {
				$fields['cwchoice'] = array_merge( $fields['cwchoice'] ?? array(), self::answers( $value ) );
			} elseif ( 'choices' === $name ) {
				foreach ( $value as $choice ) {
					$fields['cwchoice']['choices'][ $choice->path ] = self::choice( $choice );
				}
			} else {
				$fields['cwchoice'][ $name ] = self::text( $value );
			}
		}

		return $fields;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function choice( stdClass $choice ): array {
		$product = $choice->productId . ( isset( $choice->variationId ) ? ":{$choice->variationId}" : '' );
		$fields  = array( 'product' => $product );

		foreach ( array_diff_key( get_object_vars( $choice ), array_flip( array( 'path', 'productId', 'variationId' ) ) ) as $name => $value ) {
			$fields += match ( $name ) {
				'attributes' => array( 'attributes' => array( $product => get_object_vars( $value ) ) ),
				'answers'    => self::answers( $value ),
				default      => array( $name => self::text( $value ) ),
			};
		}

		return $fields;
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private static function answers( stdClass $answers ): array {
		$all     = get_object_vars( $answers );
		$toggles = array_filter( $all, is_bool( ... ) );

		return array_filter(
			array(
				'answers' => array_map( self::text( ... ), array_diff_key( $all, $toggles ) ),
				'toggles' => array_map( self::text( ... ), $toggles ),
			)
		);
	}

	private static function text( mixed $value ): mixed {
		return match ( true ) {
			is_bool( $value )           => $value ? '1' : '0',
			$value instanceof stdClass  => array_map( self::text( ... ), get_object_vars( $value ) ),
			is_array( $value )          => array_map( self::text( ... ), $value ),
			default                     => (string) $value,
		};
	}
}
