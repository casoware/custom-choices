<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use Casoware\CustomChoices\Quote\Offer;
use Casoware\CustomChoices\Quote\OfferView;
use Casoware\CustomChoices\Quote\PriceText;
use WP_Term;

/**
 * The controls of a product with the entered values, as plain data for the templates: names, labels, prices as text.
 *
 * @phpstan-type Field array<string, mixed>
 */
final readonly class FormView {
	private PriceText $prices;

	/** @var array<string, string> Messages by path of the control that has the issue. */
	private array $errors;

	/**
	 * @param bool $is_fresh   Whether the shopper chose nothing yet, so that the defaults of the merchant count.
	 * @param bool $has_errors Whether to say at each control what is wrong with it.
	 */
	public function __construct(
		private int $product_id,
		private Offer $offer,
		private Submission $values,
		private bool $is_fresh,
		bool $has_errors,
	) {
		$this->prices = new PriceText( $offer->plan->prices->decimals ?? wc_get_price_decimals() );
		$errors       = array();

		foreach ( $has_errors ? ( new OfferView( $offer ) )->issues() : array() as $issue ) {
			$control = $this->control_of( $issue['path'] );

			if ( null !== $control ) {
				$errors[ $control ] ??= $issue['message'];
			}
		}

		$this->errors = $errors;
	}

	/** The ID of an element of the form. */
	public static function id( int $product_id, string $path ): string {
		return "cwchoice-$product_id-" . strtr( $path, '/:', '--' );
	}

	/**
	 * What is wrong, for the summary above the form, with the element to correct.
	 *
	 * @return list<array{message: string, target: string}> The target is empty when no control has the issue.
	 */
	public function errors(): array {
		$errors = array();

		foreach ( ( new OfferView( $this->offer ) )->issues() as $issue ) {
			$control = $this->control_of( $issue['path'] );

			$errors[ $issue['message'] ] ??= array(
				'message' => $issue['message'],
				'target'  => null === $control ? '' : self::id( $this->product_id, $control ),
			);
		}

		return array_values( $errors );
	}

	/** Whether the merchant preselected anything. */
	public function has_defaults(): bool {
		return array() !== array_filter( $this->offer->plan?->form() ?? array(), static fn( array $control ): bool => null !== ( $control['default'] ?? null ) );
	}

	/**
	 * @return list<Field> The visible controls in display order. Questions about a chosen product are inside their slot.
	 */
	public function fields(): array {
		return $this->fields_below( '' );
	}

	/**
	 * @return list<Field>
	 */
	private function fields_below( string $parent ): array {
		$fields = array();

		foreach ( ( new OfferView( $this->offer ) )->controls() as $control ) {
			$slash = strrpos( $control['path'], '/' );

			if ( $control['visible'] && ( false === $slash ? '' : substr( $control['path'], 0, $slash ) ) === $parent ) {
				$fields[] = $this->field( $control );
			}
		}

		return $fields;
	}

	/**
	 * @param array<string, mixed> $control
	 * @return Field
	 */
	private function field( array $control ): array {
		$path   = $control['path'];
		$answer = $this->values->answer( $path ) ?? ( $this->is_fresh ? $control['default'] ?? null : null );
		$common = array(
			'id'       => self::id( $this->product_id, $path ),
			'path'     => $path,
			'template' => 'slot' === $control['kind'] ? 'slot' : (string) $control['type'],
			'state'    => $control['state'],
			'label'    => $control['label'],
			'help'     => $control['help'],
			'required' => $control['required'],
			'enabled'  => $control['enabled'],
			'reason'   => $control['reason'],
			'error'    => $this->errors[ $path ] ?? '',
		);

		return array_replace(
			$common,
			match ( true ) {
				'slot' === $control['kind']   => $this->slot( $control ),
				isset( $control['options'] )  => array(
					'name'    => $this->name( $path, 'answers' ),
					'options' => $this->options( $control, $answer ),
				),
				'toggle' === $control['type'] => array(
					'name'    => $this->name( $path, 'toggles' ),
					'checked' => true === $answer,
					'price'   => $this->price( $control['products'] ),
					'enabled' => $control['enabled'] && ( true === $answer || self::is_available( $control['products'] ) ),
					'reason'  => self::reason( $control['reason'], $control['products'] ),
					'asks'    => $this->bound_asks( $path, $control['products'], true === $answer ),
				),
				default                       => array(
					'name'        => $this->name( $path, 'answers' ),
					'value'       => is_scalar( $answer ) ? (string) $answer : '',
					'placeholder' => $control['placeholder'] ?? '',
					'limits'      => $this->limits( $control ),
					'price'       => $this->price( $control['products'] ?? array() ),
					'asks'        => $this->bound_asks( $path, $control['products'] ?? array(), is_string( $answer ) && '' !== $answer ),
				),
			}
		);
	}

	/**
	 * @param array<string, mixed> $control
	 * @return list<array<string, mixed>>
	 */
	private function options( array $control, mixed $answer ): array {
		return array_map(
			fn( array $option ): array => array(
				'id'       => $option['id'],
				'label'    => $option['label'],
				'help'     => $option['help'],
				'image'    => self::image( $option['imageId'] ),
				'price'    => $this->price( $option['products'] ),
				'enabled'  => $option['enabled'] && self::is_available( $option['products'] ),
				'reason'   => self::reason( $option['reason'], $option['products'] ),
				'selected' => in_array( $option['id'], (array) $answer, true ),
				'asks'     => $this->bound_asks( $control['path'], $option['products'], in_array( $option['id'], (array) $answer, true ) ),
			),
			$control['options']
		);
	}

	/**
	 * @param array<string, mixed> $control
	 * @return array<string, mixed>
	 */
	private function slot( array $control ): array {
		$path   = $control['path'];
		$chosen = $this->values->choices( $path );
		$rows   = array();

		foreach ( $control['products'] as $product ) {
			$key   = self::key( $product['productId'], $product['variationId'] );
			$paths = $control['multiple'] ? array_keys( array_filter( $chosen, static fn( object $choice ): bool => self::key_of( $choice ) === $key ) ) : array( $path );

			// Each product has a place of its own in the slot. An edited build may have others.
			foreach ( array() === $paths ? array( "$path/" . strtr( $key, ':', '-' ) ) : $paths as $row_path ) {
				$choice     = $chosen[ $row_path ] ?? null;
				$is_checked = null !== $choice && self::key_of( $choice ) === $key;
				$price      = $product['unitAmount'];

				$rows[] = array(
					'id'      => self::id( $this->product_id, $control['multiple'] ? $row_path : "$path/$key" ),
					'key'     => $key,
					'name'    => $this->choice_name( $row_path, 'product' ),
					'label'   => $product['name'],
					'image'   => self::image( $product['imageId'] ),
					/* translators: %s: price of one unit. */
					'price'   => null === $price ? '' : ( 0 === $price ? $this->prices->extra( 0 ) : sprintf( __( '%s each', 'casoware-custom-choices' ), $this->prices->extra( $this->prices->displayed( $price, $product['variationId'] ?? $product['productId'] ) ) ) ),
					'checked' => $is_checked,
					'enabled' => $product['enabled'] && $product['available'],
					'reason'  => self::reason( $product['reason'], array( $product ) ),
					'asks'    => $this->asks( $this->choice_name( $row_path, 'attributes' ) . "[$key]", self::id( $this->product_id, "$row_path/$key" ), $product, $is_checked, static fn( string $axis ): string => $is_checked && is_string( $choice->attributes->{$axis} ?? null ) ? $choice->attributes->{$axis} : '' ),
					'details' => $control['multiple'] ? $this->details( $control, $row_path, $choice ) : null,
				);
			}
		}

		return array(
			// A single product that nobody has to take is a yes or no.
			'input'     => $control['multiple'] || ( 1 === count( $rows ) && ! $control['required'] ) ? 'checkbox' : 'radio',
			'name'      => $this->choice_name( $path, 'product' ),
			'multiple'  => $control['multiple'],
			'is_empty'  => array() === $chosen,
			'products'  => $rows,
			'details'   => $control['multiple'] ? null : $this->details( $control, $path, $chosen[ $path ] ?? null ),
			'incentive' => $this->incentive( $control['hostIncentive'] ),
		);
	}

	/**
	 * What belongs to one chosen product: its number and the questions about it.
	 *
	 * @param array<string, mixed> $control Of the slot.
	 * @return array<string, mixed>
	 */
	private function details( array $control, string $path, ?object $choice ): array {
		$units = $control['units'] ?? null;

		return array(
			'chosen'      => null !== $choice,
			'units'       => null === $units ? null : $units + array(
				'id'    => self::id( $this->product_id, "$path/units" ),
				'name'  => $this->choice_name( $path, 'units' ),
				'value' => is_scalar( $choice->units ?? null ) ? (string) $choice->units : (string) $units['default'],
			),
			'independent' => 'shopper' !== $control['link'] ? null : array(
				'id'      => self::id( $this->product_id, "$path/independent" ),
				'name'    => $this->choice_name( $path, 'independent' ),
				'checked' => true === ( $choice->independent ?? null ),
			),
			'fields'      => null === $choice ? array() : $this->fields_below( $path ),
		);
	}

	/**
	 * Attributes that the products of an answer leave open.
	 *
	 * @param list<array<string, mixed>> $products
	 * @return list<array<string, mixed>>
	 */
	private function bound_asks( string $path, array $products, bool $is_chosen ): array {
		$slash = strrpos( $path, '/' );
		$scope = false === $slash ? '' : substr( $path, 0, $slash + 1 );
		$asks  = array();

		foreach ( $products as $product ) {
			$role = $scope . $product['role'];
			array_push( $asks, ...$this->asks( "cwchoice[bindingAttributes][$role]", self::id( $this->product_id, "$path/{$product['role']}/" . self::key( $product['productId'], $product['variationId'] ) ), $product, $is_chosen, fn( string $axis ): string => $this->values->binding_attribute( $role, $axis ) ) );
		}

		return $asks;
	}

	/**
	 * @param array<string, mixed>     $product
	 * @param callable(string): string $value   By axis.
	 * @return list<array<string, mixed>>
	 */
	private function asks( string $name, string $id, array $product, bool $is_chosen, callable $value ): array {
		$asks   = array();
		$parent = wc_get_product( $product['productId'] );

		foreach ( get_object_vars( $product['ask'] ) as $axis => $values ) {
			$axis   = (string) $axis;
			$asks[] = array(
				'id'      => "$id-$axis",
				'name'    => "{$name}[$axis]",
				'label'   => wc_attribute_label( $axis, $parent instanceof \WC_Product ? $parent : '' ),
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

	/**
	 * What an answer adds to the price, or an empty text when it adds no product or that is not known yet.
	 *
	 * @param list<array<string, mixed>> $products
	 */
	private function price( array $products ): string {
		$amounts = array();

		foreach ( $products as $product ) {
			if ( null === $product['unitAmount'] ) {
				return '';
			}

			// Each product can have a tax rate of its own.
			$amount = $this->prices->displayed( $product['unitAmount'] * $product['count'], $product['variationId'] ?? $product['productId'] );

			$amounts[ $product['per'] ] = ( $amounts[ $product['per'] ] ?? 0 ) + $amount;
		}

		if ( array() !== $amounts && 0 === array_sum( $amounts ) ) {
			return $this->prices->extra( 0 );
		}

		$parts = array();

		foreach ( array_filter( $amounts ) as $per => $amount ) {
			/* translators: %s: price that is charged once, whatever the quantity is. */
			$parts[] = 'group' === $per ? sprintf( __( '%s once', 'casoware-custom-choices' ), $this->prices->extra( $amount ) ) : $this->prices->extra( $amount );
		}

		return implode( ', ', $parts );
	}

	/**
	 * @param array{percentOffBps: int|null, amountOff: int|null}|null $incentive
	 */
	private function incentive( ?array $incentive ): string {
		return match ( true ) {
			null !== ( $incentive['percentOffBps'] ?? null ) => sprintf(
				/* translators: %s: percentage. */
				__( '%s%% off the main product with this choice', 'casoware-custom-choices' ),
				number_format_i18n( $incentive['percentOffBps'] / 100, 0 === $incentive['percentOffBps'] % 100 ? 0 : 2 )
			),
			null !== ( $incentive['amountOff'] ?? null )     => sprintf(
				/* translators: %s: amount of money. */
				__( '%s off the main product with this choice', 'casoware-custom-choices' ),
				$this->prices->write( $this->prices->displayed( $incentive['amountOff'], $this->product_id ) )
			),
			default                                          => '',
		};
	}

	/**
	 * The length of a text in words. No maxlength: browsers count differently for emoji and accents.
	 *
	 * @param array<string, mixed> $control
	 */
	private function limits( array $control ): string {
		$min = $control['minGraphemes'] ?? null;
		$max = $control['maxGraphemes'] ?? null;

		return match ( true ) {
			null !== $min && null !== $max => sprintf(
				/* translators: 1: smallest and 2: largest number of characters. */
				__( '%1$s to %2$s characters', 'casoware-custom-choices' ),
				number_format_i18n( $min ),
				number_format_i18n( $max )
			),
			null !== $max                  => sprintf(
				/* translators: %s: largest number of characters. */
				_n( 'Up to %s character', 'Up to %s characters', $max, 'casoware-custom-choices' ),
				number_format_i18n( $max )
			),
			null !== $min                  => sprintf(
				/* translators: %s: smallest number of characters. */
				_n( 'At least %s character', 'At least %s characters', $min, 'casoware-custom-choices' ),
				number_format_i18n( $min )
			),
			default                        => '',
		};
	}

	/**
	 * @param string $path Of an issue: a control, a product that an answer adds, or something inside either.
	 */
	private function control_of( string $path ): ?string {
		$found = null;

		foreach ( $this->offer->plan?->form() ?? array() as $control ) {
			$slash = strrpos( $control['path'], '/' );
			$scope = false === $slash ? '' : substr( $control['path'], 0, $slash + 1 );
			$roles = array_column( array_merge( $control['products'] ?? array(), ...array_column( $control['options'] ?? array(), 'products' ) ), 'role' );

			if ( $path === $control['path'] ) {
				return $path;
			}

			if ( str_starts_with( $path, $control['path'] . '/' ) || in_array( $path, array_map( static fn( string $role ): string => $scope . $role, $roles ), true ) ) {
				$found = $control['path'];
			}
		}

		return $found;
	}

	/** Of a field that is an answer. */
	private function name( string $path, string $part ): string {
		$slash = strrpos( $path, '/' );

		return false === $slash ? "cwchoice[$part][$path]" : $this->choice_name( substr( $path, 0, $slash ), $part ) . '[' . substr( $path, $slash + 1 ) . ']';
	}

	private function choice_name( string $path, string $part ): string {
		return "cwchoice[choices][$path][$part]";
	}

	private static function key( int $product_id, ?int $variation_id ): string {
		return null === $variation_id ? (string) $product_id : "$product_id:$variation_id";
	}

	private static function key_of( object $choice ): string {
		return self::key( (int) ( $choice->productId ?? 0 ), isset( $choice->variationId ) ? (int) $choice->variationId : null );
	}

	/**
	 * @param list<array<string, mixed>> $products
	 */
	private static function is_available( array $products ): bool {
		return ! in_array( false, array_column( $products, 'available' ), true );
	}

	/**
	 * @param list<array<string, mixed>> $products
	 */
	private static function reason( string $reason, array $products ): string {
		return '' === $reason && ! self::is_available( $products ) ? __( 'not available', 'casoware-custom-choices' ) : $reason;
	}

	private static function image( ?int $image_id ): string {
		return null === $image_id ? '' : wp_get_attachment_image( $image_id, 'thumbnail', false, array( 'alt' => '' ) );
	}
}
