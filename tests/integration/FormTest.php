<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\Form;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Selections;
use Closure;
use RuntimeException;

/** The add form of a product with choices. */
final class FormTest extends StoreTestCase {
	private ClassicChannel $channel;

	protected function setUp(): void {
		parent::setUp();
		$this->channel = new ClassicChannel( $this->capture( ... ), fn() => $this->next_request() );
	}

	public function test_the_form_shows_the_choices_with_labels_and_prices(): void {
		DefinitionStore::publish( 'cable@7' );
		$form = $this->channel->show( 100 );

		$this->assertSame( array( 'length', 'sleeve', 'label', 'offer' ), $form->texts( '//*[@data-cwchoice-control]/@data-cwchoice-control' ) );
		$this->assertStringContainsString( '$9.00', implode( ' ', $form->texts( '//select[@name="cwchoice[answers][length]"]/option' ) ) );
		$this->assertSame( array( '100', 'cable@7' ), array( $form->fields()['cwchoice']['hostId'], $form->fields()['cwchoice']['definitionRevision'] ) );
		$this->assertSame( array(), $form->errors() );
		$this->assert_every_control_has_a_name( $form );

		// The same amounts relative to the long one.
		$nodes                = json_decode( DefinitionStore::fixture( 'cable@7' ) )->nodes;
		$nodes[0]->relativeTo = 'long';
		DefinitionStore::publish_next( 'cable@7', array( 'nodes' => $nodes ) );
		$this->assertSame( array( 'Please choose', 'Standard (- $9.00)', 'Long (+ $0.00)' ), $this->channel->show( 100 )->texts( '//select[@name="cwchoice[answers][length]"]/option' ) );
	}

	public function test_a_product_without_choices_keeps_its_form(): void {
		$this->assertSame( array(), $this->channel->show( 100 )->texts( '//*[@data-cwchoice-configurator]' ) );
	}

	/** Another plugin may call the hook again. Two forms in one would send every answer twice. */
	public function test_the_choices_are_there_once(): void {
		DefinitionStore::publish( 'cable@7' );
		add_action( 'woocommerce_after_add_to_cart_button', static fn() => do_action( 'woocommerce_before_add_to_cart_button' ) );

		$this->assertCount( 1, $this->channel->show( 100 )->texts( '//*[@data-cwchoice-configurator]' ) );
	}

	public function test_what_the_merchant_wrote_is_text(): void {
		$text       = '<img src=x onerror=alert(1)>"\'';
		$definition = json_decode( DefinitionStore::fixture( 'cable@7' ), false );

		foreach ( $definition->nodes as $node ) {
			$node->label = $text;
		}

		DefinitionStore::publish( 'cable@7', array( 'nodes' => $definition->nodes ) );
		$form = $this->channel->show( 100 );

		$this->assertSame( array(), $form->texts( '//*[@data-cwchoice-configurator]//img[@onerror]' ) );
		$this->assertStringContainsString( $text, $form->texts( '//label[@for="cwchoice-100-length"]' )[0] );
	}

	public function test_what_the_shopper_wrote_is_text(): void {
		DefinitionStore::publish( 'cable@7' );
		$this->channel->quote( 'A', Selections::cable( 2, array( 'label' => '"><b>x</b>' ) ) );
		$form = $this->page( 'A' );

		$this->assertSame( '"><b>x</b>', $form->fields()['cwchoice']['answers']['label'] );
		$this->assertSame( array(), $form->texts( '//*[@data-cwchoice-configurator]//b' ) );
	}

