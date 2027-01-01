<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use Casoware\CustomChoices\Quote\AnswerParts;
use Casoware\CustomChoices\Quote\Offer;
use Casoware\CustomChoices\Quote\OfferView;
use Casoware\CustomChoices\Quote\PriceText;
use Casoware\CustomChoices\Storefront\Fields\AddedProducts;
use Casoware\CustomChoices\Storefront\Fields\Limits;
use Casoware\CustomChoices\Storefront\Fields\NumberFormat;

/**
 * The controls of a product with the entered values, as plain data for the templates: names, labels, prices as text.
 *
 * @phpstan-type Field array<string, mixed>
 */
final readonly class FormView {
	/** Template of each type that does not have one of its own name. */
	private const TEMPLATES = array(
		'email'       => 'text',
		'url'         => 'text',
		'amount'      => 'number',
		'radio'       => 'options',
		'checkboxes'  => 'options',
		'multiselect' => 'options',
		'swatch'      => 'options',
		'images'      => 'options',
		'box'         => 'slot',
	);

	/** Kinds whose answer is one or more products of a list. */
	public const LISTS = array( 'slot', 'box' );

	/** Letters that are wider or narrower than most, and by how much, in hundredths of an em. */
	private const WIDTHS = array(
		'/(?![IMW])\p{Lu}/u'       => 15,
		'/[mwMW@%&]/u'             => 31,
		'/[frt()*"\/-]/u'          => -17,
		'/[\sijlI.,:;!|\[\]\'’]/u' => -31,
	);

	private int $decimals;
	private PriceText $prices;
	private NumberFormat $numbers;
	private AddedProducts $added;
	private Limits $limits;
	private OffersText $offers;

	/** @var array<string, array<string, list<array<string, mixed>>>> See priced(). */
	private array $priced;

	/** @var array<string, string> Messages by path of the control that has the issue. */
	private array $errors;

	/**
	 * @param Offer      $offer  What the form shows.
	 * @param Offer|null $judged Whose issues to name at each control: the same offer, or the one that was submitted.
	 *                           Null while the shopper is still choosing.
	 */
	public function __construct(
		private int $product_id,
		private Offer $offer,
		private Submission $values,
		private ?Offer $judged = null,
	) {
		$this->decimals = $offer->plan->prices->decimals ?? wc_get_price_decimals();
		$this->prices   = new PriceText( $this->decimals );
		$this->numbers  = NumberFormat::of_shop();
		$this->offers   = new OffersText( $this->prices );
		$this->added    = new AddedProducts( $this->prices );
		$this->limits   = new Limits( $this->numbers, $this->prices, $this->decimals );
		$this->priced   = $this->priced();
		$errors         = array();

		foreach ( $this->issues() as $issue ) {
			$errors[ $issue['control'] ] ??= $issue['message'];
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

		foreach ( $this->issues() as $issue ) {
			$errors[ $issue['message'] ] ??= array(
				'message' => $issue['message'],
				'target'  => '' === $issue['control'] ? '' : self::id( $this->product_id, $issue['control'] ),
			);
		}

		return array_values( $errors );
	}

	/**
	 * @return list<array{control: string, message: string}> The path of the control is empty when none has the issue,
	 *                                                       or none that the shopper could change.
	 */
	private function issues(): array {
		if ( null === $this->judged ) {
			return array();
		}

		$open = array_column( array_filter( $this->offer->plan?->form() ?? array(), static fn( array $control ): bool => $control['visible'] && $control['enabled'] ), 'path' );

		return array_map(
			function ( array $issue ) use ( $open ): array {
				$control = $this->control_of( $issue['place'] );

				return array(
					'control' => null !== $control && in_array( $control, $open, true ) ? $control : '',
					'message' => $issue['message'],
				);
			},
			( new OfferView( $this->judged ) )->issues()
		);
	}

	/**
	 * @return list<Field> The visible controls in display order. Questions about a chosen product are inside their slot.
	 */
	public function fields(): array {
		return $this->fields_in( '' );
	}

	/**
	 * @return list<Field>
	 */
	private function fields_in( string $scope ): array {
		$fields = array();

		foreach ( ( new OfferView( $this->offer ) )->controls() as $control ) {
			if ( $control['visible'] && self::scope( $control['path'] ) === $scope ) {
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
		$type   = 'field' === $control['kind'] ? (string) $control['type'] : $control['kind'];
		$common = array(
			'id'       => self::id( $this->product_id, $path ),
			'path'     => $path,
			'type'     => (string) $control['type'],
			'template' => self::TEMPLATES[ $type ] ?? $type,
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
				in_array( $control['kind'], self::LISTS, true ) => $this->slot( $control ),
				'display' === $control['kind'] => array(
					'content' => $control['content'],
					'image'   => self::image( $control['imageId'] ?? null, 'large', $control['label'] ),
				),
				isset( $control['options'] )   => $this->options( $control, $common['id'] ),
				default                        => $this->answer( $control, $common['id'] ),
			}
		);
	}

	/**
	 * A field that is yes or no, a text or a number.
	 *
	 * @param array<string, mixed> $control
	 * @return array<string, mixed>
	 */
	private function answer( array $control, string $id ): array {
		$path      = $control['path'];
		$type      = $control['type'];
		$answer    = $this->values->answer( $path );
		$value     = is_scalar( $answer ) && ! is_bool( $answer ) ? (string) $answer : '';
		$is_chosen = 'toggle' === $type ? true === $answer : '' !== $value;
		$products  = $control['products'] ?? array();
		$missing   = AnswerParts::missing( $control );
		$common    = array(
			'price'   => 'amount' === $type ? AddedProducts::of_amount( $products ) : $this->added->price( $products ),
			'enabled' => $control['enabled'] && ( $is_chosen || array() === $missing ),
			'reason'  => AddedProducts::reason( $control['reason'], $missing ),
		);

		if ( 'toggle' === $type ) {
			return $common + array(
				'name'     => $this->name( $path, 'toggles' ),
				'answered' => null !== $answer,
				'checked'  => $is_chosen,
				'asks'     => AddedProducts::asks( self::scope( $path ), $id, $products, $is_chosen, $this->values ),
			);
		}

		$keyboard  = in_array( $type, array( 'email', 'url' ), true ) ? $type : 'text';
		$is_number = in_array( $type, array( 'number', 'amount' ), true );
		$units     = array_values( array_filter( $products, static fn( array $product ): bool => 'answer' === $product['per'] ) );
		// Zero units need no color.
		$has_units = 1 === preg_match( '/[1-9]/', $value );
		$others    = array_values( array_filter( $products, static fn( array $product ): bool => 'answer' !== $product['per'] ) );

		return $common + array(
			'name'         => $this->name( $path, $is_number ? 'numbers' : 'answers' ),
			'value'        => $is_number ? $this->numbers->write( $value, 'amount' === $type ? $this->decimals : 0 ) : $value,
			'placeholder'  => $control['placeholder'] ?? '',
			'limits'       => $this->limits->of( $control ),
			'asks'         => AddedProducts::asks( self::scope( $path ), $id, $others, $is_chosen, $this->values ),
			'unit_asks'    => AddedProducts::asks( self::scope( $path ), $id, $units, $has_units, $this->values ),
			'inputmode'    => $is_number ? Limits::keyboard( $control ) : $keyboard,
			'autocomplete' => 'text' === $keyboard ? 'off' : $keyboard,
			'currency'     => 'amount' === $type ? html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) : '',
			'is_after'     => str_starts_with( (string) get_option( 'woocommerce_currency_pos' ), 'right' ),
		);
	}

	/**
	 * A field with options.
	 *
	 * @param array<string, mixed> $control
	 * @return array<string, mixed>
	 */
	private function options( array $control, string $id ): array {
		$path        = $control['path'];
		$answer      = (array) $this->values->answer( $path );
		$is_multiple = in_array( $control['type'], array( 'checkboxes', 'multiselect', 'images' ), true );
		$options     = array();
		$priced      = $this->priced[ $control['node'] ] ?? array();
		$prices      = $this->added->prices( array_column( array_map( static fn( array $option ): array => array( $option['id'], $priced[ $option['id'] ] ?? $option['products'] ), $control['options'] ), 1, 0 ), $control['relativeTo'] ?? null );

		foreach ( $control['options'] as $option ) {
			$is_chosen = in_array( $option['id'], $answer, true );
			$missing   = AnswerParts::missing( $option );
			$options[] = array(
				'key'      => $option['id'],
				'id'       => "$id-option-{$option['id']}",
				'label'    => $option['label'],
				'help'     => $option['help'],
				'color'    => $option['color'] ?? '',
				'image'    => self::image( $option['imageId'], 'images' === $control['type'] ? 'woocommerce_thumbnail' : 'thumbnail' ),
				'price'    => $prices[ $option['id'] ],
				'enabled'  => $option['enabled'] && array() === $missing,
				'reason'   => AddedProducts::reason( $option['reason'], $missing ),
				'selected' => $is_chosen,
				'asks'     => AddedProducts::asks( self::scope( $path ), "$id-option-{$option['id']}", $option['products'], $is_chosen, $this->values ),
			);
		}

		return array(
			'name'     => $this->name( $path, 'answers' ) . ( $is_multiple ? '[]' : '' ),
			'multiple' => $is_multiple,
			'is_empty' => ! in_array( true, array_column( $options, 'selected' ), true ),
			'limits'   => $this->limits->of( $control ),
			'options'  => $options,
			'columns'  => self::column_width( $options, ! $is_multiple && ! $control['required'] ),
		);
	}

	/**
	 * Options that are only a few words and a price stand in columns, as many as there is room for. Each column is as wide
	 * as the longest one, whatever the language.
	 *
	 * @param list<array<string, mixed>> $options
	 * @return float In em. 0 when something more is said or shown at one of them, and for one option alone.
	 */
	private static function column_width( array $options, bool $has_none ): float {
		if ( count( $options ) + ( $has_none ? 1 : 0 ) < 2 ) {
			return 0;
		}

		$width = $has_none ? self::text_width( __( 'No choice', 'casoware-custom-choices' ) ) : 0;

		foreach ( $options as $option ) {
			if ( '' !== $option['help'] . $option['reason'] . $option['image'] . $option['color'] || array() !== $option['asks'] ) {
				return 0;
			}

			$price = '' === $option['price'] ? 0 : 50 + self::text_width( $option['price'] );
			$width = max( $width, self::text_width( $option['label'] ) + $price );
		}

		return ceil( $width / 10 ) / 10;
	}

	/**
	 * About how wide a text is, rather too wide than too narrow. The server does not know the font. In Arial and Manrope,
	 * the fonts of the default themes, no letter is much wider than its group here.
	 *
	 * @return int In hundredths of an em.
	 */
	private static function text_width( string $text ): int {
		// Wide characters, as in Chinese and Japanese, count twice.
		$width = 59 * mb_strlen( $text ) + 43 * ( mb_strwidth( $text ) - mb_strlen( $text ) );

		foreach ( self::WIDTHS as $letters => $more ) {
			$width += $more * (int) preg_match_all( $letters, $text );
		}

		return $width;
	}

	/**
	 * Where the price of an option is not that of its own products. One amount for every answer to the questions after an
	 * option belongs to the option. Said there and at each of them, it would look as if it was paid twice.
	 *
	 * @return array<string, array<string, list<array<string, mixed>>>> Products whose price an option names, by node and
	 *                                                                  option.
	 */
	private function priced(): array {
		$options = array();
		$silent  = array();
		$loud    = array();

		foreach ( $this->offer->plan?->form() ?? array() as $control ) {
			// Where amounts are relative to an option, each belongs to the question that it is said at.
			if ( isset( $control['relativeTo'] ) ) {
				$loud += array_fill_keys( array( $control['node'], ...array_column( array_merge( ...array_column( $control['options'], 'next' ) ), 'node' ) ), true );
			}

			foreach ( $control['options'] ?? array() as $option ) {
				if ( isset( $option['next'] ) ) {
					$options[] = array( $control['node'], $option );
				}
			}
		}

		// A question that names its own prices after one option names them after every other one as well.
		do {
			$known = $loud;

			foreach ( $options as list( , $option ) ) {
				$names = array_column( $option['next'], 'node' );

				if ( array() !== array_intersect_key( $loud, array_flip( $names ) ) || ! $this->has_one_price( $option ) ) {
					$loud += array_fill_keys( $names, true );
				}
			}
		} while ( $known !== $loud );

		foreach ( $options as list( $node, $option ) ) {
			foreach ( $option['next'] as $question ) {
				if ( ! isset( $loud[ $question['node'] ] ) ) {
					$silent[ $node ][ $option['id'] ] = array( ...$silent[ $node ][ $option['id'] ] ?? array(), ...$question['options'][0]['products'] );

					foreach ( $question['options'] as $one ) {
						$silent[ $question['node'] ][ $one['id'] ] ??= array();
					}
				}
			}
		}

		return $silent;
	}

	/**
	 * Whether whatever is answered after an option adds the same to the price, and the option itself nothing.
	 *
	 * @param array<string, mixed> $option
	 */
	private function has_one_price( array $option ): bool {
		foreach ( $option['next'] as $question ) {
			if ( 1 !== count( array_unique( array_map( fn( array $one ): string => $this->added->price( $one['products'] ), $question['options'] ?? array() ) ) ) ) {
				return false;
			}
		}

		return array() === $option['products'];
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
					'instead' => $this->offers->instead( $product ),
					'checked' => $is_checked,
					'enabled' => $product['enabled'] && $product['available'],
					'reason'  => AddedProducts::reason( $product['reason'], array( $product ) ),
					'asks'    => AddedProducts::of_product( $this->choice_name( $row_path, 'attributes' ) . "[$key]", self::id( $this->product_id, "$row_path/$key" ), $product, $is_checked, static fn( string $axis ): string => $is_checked && is_string( $choice->attributes->{$axis} ?? null ) ? $choice->attributes->{$axis} : '' ),
					'details' => $control['multiple'] ? $this->details( $control, $row_path, $choice, array( $product ) ) : null,
				);
			}
		}

		return array(
			// A single product that nobody has to take is a yes or no.
			'input'     => $control['multiple'] || ( 1 === count( $rows ) && ! $control['required'] ) ? 'checkbox' : 'radio',
			'name'      => $this->choice_name( $path, 'product' ),
			'multiple'  => $control['multiple'],
			'limits'    => $this->limits->of( $control ),
			'count'     => isset( $control['fill'] ) ? KitText::count( $control['fill']['min'], $control['fill']['max'] ) : '',
			'filled'    => $control['filled'] ?? 0,
			'is_empty'  => array() === $chosen,
			'products'  => $rows,
			'details'   => $control['multiple'] ? null : $this->details( $control, $path, $chosen[ $path ] ?? null, $control['products'] ),
			'incentive' => $this->incentive( $control['hostIncentive'] ),
		);
	}

	/**
	 * What belongs to one chosen product: its number and the questions about it.
	 *
	 * @param array<string, mixed>       $control  Of the slot.
	 * @param list<array<string, mixed>> $products That it can be.
	 * @return array<string, mixed>
	 */
	private function details( array $control, string $path, ?object $choice, array $products ): array {
		$units = $control['units'] ?? null;
		$own   = 'linked' === $control['link'] ? '' : $this->offers->own( $products );

		return array(
			'chosen'      => null !== $choice,
			'units'       => null === $units ? null : array( 'label' => isset( $control['fill'] ) ? __( 'Quantity', 'casoware-custom-choices' ) : OffersText::counted( $units ) ) + $units + array(
				'id'    => self::id( $this->product_id, "$path/units" ),
				'name'  => $this->choice_name( $path, 'units' ),
				'value' => is_scalar( $choice->units ?? null ) ? (string) $choice->units : (string) $units['default'],
				'text'  => OffersText::fixed( $units ),
			),
			'own'         => $own,
			'independent' => 'shopper' !== $control['link'] || '' === $own ? null : array(
				'id'      => self::id( $this->product_id, "$path/independent" ),
				'name'    => $this->choice_name( $path, 'independent' ),
				'checked' => true === ( $choice->independent ?? null ),
			),
			'fields'      => null === $choice ? array() : $this->fields_in( "$path/" ),
		);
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
	 * @param string $path Of an issue: a control, a product that an answer adds, or something inside either.
	 */
	private function control_of( string $path ): ?string {
		$found = null;

		foreach ( ( $this->judged ?? $this->offer )->plan?->form() ?? array() as $control ) {
			$scope = self::scope( $control['path'] );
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

	/** Path of the product that a question is about with a slash, or empty. */
	private static function scope( string $path ): string {
		$slash = strrpos( $path, '/' );

		return false === $slash ? '' : substr( $path, 0, $slash + 1 );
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
	 * @param string $text What stands in for the image; empty when its name is beside it.
	 */
	private static function image( ?int $image_id, string $size = 'thumbnail', string $text = '' ): string {
		return null === $image_id ? '' : wp_get_attachment_image( $image_id, $size, false, array( 'alt' => $text ) );
	}
}
