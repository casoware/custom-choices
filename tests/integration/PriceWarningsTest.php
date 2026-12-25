<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use PHPUnit\Framework\Attributes\DataProvider;
use WC_Coupon;

/**
 * What the editor says about taxes and coupons. The cable of `cable@7` has a length (600), a sleeve (601), a label
 * service (602) and an offered adapter (300). Here only the adapter is on sale.
 */
final class PriceWarningsTest extends StoreTestCase {
	private const ROUTE = '/casoware-custom-choices/v1/definitions/cable/validate';

	protected function setUp(): void {
		parent::setUp();
		// With a weight, which its variations take over, there is nothing to say about carriers.
		$this->patch_catalog(
			array(
				100 => array( 'grams' => 400 ),
				101 => array( 'active' => 5000 ),
			)
		);
		DefinitionStore::open()->create( 'Cable', DefinitionStore::fixture( 'cable@7' ) );
		$this->next_request( 'manager' );
	}

	/**
	 * @param array<string, mixed> $coupon
	 * @param list<string>         $expected
	 */
	#[DataProvider( 'coupons' )]
	public function test_coupons( array $coupon, array $expected ): void {
		self::coupon( 'spring', $coupon );
		$warnings = $this->warnings();

		$this->assertSame( $expected, array_keys( $warnings ) );

		foreach ( $warnings as $message ) {
			$this->assertStringEndsWith( ': spring.', $message );
		}
	}

	/**
	 * @return array<string, array{array<string, mixed>, list<string>}>
	 */
	public static function coupons(): array {
		return array(
			'for everything'             => array( array( 'discount_type' => 'percent' ), array() ),
			'for the whole cart'         => array( array( 'discount_type' => 'fixed_cart' ), array() ),
			'for the cable'              => array(
				array(
					'discount_type' => 'percent',
					'product_ids'   => array( 100 ),
				),
				array( 'coupon_main_only' ),
			),
			'for the sleeve'             => array(
				array(
					'discount_type' => 'fixed_product',
					'product_ids'   => array( 601 ),
				),
				array( 'coupon_choices_only' ),
			),
			'for another product'        => array(
				array(
					'discount_type' => 'percent',
					'product_ids'   => array( 850 ),
				),
				array(),
			),
			'not for products on sale'   => array(
				array(
					'discount_type'      => 'percent',
					'exclude_sale_items' => true,
				),
				array( 'coupon_some_choices' ),
			),
			'an amount for each product' => array( array( 'discount_type' => 'fixed_product' ), array( 'coupon_each' ) ),
			'for two items'              => array(
				array(
					'discount_type'          => 'percent',
					'limit_usage_to_x_items' => 2,
				),
				array( 'coupon_items' ),
			),
			'for a cart without sales'   => array(
				array(
					'discount_type'      => 'fixed_cart',
					'exclude_sale_items' => true,
				),
				array( 'coupon_refused' ),
			),
			'for a cart without cables'  => array(
				array(
					'discount_type'        => 'fixed_cart',
					'excluded_product_ids' => array( 100, 601 ),
				),
				array(),
			),
			'expired'                    => array(
				array(
					'discount_type' => 'percent',
					'product_ids'   => array( 100 ),
					'date_expires'  => 1,
				),
				array(),
			),
			'used up'                    => array(
				array(
					'discount_type' => 'percent',
					'product_ids'   => array( 100 ),
					'usage_limit'   => 1,
					'usage_count'   => 1,
				),
				array(),
			),
		);
	}

	public function test_taxes(): void {
		$sleeve = wc_get_product( 601 );
		$sleeve->set_tax_class( 'reduced-rate' );
		$sleeve->save();
		$label = wc_get_product( 602 );
		$label->set_tax_status( 'none' );
		$label->save();
		$this->assertSame( array( 'other_tax' => "Taxed at another rate than the main product: {$sleeve->get_name()} and {$label->get_name()}. The cart and the order show each rate." ), $this->warnings() );

		// Included in the price of the cable.
		$this->assertStringContainsString( 'taxed like it', $this->warnings( static fn( string $text ): string => (string) preg_replace( '/"price":\{[^{}]*\}/', '"price":{"mode":"included"}', $text ) )['included_tax'] ?? '' );

		update_option( 'woocommerce_calc_taxes', 'no' );
		$this->assertSame( array(), $this->warnings() );
	}

	/** Many coupons are one warning, and nobody reads a code there who may not see it in the shop. */
	public function test_the_codes_are_few_and_for_those_who_may_read_them(): void {
		foreach ( range( 1, 7 ) as $number ) {
			self::coupon(
				"code$number",
				array(
					'discount_type' => 'percent',
					'product_ids'   => array( 100 ),
				)
			);
		}

		$this->assertStringEndsWith( ': code7, code6, code5, code4, code3, and 2 more.', $this->warnings()['coupon_main_only'] );

		add_filter( 'user_has_cap', static fn( array $all ): array => array( 'edit_shop_coupons' => false ) + $all );
		$this->assertSame( array(), $this->warnings() );
	}

	/**
	 * @param array<string, mixed> $props
	 */
	private static function coupon( string $code, array $props ): void {
		$coupon = new WC_Coupon();
		$coupon->set_props(
			$props + array(
				'code'   => $code,
				'amount' => '10',
			)
		);
		$coupon->save();
	}

	/**
	 * @param (callable( string ): string)|null $change Of the document.
	 * @return array<string, string> Message by code. The definition can be published all the same.
	 */
	private function warnings( ?callable $change = null ): array {
		$document = DefinitionStore::open()->find( 'cable' )->draft;
		$answer   = $this->rest( 'POST', self::ROUTE, array( 'document' => null === $change ? $document : $change( $document ) ) )->get_data();
		$this->assertSame( array( true, array(), array() ), array( $answer['valid'], $answer['issues'], $answer['problems'] ) );

		return array_column( $answer['warnings'], 'message', 'code' );
	}
}