	/** Nothing the shopper entered is lost, and each mistake is named at the top and at its control. */
	public function test_a_missing_answer_is_named_and_the_others_stay(): void {
		DefinitionStore::publish( 'cable@7' );
		$this->channel->quote( 'A', Selections::cable( 2, array( 'length' => '' ) ) );
		$form = $this->page( 'A' );

		$this->assertCount( 1, $form->errors() );
		$this->assertSame( array( '#cwchoice-100-length' ), $form->texts( '//*[@data-cwchoice-messages]//a/@href' ) );
		$this->assertSame( $form->errors(), $form->texts( '//*[@id="cwchoice-100-length-error"]' ) );
		$this->assertSame( array( 'true' ), $form->texts( '//*[@id="cwchoice-100-length"]/@aria-invalid' ) );
		$this->assertSame( array( '1', 'BENCH', '300' ), array( $form->fields()['cwchoice']['toggles']['sleeve'], $form->fields()['cwchoice']['answers']['label'], $form->fields()['cwchoice']['choices']['offer']['product'] ) );
		$this->assertSame( array( '2', 'black' ), array( $form->fields()['quantity'], $form->fields()['attribute_pa_finish'] ) );
		$this->assertArrayNotHasKey( 'cwchoice_quote', $form->fields() );
	}

	public function test_the_price_is_shown_before_it_is_agreed_to(): void {
		DefinitionStore::publish( 'cable@7' );
		$this->channel->quote( 'A', Selections::cable() );

		$form = $this->page( 'A' );
		$this->assertSame( array( '$121.20' ), $form->texts( '//*[@data-cwchoice-total]' ) );
		$this->assertSame( array( 'Subtotal for 2' ), $form->texts( '//*[@data-cwchoice-title]' ) );
		$this->assertSame( array( 'You save $4.00 because of your choices.' ), $form->texts( '//*[@data-cwchoice-notes]/p' ) );
		$this->assertSame( array(), WC()->cart->get_cart() );
	}

	/** A changed answer on the page with the price is another offer, which the shopper has to see first. */
	public function test_a_change_on_the_page_with_the_price_is_shown_again(): void {
		DefinitionStore::publish( 'cable@7' );
		$this->channel->quote( 'A', Selections::cable() );
		$fields = $this->page( 'A' )->fields();

		$fields['cwchoice']['toggles']['sleeve'] = '0';
		$form                                    = $this->submit( $fields );

		$this->assertCount( 1, $form->errors() );
		$this->assertSame( array( '$115.20' ), $form->texts( '//*[@data-cwchoice-total]' ) );
		$this->assertSame( array(), WC()->cart->get_cart() );
		$this->submit( $form->fields(), false );
		$this->assertSame( array( 7600, 1800, 500, 1620 ), array_column( array_values( LiveCart::rows() )[0], 3 ) );
	}

	public function test_a_review_ends_after_fifteen_minutes(): void {
		$this->fix_clock( '2026-01-01 12:00:00' );
		DefinitionStore::publish( 'cable@7' );
		$this->channel->quote( 'A', Selections::cable() );
		$fields = $this->page( 'A' )->fields();

		$this->fix_clock( '2026-01-01 12:14:59' );
		$this->assertSame( array( '$121.20' ), $this->channel->show( 100, array( 'cwchoice_review' => $fields['cwchoice_review'] ) )->texts( '//*[@data-cwchoice-total]' ) );

		$this->fix_clock( '2026-01-01 12:15:00' );
		$this->assertSame( array( 'Your choices are no longer stored. Please choose again.' ), $this->channel->show( 100, array( 'cwchoice_review' => $fields['cwchoice_review'] ) )->errors() );

		// The page that is still open has the choices. They get a new price to agree to.
		$this->assertSame( array( '$121.20' ), $this->submit( $fields )->texts( '//*[@data-cwchoice-total]' ) );
		$this->assertSame( array(), WC()->cart->get_cart() );
	}

	/** The token of a review is worth nothing in another session. */
	public function test_a_form_on_another_site_cannot_buy(): void {
		DefinitionStore::publish( 'cable@7' );
		$this->channel->quote( 'A', Selections::cable() );
		$fields = $this->page( 'A' )->fields();
		$this->act_as( null );

		$this->submit( $fields );
		$this->assertSame( array(), WC()->cart->get_cart() );
	}

