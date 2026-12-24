<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Storefront\FormHandler;
use Casoware\CustomChoices\Storefront\FormRenderer;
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

	/** @var array<string, array<string, string>> Toggles that the selection answers, by name. */
	private array $toggles = array();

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

		$sent   = Form::fields_of( $given ) + $fields;

		$this->toggles[ $name ] = $sent['cwchoice']['toggles'] ?? array();
		$this->pages[ $name ]   = $this->submit( $sent );
	}

	public function commit( string $name ): Answer {
		return $this->confirm( $this->pages[ $name ], $this->toggles[ $name ] );
	}

	public function edit( string $group_id, stdClass $answers ): Answer {
		$host = json_decode( LiveCart::groups()->groups()[ $group_id ]->selection )->hostId;
		$form = $this->show( $host, array( FormHandler::EDIT => $group_id ) );

		return $this->confirm( $this->submit( array_replace_recursive( $form->fields(), Form::fields_of( (object) array( 'answers' => $answers ) ) ) ) );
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

		// The renderer lives as long as a page.
		foreach ( $GLOBALS['wp_filter']['woocommerce_before_add_to_cart_button']->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof FormRenderer ) {
					( new ReflectionProperty( FormRenderer::class, 'shown' ) )->setValue( $callback['function'][0], array() );
					( new ReflectionProperty( FormRenderer::class, 'states' ) )->setValue( $callback['function'][0], array() );
				}
			}
		}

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

	/**
	 * Press the button on the page with the price.
	 *
	 * @param array<string, string>|null $toggles The form says "off" about a toggle that nobody has touched. A selection
	 *                                            of a vector leaves it out, so the submission does too. Null for a form
	 *                                            that was sent as a whole from the start.
	 */
	private function confirm( Form $page, ?array $toggles = null ): Answer {
		$fields = $page->fields();

		if ( null !== $toggles && isset( $fields['cwchoice']['toggles'] ) ) {
			$untouched                     = array_filter( $fields['cwchoice']['toggles'], static fn( string $value ): bool => '0' === $value );
			$fields['cwchoice']['toggles'] = array_diff_key( $fields['cwchoice']['toggles'], array_diff_key( $untouched, $toggles ) );
		}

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
