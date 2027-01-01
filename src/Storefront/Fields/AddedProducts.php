<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront\Fields;

use Casoware\CustomChoices\Quote\OfferedProducts;
use Casoware\CustomChoices\Quote\PriceText;
use Casoware\CustomChoices\Storefront\Submission;
use WC_Product;
use WP_Term;

/**
 * The products that come with an answer: what they add to the price, whether they can be had, and which of their
 * attributes the shopper still has to choose.
 *
 * @phpstan-type Ask array{id: string, name: string, label: string, product: string, chosen: bool, value: string, values: list<array{value: string, label: string}>}
 */
final readonly class AddedProducts {
	public function __construct( private PriceText $prices ) {}

	/**
	 * Empty when the answer adds no product, or when the price is not known yet.
	 *
	 * @param list<array<string, mixed>> $products
	 */
	public function price( array $products ): string {
		$amounts = $this->amounts( $products );

		return null === $amounts || array() === $products ? '' : $this->write( $amounts, $this->prices->extra( 0 ) );
	}

	/**
	 * The shopper decides the amount, so nobody knows it in advance, but how often it is charged.
	 *
	 * @param list<array<string, mixed>> $products
	 */
	public static function of_amount( array $products ): string {
		return in_array( 'group', array_column( $products, 'per' ), true ) ? __( 'charged once', 'casoware-custom-choices' ) : '';
	}

	/**
	 * What each option of one question adds. As soon as one of them costs something, those that cost nothing say so in the
	 * same form. When none does, there is nothing to compare.
	 *
	 * @param array<string, list<array<string, mixed>>> $options   Products of each option, by its ID.
	 * @param string|null                               $reference Option that the amounts are relative to. Null for the
	 *                                                             price of the main product.
	 * @return array<string, string>
	 */
	public function prices( array $options, ?string $reference ): array {
		$amounts = array_map( $this->amounts( ... ), $options );
		$nothing = array() === array_filter( $amounts ) ? '' : $this->prices->plus( 0 );

		// Such a question has no amounts that are there once, see FieldNode::is_comparable().
		if ( '' !== $nothing && isset( $amounts[ $reference ?? '' ] ) ) {
			return array_map( fn( ?array $of_option ): string => null === $of_option ? '' : $this->prices->plus( array_sum( $of_option ) - array_sum( $amounts[ $reference ] ) ), $amounts );
		}

		return array_map( fn( ?array $of_option ): string => null === $of_option ? '' : $this->write( $of_option, $nothing ), $amounts );
	}

	/**
	 * @param list<array<string, mixed>> $products
	 * @return array<string, int>|null As displayed, by what they are charged for, without zeros. Null when one is not known.
	 */
	private function amounts( array $products ): ?array {
		$amounts = array();

		foreach ( $products as $product ) {
			if ( null === $product['unitAmount'] ) {
				return null;
			}

			// Each product can have a tax rate of its own.
			$amount = $this->prices->displayed( $product['unitAmount'] * $product['count'], $product['variationId'] ?? $product['productId'] );

			$amounts[ $product['per'] ] = ( $amounts[ $product['per'] ] ?? 0 ) + $amount;
		}

		return array_filter( $amounts );
	}

	/**
	 * @param array<string, int> $amounts See amounts().
	 * @param string             $nothing Without any.
	 */
	private function write( array $amounts, string $nothing ): string {
		$parts = array();

		foreach ( $amounts as $per => $amount ) {
			$parts[] = match ( $per ) {
				/* translators: %s: price that is charged once, whatever the quantity is. */
				'group'  => sprintf( __( '%s once', 'casoware-custom-choices' ), $this->prices->extra( $amount ) ),
				/* translators: %s: price of one unit. */
				'answer' => sprintf( __( '%s each', 'casoware-custom-choices' ), $this->prices->extra( $amount ) ),
				default  => $this->prices->extra( $amount ),
			};
		}

		return array() === $parts ? $nothing : implode( ', ', $parts );
	}

	/**
	 * @param list<array<string, mixed>> $products
	 */
	public static function are_available( array $products ): bool {
		return ! in_array( false, array_column( $products, 'available' ), true );
	}

	/**
	 * @param string                     $reason   Of a rule.
	 * @param list<array<string, mixed>> $products
	 */
	public static function reason( string $reason, array $products ): string {
		if ( '' !== $reason || self::are_available( $products ) ) {
			return $reason;
		}

		foreach ( $products as $product ) {
			// The stock is not told of a product that is not published or cannot be sold.
			if ( ! $product['available'] && ! OfferedProducts::is_out_of_stock( $product ) ) {
				return __( 'not available', 'casoware-custom-choices' );
			}
		}

		return __( 'out of stock', 'casoware-custom-choices' );
	}

	/**
	 * Attributes that the products of an answer leave open.
	 *
	 * @param string                     $scope     Path of the product that the question is about with a slash, or empty.
	 * @param string                     $id        Of the elements, as far as they belong to this answer.
	 * @param list<array<string, mixed>> $products
	 * @param bool                       $is_chosen Whether the answer is the current one.
	 * @return list<Ask>
	 */
	public static function asks( string $scope, string $id, array $products, bool $is_chosen, Submission $values ): array {
		$asks = array();

		foreach ( $products as $product ) {
			$path = $scope . $product['role'];
			array_push( $asks, ...self::of_product( "cwchoice[bindingAttributes][$path]", "$id-{$product['role']}", $product, $is_chosen, static fn( string $axis ): string => $values->binding_attribute( $path, $axis ) ) );
		}

		return $asks;
	}

	/**
	 * @param array<string, mixed>     $product
	 * @param callable(string): string $value   By axis.
	 * @return list<Ask>
	 */
	public static function of_product( string $name, string $id, array $product, bool $is_chosen, callable $value ): array {
		$asks   = array();
		$parent = wc_get_product( $product['productId'] );

		foreach ( get_object_vars( $product['ask'] ) as $axis => $values ) {
			$axis   = (string) $axis;
			$asks[] = array(
				'id'      => "$id-$axis",
				'name'    => "{$name}[$axis]",
				'label'   => wc_attribute_label( $axis, $parent instanceof WC_Product ? $parent : '' ),
				'product' => $product['name'],
				'chosen'  => $is_chosen,
				'value'   => $value( $axis ),
				'values'  => array_map(
					static function ( string $slug ) use ( $axis ): array {
						$term = taxonomy_exists( $axis ) ? get_term_by( 'slug', $slug, $axis ) : null;

						return array(
							'value' => $slug,
							'label' => $term instanceof WP_Term ? $term->name : $slug,
						);
					},
					$values
				),
			);
		}

		return $asks;
	}
}
