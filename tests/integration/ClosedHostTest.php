<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\Form;
use Casoware\CustomChoices\Tests\Support\Selections;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use stdClass;

/** What a guest gets to know about the choices of a product whose page they cannot open: nothing, whatever they ask. */
#[Group( 'Q05a' )]
final class ClosedHostTest extends StoreTestCase {
	private const LABEL = 'How long is it';

	/**
	 * @param array<string, int>                $target        Of the definition.
	 * @param array<int, array<string, string>> $catalog       What closes the product or its variation.
	 * @param array{post_status?: string, post_password?: string} $post The same, in the post of the product.
	 * @param bool                              $is_other_host Whether the guest names an open product beside the variation.
	 */
	#[DataProvider( 'closed' )]
	public function test_no_answer_has_the_choices_of_a_closed_product( ?int $variation_id, array $target, array $catalog, array $post, bool $is_other_host = false ): void {
		self::publish( $target );
		$selection = json_decode( Selections::cable() );

		if ( null === $variation_id ) {
			unset( $selection->variationId );
		}

		// The same requests show the choices while the product is open.
		foreach ( $this->answers( $selection ) as $way => $answer ) {
			$this->assertStringContainsString( self::LABEL, $answer, $way );
		}

		$this->patch_catalog( $catalog );

		if ( array() !== $post ) {
			wp_update_post( array( 'ID' => 100 ) + $post );
		}

		$this->next_request( null );
		$broken          = clone $selection;
		$broken->answers = (object) array( 'nothing' => 'x' );

		if ( $is_other_host ) {
			$selection->hostId = 300;
			$broken->hostId    = 300;
		}

		foreach ( array( $selection, $broken ) as $asked ) {
			foreach ( $this->answers( $asked ) as $way => $answer ) {
				$this->assertFalse( str_contains( $answer, self::LABEL ) || str_contains( $answer, 'Sleeve' ), "$way: " . substr( $answer, 0, 300 ) );
			}
		}
	}

	/**
	 * @return array<string, array{0: int|null, 1: array<string, int>, 2: array<int, array<string, string>>, 3: array<string, string>, 4?: bool}>
	 */
	public static function closed(): array {
		$product   = array( 'productId' => 100 );
		$variation = array( 'variationId' => 101 );

		return array(
			'only a part'                        => array( 101, $product, array( 100 => array( 'salesMode' => 'component_only' ) ), array() ),
			'not sold at all'                    => array( 101, $product, array( 100 => array( 'salesMode' => 'disabled' ) ), array() ),
			'without a variation'                => array( null, $product, array( 100 => array( 'salesMode' => 'component_only' ) ), array() ),
			'a draft'                            => array( 101, $product, array(), array( 'post_status' => 'draft' ) ),
			'behind a password'                  => array( 101, $product, array(), array( 'post_password' => 'secret' ) ),
			'a variation that is only a part'    => array( 101, $variation, array( 101 => array( 'salesMode' => 'component_only' ) ), array() ),
			'a variation that is switched off'   => array( 101, $variation, array( 101 => array( 'publication' => 'private' ) ), array() ),
			'a closed variation of another host' => array( 101, $variation, array( 100 => array( 'salesMode' => 'component_only' ) ), array(), true ),
			'a variation of a draft, elsewhere'  => array( 101, $variation, array(), array( 'post_status' => 'draft' ), true ),
		);
	}

