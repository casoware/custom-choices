<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Automattic\WooCommerce\Blocks\Domain\Services\Hydration;
use Automattic\WooCommerce\Blocks\Package;
use Casoware\CustomChoices\Storefront\FormPlaces;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\Form;

/** The form of a product that the merchant placed by hand, with the block and with the shortcode. */
final class PlacementTest extends StoreTestCase {
	private const SHORTCODE = '[cwchoice_configurator product="100"]';

	protected function setUp(): void {
		parent::setUp();
		ClassicChannel::new_page();
	}

	public function test_a_placed_form_has_what_an_add_to_cart_needs(): void {
		$this->publish();
		$form = Form::read( do_shortcode( self::SHORTCODE ) );

		$this->assertSame( array( 'length', 'sleeve', 'label', 'offer' ), $form->texts( '//form//*[@data-cwchoice-control]/@data-cwchoice-control' ) );
		$this->assertSame( array( '' ), $form->texts( '//form/@action' ) );

		foreach ( array( 'quantity', 'variation_id', 'attribute_pa_finish', 'add-to-cart' ) as $field ) {
			$this->assertCount( 1, $form->texts( "//form//*[@name='$field']/@name" ), $field );
		}
	}

	public function test_there_is_one_form_for_each_product_and_page(): void {
		$this->publish();
		DefinitionStore::publish( 'lamp@1', array( 'placement' => 'manual' ) );
		$page = do_shortcode( self::SHORTCODE . '[cwchoice_configurator product="800"]' . self::SHORTCODE );

		$this->assertSame( array( '100', '800' ), Form::read( $page )->texts( '//*[@name="cwchoice[hostId]"]/@value' ) );
		$this->assertSame( 2, substr_count( $page, '<form' ) );
	}

	/** The rest of the page goes on with its own post. */
	public function test_the_page_keeps_its_own_product(): void {
		$this->publish();
		$GLOBALS['post']    = get_post( 850 ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- The page around the form.
		$GLOBALS['product'] = wc_get_product( 850 );
		do_shortcode( self::SHORTCODE );

		$this->assertSame( array( 850, 850 ), array( $GLOBALS['post']->ID, $GLOBALS['product']->get_id() ) );
	}

	public function test_the_block_takes_the_product_around_it(): void {
		$this->publish();
		$GLOBALS['post'] = get_post( 100 ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- The page around the form.
		$html            = do_blocks( '<!-- wp:casoware-custom-choices/configurator /-->' );

		$this->assertSame( array( '100' ), Form::read( $html )->texts( '//*[@name="cwchoice[hostId]"]/@value' ) );
	}

	public function test_what_a_shopper_must_not_see_is_not_shown(): void {
		$this->publish();
		$this->patch_catalog( array( 100 => array( 'salesMode' => 'component_only' ) ) );
		$shown = do_shortcode( self::SHORTCODE );
		$this->assertStringContainsString( 'This product is not sold on its own.', $shown );
		$this->assertStringNotContainsString( 'data-cwchoice', $shown );

		wp_update_post(
			array(
				'ID'          => 100,
				'post_status' => 'draft',
			)
		);

		$this->assertSame( '', do_shortcode( self::SHORTCODE ) );
		$this->assertSame( '', do_shortcode( '[cwchoice_configurator product="850"]' ) );
		$this->assertSame( '', do_shortcode( '[cwchoice_configurator]' ) );

		$this->act_as( 'manager' );
		$this->assertStringContainsString( 'Only staff can see this', do_shortcode( '[cwchoice_configurator product="850"]' ) );
	}

	/** Block themes ask for the data of a product, with its description, before they show the page. */
	public function test_an_answer_with_the_text_of_the_product_does_not_use_up_the_form(): void {
		$this->publish();
		wp_update_post(
			array(
				'ID'           => 100,
				'post_content' => self::SHORTCODE,
			)
		);
		$this->assertStringNotContainsString( '<form', $this->rest( 'GET', '/wc/store/v1/products/100' )->get_data()['description'] );
		$hydrated = Package::container()->get( Hydration::class )->get_rest_api_response_data( '/wc/store/v1/products/100' );
		$this->assertStringNotContainsString( '<form', $hydrated['body']['description'] );

		$this->assertStringContainsString( '<form', do_shortcode( self::SHORTCODE ) );
	}

	public function test_a_page_is_known_by_what_it_contains(): void {
		$first  = $this->page( '<p>' . self::SHORTCODE . '</p>' );
		$second = $this->page( '<!-- wp:group --><div class="wp-block-group"><!-- wp:casoware-custom-choices/configurator {"productId":100} /--><!-- wp:casoware-custom-choices/configurator {"productId":800} /--></div><!-- /wp:group -->' );

		$this->assertSame( array( 100 ), FormPlaces::products( $first ) );
		$this->assertSame( array( 100, 800 ), FormPlaces::products( $second ) );
		$this->assertSame( array( $first, $second, null ), array( FormPlaces::find( 100 ), FormPlaces::find( 800 ), FormPlaces::find( 850 ) ) );
		$this->assertSame( get_permalink( $first ), FormPlaces::url( 100, 'manual' ) );
		$this->assertSame( get_permalink( 100 ), FormPlaces::url( 100, 'form' ) );

		wp_update_post(
			array(
				'ID'           => $second,
				'post_content' => 'Moved',
			)
		);
		wp_trash_post( $first );
		$this->assertSame( array(), FormPlaces::products( $second ) );
		$this->assertNull( FormPlaces::find( 100 ) );
		$this->assertSame( get_permalink( 100 ), FormPlaces::url( 100, 'manual' ) );
	}

	public function test_the_product_page_leads_to_the_form(): void {
		$this->publish();
		$page = $this->page( self::SHORTCODE );
		$html = $this->product_page();

		$this->assertStringContainsString( 'href="' . get_permalink( $page ) . '"', $html );
		$this->assertStringNotContainsString( '<form', $html );
	}

	/** Merchants forget the page, or delete it. Then nobody can buy, and nobody is left without a word. */
	public function test_a_form_that_is_nowhere_leaves_a_message_and_no_way_around_it(): void {
		$this->publish();
		$html = $this->product_page();

		$this->assertStringContainsString( 'This product cannot be configured here at the moment.', $html );
		$this->assertStringNotContainsString( '<form', $html );
		$this->assertStringNotContainsString( 'Only staff', $html );

		$this->assertFalse( WC()->cart->add_to_cart( 100, 1, 101, array( 'attribute_pa_finish' => 'black' ) ) );
		$this->assertCount( 1, wc_get_notices( 'error' ) );
		$this->assertGreaterThanOrEqual( 400, $this->rest( 'POST', '/wc/store/v1/cart/add-item', array( 'id' => 101 ) )->get_status() );
		$this->assertSame( array(), WC()->cart->get_cart() );

		$this->act_as( 'manager' );
		$this->assertStringContainsString( '[cwchoice_configurator product=&quot;100&quot;]', $this->product_page() );
	}

	private function publish(): void {
		DefinitionStore::publish( 'cable@7', array( 'placement' => 'manual' ) );
	}

	private function page( string $content ): int {
		return (int) wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Build',
				'post_content' => $content,
			)
		);
	}

	/** What stands in the place of the add form. */
	private function product_page(): string {
		$GLOBALS['product'] = wc_get_product( 100 );
		ob_start();
		woocommerce_template_single_add_to_cart();

		return (string) ob_get_clean();
	}
}