	public function test_an_edit_starts_with_the_choices_in_the_cart(): void {
		DefinitionStore::publish( 'cable@7' );
		$group = LiveCart::add( Selections::cable() );
		$this->next_request();
		$form   = $this->channel->show( 100, array( 'cwchoice_edit' => $group->id ) );
		$fields = $form->fields();

		$this->assertSame( array( $group->id, '1', 'long', '2', 'black' ), array( $fields['cwchoice_group'], $fields['cwchoice_version'], $fields['cwchoice']['answers']['length'], $fields['quantity'], $fields['attribute_pa_finish'] ) );
		$this->assertSame( array( 'Update cart' ), $form->texts( '//button[contains(@class, "single_add_to_cart_button")]' ) );
		$this->assertCount( 1, $this->channel->show( 100, array( 'cwchoice_edit' => 'gone' ) )->errors() );
	}

	public function test_a_group_that_changed_since_the_edit_began_is_not_overwritten(): void {
		DefinitionStore::publish( 'cable@7' );
		$group = LiveCart::add( Selections::cable() );
		$this->next_request();
		$page = $this->submit( $this->channel->show( 100, array( 'cwchoice_edit' => $group->id ) )->fields() );
		LiveCart::groups()->quantity( 'request-elsewhere', $group->id, 1, 3 );
		$this->next_request();

		$this->assertNotSame( array(), $this->submit( $page->fields() )->errors() );
		$this->assertSame( 3, LiveCart::rows()[ $group->id ][0][2] );
	}

	/** The question about a chosen product is open, the ones of the other options are not sent. */
	public function test_attributes_are_asked_for_the_chosen_product_only(): void {
		DefinitionStore::publish( 'lamp@1' );
		$form = $this->channel->show( 800 );

		$this->assertNotSame( array(), $form->texts( '//fieldset[@data-cwchoice-for and @disabled]' ) );
		$this->assertArrayNotHasKey( 'bindingAttributes', $form->fields()['cwchoice'] );
	}

	/** The script takes over the markup of single controls, so it is the same as on the page. */
	public function test_the_script_gets_the_same_markup(): void {
		DefinitionStore::publish( 'cable@7' );
		$fields = Form::fields_of( json_decode( Selections::cable() ) );
		$answer = $this->fragment( $fields );
		$form   = Form::read( "<form class='cart'>{$answer['output']}</form>" );

		$this->assertEquals( $fields['cwchoice'], $form->fields()['cwchoice'] );
		$this->assertSame( array(), WC()->cart->get_cart() );

		wp_update_post(
			array(
				'ID'          => 100,
				'post_status' => 'draft',
			)
		);
		$this->assertSame( '', $this->fragment( $fields )['output'] );
	}