	/**
	 * Not even that it has choices: neither the revisions in force nor what is wrong with a definition or a selection.
	 *
	 * @param array<string, int>                $target
	 * @param array<int, array<string, string>> $catalog
	 * @param array{post_status?: string, post_password?: string} $post
	 */
	#[DataProvider( 'closed' )]
	public function test_the_answer_is_the_same_when_there_are_no_choices( ?int $variation_id, array $target, array $catalog, array $post, bool $is_other_host = false ): void {
		$this->patch_catalog( $catalog );

		if ( array() !== $post ) {
			wp_update_post( array( 'ID' => 100 ) + $post );
		}

		$selections = array( json_decode( Selections::cable() ), json_decode( Selections::cable() ), json_decode( Selections::cable() ) );
		unset( $selections[1]->answers->length );
		$selections[2]->definitionRevision = 'cable@6'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- Of the document.

		foreach ( $selections as $selection ) {
			$selection->hostId = $is_other_host ? 300 : 100; // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- Of the document.

			if ( null === $variation_id ) {
				unset( $selection->variationId );
			}
		}

		$quotes = function () use ( $selections ): array {
			$this->next_request( null );

			return array_map( fn( stdClass $asked ): array => (array) $this->rest( 'POST', '/casoware-custom-choices/v1/quote', array( 'selection' => $asked ) )->get_data(), $selections );
		};
		$native = function (): array {
			$said = array();

			foreach ( array( 100, 101 ) as $id ) {
				$said[] = (string) wp_json_encode( $this->rest( 'POST', '/wc/store/v1/cart/add-item', array( 'id' => $id, 'quantity' => 1 ) )->get_data() ); // phpcs:ignore WordPress.Arrays -- Short.
				apply_filters( 'woocommerce_add_to_cart_validation', true, $id, 1 );
				$said[] = (string) wp_json_encode( wc_get_notices( 'error' ) );
				wc_clear_notices();
			}

			return $said;
		};
		$before = $quotes();
		self::publish( $target );

		$this->assertSame( $before, $quotes() );
		$this->assertSame( array( array( 'host' ) ), array_values( array_unique( array_map( static fn( array $quote ): array => array_column( $quote['issues'], 'path' ), $before ), SORT_REGULAR ) ) );

		if ( ! $is_other_host ) {
			$this->assertStringNotContainsString( 'choose the options', implode( "\n", $native() ) );
		}
	}

	/** The reason stays, so that a page that is still open can say it. */
	public function test_the_reason_is_told_without_the_choices(): void {
		self::publish( array( 'productId' => 100 ) );
		$this->patch_catalog( array( 100 => array( 'salesMode' => 'component_only' ) ) );
		$quote = $this->rest( 'POST', '/casoware-custom-choices/v1/quote', array( 'sequence' => 4, 'selection' => json_decode( Selections::cable() ) ) ); // phpcs:ignore WordPress.Arrays -- Short.
		$data  = $quote->get_data();

		$this->assertSame( array( 403, 'cwchoice_component_only', 4, false, 'component_only' ), array( $quote->get_status(), $data['code'], $data['sequence'], $data['valid'], $data['issues'][0]['error'] ) );
	}

	/**
	 * Everything that answers a visitor with the choices of the product that they name.
	 *
	 * @return array<string, string>
	 */
	private function answers( stdClass $selection ): array {
		$_POST = wp_slash( Form::fields_of( $selection ) );
		$form  = $this->capture( static fn() => do_action( 'wc_ajax_cwchoice_form' ) )['output'];
		$_POST = array();
		$body  = array( 'selection' => $selection );
		$query = isset( $selection->variationId ) ? '?variation=101' : ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- Of the document.

		return array(
			'wc-ajax' => $form,
			'form'    => (string) wp_json_encode( $this->rest( 'GET', "/casoware-custom-choices/v1/products/$selection->hostId/form$query" )->get_data() ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- Of the document.
			'quote'   => (string) wp_json_encode( $this->rest( 'POST', '/casoware-custom-choices/v1/quote', $body )->get_data() ),
		);
	}

	/**
	 * @param array<string, int> $target Of the definition of the cable.
	 */
	private static function publish( array $target ): void {
		$document                  = json_decode( DefinitionStore::fixture( 'cable@7' ) );
		$document->nodes[0]->label = self::LABEL;

		DefinitionStore::publish(
			'cable@7',
			array(
				'nodes'   => $document->nodes,
				'targets' => (object) array(
					'include' => array( (object) $target ),
					'exclude' => array(),
				),
			)
		);
	}
}
