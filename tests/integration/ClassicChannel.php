<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Storefront\FormHandler;
use Casoware\CustomChoices\Storefront\FormRenderer;
use Casoware\CustomChoices\Storefront\Placement;
use Casoware\CustomChoices\Tests\Support\Form;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Closure;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use WC_Product;

/**
 * The product page and the cart of a browser without JavaScript. Whatever it confirms comes out of the page that it
 * was shown, so the form has to carry every answer.
 */
final class ClassicChannel implements Channel {
	/** @var array<string, Form> The page with the price, by name. */
	private array $pages = array();

	/**
	 * @param Closure $capture      Of the test case.
	 * @param Closure $next_request Of the test case.
	 */
	public function __construct(
		private readonly Closure $capture,
		private readonly Closure $next_request,
	) {}

	public function quote( string $name, string $selection ): void {
		$given  = json_decode( $selection );
		$fields = array_diff_key( $this->show( $given->hostId )->fields(), array( 'cwchoice' => true ) );

		$this->pages[ $name ] = $this->submit( Form::fields_of( $given ) + $fields );
	}

	public function commit( string $name ): Answer {
		return $this->confirm( $this->pages[ $name ] );
	}

	public function edit( string $group_id, stdClass $answers ): Answer {
		return $this->change( $group_id, array( 'answers' => $answers ) );
	}

	public function choose( string $group_id, stdClass $choice ): Answer {
		return $this->change( $group_id, array( 'choices' => array( $choice ) ) );
	}

	/**
	 * @param array<string, mixed> $parts Of a selection, in place of what the form of the group has.
	 */
	private function change( string $group_id, array $parts ): Answer {
		$host = json_decode( LiveCart::groups()->groups()[ $group_id ]->selection )->hostId;
		$form = $this->show( $host, array( FormHandler::EDIT => $group_id ) );

		return $this->confirm( $this->submit( array_replace_recursive( $form->fields(), Form::fields_of( (object) $parts ) ) ) );
	}

	public function quantity( string $group_id, int $quantity ): Answer {
		WC()->cart->set_quantity( LiveCart::groups()->groups()[ $group_id ]->host_key, $quantity );

		return $this->notices();
	}

	public function undo( string $group_id ): Answer {
		WC()->cart->restore_cart_item( (string) array_key_last( WC()->cart->get_removed_cart_contents() ) );

		return $this->notices();
	}

	/**
	 * The add form of a product page.
	 *
	 * @param array<string, string> $query
	 */
	public function show( int $product_id, array $query = array() ): Form {
		$_GET = $query;
		query_posts( // phpcs:ignore WordPress.WP.DiscouragedFunctions -- The page of a product, as WordPress sets it up.
			array(
				'post_type' => 'product',
				'p'         => $product_id,
			)
		);
		$GLOBALS['product'] = wc_get_product( $product_id );

		self::new_page();

		if ( ! $GLOBALS['product'] instanceof WC_Product ) {
			throw new RuntimeException( "No product $product_id" );
		}

		ob_start();
		woocommerce_template_single_add_to_cart();
		$html = (string) ob_get_clean();

		$_GET = array();
		wp_reset_query(); // phpcs:ignore WordPress.WP.DiscouragedFunctions -- As above.

		return Form::read( $html );
	}

	/** The renderer and the placement live as long as a page. */
	public static function new_page(): void {
		foreach ( array( 'woocommerce_before_add_to_cart_button', 'wc_get_template' ) as $hook ) {
			foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$owner = is_array( $callback['function'] ) ? $callback['function'][0] : null;

					if ( $owner instanceof FormRenderer ) {
						( new ReflectionProperty( FormRenderer::class, 'states' ) )->setValue( $owner, array() );
					} elseif ( $owner instanceof Placement ) {
						( new ReflectionProperty( Placement::class, 'claimed' ) )->setValue( $owner, array() );
					}
				}
			}
		}
	}

	/**
	 * Send the form and follow the redirect to the product page.
	 *
	 * @param array<string, mixed> $fields
	 */
	private function submit( array $fields ): Form {
		$location = $this->post( $fields );
		wp_parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );

		if ( ! isset( $query[ FormHandler::REVIEW ] ) ) {
			throw new RuntimeException( "The form led to $location" );
		}

		return $this->show( (int) ( $fields['cwchoice']['hostId'] ?? 0 ), $query );
	}

	/** Press the button on the page with the price. */
	private function confirm( Form $page ): Answer {
		$fields = $page->fields();

		if ( ! isset( $fields['cwchoice_quote'] ) ) {
			return new Answer( $page->errors(), null );
		}

		$location = $this->post( $fields );
		wp_parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );

		return isset( $query[ FormHandler::REVIEW ] ) ? new Answer( $this->show( (int) $fields['cwchoice']['hostId'], $query )->errors(), null ) : $this->notices();
	}

	/**
	 * @param array<string, mixed> $fields
	 * @return string Where the answer leads.
	 */
	private function post( array $fields ): string {
		$_POST    = wp_slash( $fields );
		$_REQUEST = wp_slash( $fields );
		$response = ( $this->capture )(
			static function (): void {
				foreach ( $GLOBALS['wp_filter']['wp_loaded']->callbacks as $callbacks ) {
					foreach ( $callbacks as $callback ) {
						if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof FormHandler ) {
							$callback['function'][0]->handle();
						}
					}
				}
			}
		);
		$_POST    = array();
		$_REQUEST = array();
		( $this->next_request )();

		return $response['redirect'] ?? throw new RuntimeException( 'A form without JavaScript ends with a redirect.' );
	}

	/** Errors that WooCommerce shows on the next page. */
	private function notices(): Answer {
		$errors = array_column( wc_get_notices( 'error' ), 'notice' );
		wc_clear_notices();

		return new Answer( array_map( html_entity_decode( ... ), $errors ), null );
	}
}