	public function test_a_theme_can_replace_a_template(): void {
		DefinitionStore::publish( 'cable@7' );
		$folder = get_stylesheet_directory() . '/casoware-custom-choices/fields';
		wp_mkdir_p( $folder );
		file_put_contents( "$folder/toggle.php", '<p class="own-toggle"><?php echo esc_html( $view["label"] ); ?></p>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- A file of the test store.

		try {
			$this->assertCount( 1, $this->channel->show( 100 )->texts( '//p[@class="own-toggle"]' ) );
		} finally {
			unlink( "$folder/toggle.php" ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- As above.
			rmdir( $folder ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- As above.
			rmdir( dirname( $folder ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- As above.
		}
	}

	/**
	 * The form shows what it had to leave out, and a purchase of it is refused in every channel all the same.
	 */
	public function test_answers_that_another_one_rules_out_are_cleared_and_named(): void {
		$this->publish_with_rules();
		$selection = Selections::cable();
		$this->channel->quote( 'A', $selection );
		$form = $this->page( 'A' );

		$this->assertCount( 2, $form->errors() );
		$this->assertSame(
			array( 'Sleeve: Long cables have no sleeve.', 'Label text: There is no room for it.' ),
			$form->texts( '//*[@data-cwchoice-removed]//li' )
		);
		$this->assertArrayNotHasKey( 'cwchoice_quote', $form->fields() );
		$this->assertArrayNotHasKey( 'toggles', $form->fields()['cwchoice'] );
		$this->assertArrayNotHasKey( 'label', $form->fields()['cwchoice']['answers'] );
		$this->assertSame( array( 'long', '300' ), array( $form->fields()['cwchoice']['answers']['length'], $form->fields()['cwchoice']['choices']['offer']['product'] ) );

		// The price is shown only now, and agreed to with the third press.
		$priced = $this->submit( $form->fields() );
		$this->assertSame( array(), $priced->errors() );
		$this->assertSame( array(), $priced->texts( '//*[@data-cwchoice-removed]//li' ) );
		$this->assertSame( array(), WC()->cart->get_cart() );
		$this->submit( $priced->fields(), false );
		$this->assertCount( 1, LiveCart::rows() );
	}

	public function test_a_purchase_with_a_ruled_out_answer_is_refused_in_both_channels(): void {
		$this->publish_with_rules();
		$selection = Selections::cable();
		$fields    = Form::fields_of( json_decode( $selection ) ) + $this->channel->show( 100 )->fields();

		// The shopper agreed to the price of what is possible, and sends the rest with it.
		$fields['cwchoice_review'] = $this->submit( $fields )->fields()['cwchoice_review'];
		$fields['cwchoice_quote']  = LiveCart::fingerprint(
			Selections::cable(
				2,
				array(
					'sleeve' => false,
					'label'  => '',
				)
			)
		);
		$this->assertNotSame( '', $fields['cwchoice_quote'] );
		$this->assertNotSame( array(), $this->submit( $fields )->errors() );
		$this->assertSame( array(), WC()->cart->get_cart() );

		$store = new StoreApiChannel( $this->rest( ... ) );
		$store->quote( 'A', $selection );
		$this->assertContains( 'inactive_answer', array_column( $store->commit( 'A' )->issues, 'error' ) );
		$this->assertSame( array(), WC()->cart->get_cart() );
	}

	/** The adapter went out of stock, which may be over in a minute. The shopper decides what to do about it. */
	public function test_a_choice_that_is_out_of_stock_stays_with_its_error(): void {
		DefinitionStore::publish( 'cable@7' );
		$this->patch_catalog(
			array(
				300 => array(
					'stock'  => 0,
					'status' => 'outofstock',
				),
			)
		);
		$this->channel->quote( 'A', Selections::cable() );
		$form = $this->page( 'A' );

		$this->assertNotSame( array(), $form->errors() );
		$this->assertSame( array(), $form->texts( '//*[@data-cwchoice-removed]//li' ) );
		$this->assertSame( '300', $form->fields()['cwchoice']['choices']['offer']['product'] );
	}

	/** A excludes B and B excludes C: without B nothing speaks against C. */
	public function test_only_what_is_really_impossible_goes(): void {
		$this->publish_with_rules(
			array(
				self::rule( 'a', array( 'eq' => array( array( 'field' => 'length' ), 'long' ) ), array( 'disable' => array( 'field' => 'sleeve' ) ), 'No sleeve.' ),
				self::rule( 'b', array( 'eq' => array( array( 'field' => 'sleeve' ), true ) ), array( 'hide' => array( 'field' => 'label' ) ), 'No label.' ),
			)
		);
		$this->channel->quote( 'A', Selections::cable() );
		$form = $this->page( 'A' );

		$this->assertSame( array( 'Sleeve: No sleeve.' ), $form->texts( '//*[@data-cwchoice-removed]//li' ) );
		$this->assertSame( 'BENCH', $form->fields()['cwchoice']['answers']['label'] );
	}

	/**
	 * The label, which is free here, and the sleeve are not asked for with a long cable. A question that was in view belongs
	 * to the shopper, also when it is empty. A default that costs nothing goes without a word, because it comes back.
	 */
	public function test_a_default_is_there_whenever_its_question_appears(): void {
		$definition = json_decode( DefinitionStore::fixture( 'cable@7' ), false );

		$definition->nodes[0]->default = 'long';
		$definition->nodes[1]->default = true;
		$definition->nodes[2]->default = 'BENCH';
		unset( $definition->nodes[2]->bindings );
		$is_long = array( 'eq' => array( array( 'field' => 'length' ), 'long' ) );
		DefinitionStore::publish(
			'cable@7',
			array(
				'nodes' => $definition->nodes,
				'rules' => array(
					self::rule( 'sleeve', $is_long, array( 'hide' => array( 'field' => 'sleeve' ) ), 'It has one.' ),
					self::rule( 'label', $is_long, array( 'hide' => array( 'field' => 'label' ) ), 'There is no room for it.' ),
				),
			)
		);
		$form = $this->channel->show( 100 );

		$this->assertSame( array( 'length' => 'long' ), $form->fields()['cwchoice']['answers'] );
		$this->assertSame( array(), $form->errors() );
		$this->assertArrayNotHasKey( 'toggles', $form->fields()['cwchoice'] );

		$answer  = function ( ?string $shown, string $length, string $label, bool $has_sleeve = false ): Form {
			$fields                        = Form::fields_of( json_decode( Selections::cable() ) );
			$fields['cwchoice']['answers'] = array(
				'length' => $length,
				'label'  => $label,
			);
			$fields['cwchoice']['toggles'] = array( 'sleeve' => $has_sleeve ? '1' : '0' );

			return Form::read( "<form class='cart'>{$this->fragment( $fields + ( null === $shown ? array() : array( 'cwchoice_shown' => $shown ) ) )['output']}</form>" );
		};
		$answers = static fn( ?string $shown, string $length, string $label ): array => $answer( $shown, $length, $label )->fields()['cwchoice']['answers'];
		$removed = static fn( Form $form ): array => $form->texts( '//*[@data-cwchoice-removed]//*[self::p or self::li]' );

		$this->assertSame(
			array(
				'it appears'        => array( 'standard', 'BENCH' ),
				'it goes'           => array( 'long' ),
				'both were emptied' => array( '', '' ),
				'nobody knows'      => array( 'standard', '' ),
				'it was answered'   => array( 'standard', 'MINE' ),
			),
			array_map(
				array_values( ... ),
				array(
					'it appears'        => $answers( $form->fields()['cwchoice_shown'], 'standard', '' ),
					'it goes'           => $answers( 'length sleeve label offer', 'long', 'BENCH' ),
					'both were emptied' => $answers( 'length sleeve label offer', '', '' ),
					'nobody knows'      => $answers( null, 'standard', '' ),
					'it was answered'   => $answers( 'length sleeve label offer', 'standard', 'MINE' ),
				)
			)
		);

		$title = 'This choice was removed:';
		$this->assertSame(
			array(
				'only the default' => array(),
				'what was written' => array( $title, 'Label text: There is no room for it.' ),
				'one with a price' => array( $title, 'Sleeve: It has one.' ),
				'nobody knows'     => array( $title, 'Label text: There is no room for it.' ),
			),
			array_map(
				$removed,
				array(
					'only the default' => $answer( 'length sleeve label offer', 'long', 'BENCH' ),
					'what was written' => $answer( 'length sleeve label offer', 'long', 'MINE' ),
					'one with a price' => $answer( 'length sleeve label offer', 'long', 'BENCH', true ),
					'nobody knows'     => $answer( null, 'long', 'BENCH' ),
				)
			)
		);

		// Without JavaScript, the page after the press of the button has it, with the price that is agreed to.
		$fields = array( 'cwchoice_shown' => $form->fields()['cwchoice_shown'] ) + Form::fields_of( json_decode( Selections::cable() ) );

		$fields['cwchoice']['answers'] = array( 'length' => 'standard' );

		$page = $this->submit( $fields );
		$this->assertSame( array( 'standard', 'BENCH' ), array_values( $page->fields()['cwchoice']['answers'] ) );
		$this->assertSame( array(), $page->errors() );
		$this->submit( $page->fields(), false );
		$this->assertSame( 'BENCH', json_decode( array_values( LiveCart::groups()->groups() )[0]->selection )->answers->label );

		// Whatever the shopper agreed to before, the next page has nothing to say about a default that went.
		$fields = $this->submit( $fields )->fields();
		unset( $fields['cwchoice']['toggles'] );

		$fields['cwchoice']['answers']['length'] = 'long';

		$next = $this->submit( $fields );
		$this->assertSame( array( array(), array() ), array( $next->errors(), $removed( $next ) ) );
		$this->assertArrayHasKey( 'cwchoice_quote', $next->fields() );
	}

	/** Missing is not "off". The page with the price may not make one of the other, or it would not be the same offer. */
	public function test_a_yes_or_no_that_nobody_touched_has_no_answer(): void {
		DefinitionStore::publish( 'cable@7' );
		$selection = json_decode( Selections::cable() );
		unset( $selection->answers->sleeve );
		$this->channel->quote( 'A', (string) wp_json_encode( $selection ) );
		$fields = $this->page( 'A' )->fields();

		$this->assertArrayNotHasKey( 'toggles', $fields['cwchoice'] );
		$this->submit( $fields, false );
		$this->assertObjectNotHasProperty( 'sleeve', json_decode( array_values( LiveCart::groups()->groups() )[0]->selection )->answers );
	}

	public function test_a_yes_by_default_can_become_a_no(): void {
		$definition = json_decode( DefinitionStore::fixture( 'cable@7' ), false );

		$definition->nodes[1]->default = true;
		DefinitionStore::publish( 'cable@7', array( 'nodes' => $definition->nodes ) );
		$form = $this->channel->show( 100 );

		$this->assertSame( '1', $form->fields()['cwchoice']['toggles']['sleeve'] );
		// What is sent when the box is not ticked.
		$this->assertSame( array( '0' ), $form->texts( '//input[@type="hidden" and @name="cwchoice[toggles][sleeve]"]/@value' ) );
	}

	/**
	 * @param list<array<string, mixed>>|null $rules Without them, a long cable has no sleeve and no label.
	 */
	private function publish_with_rules( ?array $rules = null ): void {
		$is_long = array( 'eq' => array( array( 'field' => 'length' ), 'long' ) );

		DefinitionStore::publish(
			'cable@7',
			array(
				'rules' => $rules ?? array(
					self::rule( 'sleeve', $is_long, array( 'disable' => array( 'field' => 'sleeve' ) ), 'Long cables have no sleeve.' ),
					self::rule( 'label', $is_long, array( 'hide' => array( 'field' => 'label' ) ), 'There is no room for it.' ),
				),
			)
		);
	}

	/**
	 * @param array<string, mixed> $when
	 * @param array<string, mixed> $effect
	 * @return array<string, mixed>
	 */
	private static function rule( string $id, array $when, array $effect, string $reason ): array {
		return array(
			'id'     => $id,
			'when'   => $when,
			'then'   => array( $effect ),
			'reason' => $reason,
		);
	}

	private function assert_every_control_has_a_name( Form $form ): void {
		$ids = $form->texts( '//*[@data-cwchoice-configurator]//*[(self::input and not(@type="hidden")) or self::select]/@id' );
		$this->assertNotSame( array(), $ids );

		foreach ( $ids as $id ) {
			$this->assertNotSame( '', implode( '', $form->texts( "//label[@for='$id']" ) ), $id );
		}

		foreach ( $form->texts( '//fieldset' ) as $index => $text ) {
			$this->assertNotSame( '', $form->texts( '//fieldset/legend' )[ $index ] ?? '', $text );
		}
	}

	private function page( string $name ): Form {
		return Closure::bind( fn(): Form => $this->pages[ $name ], $this->channel, ClassicChannel::class )();
	}

	/**
	 * @param array<string, mixed> $fields
	 * @param bool                 $shows_form Whether the answer is the form again.
	 */
	private function submit( array $fields, bool $shows_form = true ): ?Form {
		try {
			return Closure::bind( fn(): Form => $this->submit( $fields ), $this->channel, ClassicChannel::class )();
		} catch ( RuntimeException $error ) {
			$this->assertFalse( $shows_form, $error->getMessage() );
			return null;
		}
	}

	/**
	 * @param array<string, mixed> $fields
	 * @return array{output: string, redirect: ?string}
	 */
	private function fragment( array $fields ): array {
		$_POST  = wp_slash( $fields );
		$answer = $this->capture( static fn() => do_action( 'wc_ajax_cwchoice_form' ) );
		$_POST  = array();

		return $answer;
	}
}
