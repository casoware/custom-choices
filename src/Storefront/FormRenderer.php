<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use Casoware\CustomChoices\Cart\GroupCart;
use Casoware\CustomChoices\Cart\Reorders;
use Casoware\CustomChoices\Quote\Offer;
use Casoware\CustomChoices\Quote\OfferView;
use Casoware\CustomChoices\Quote\QuoteLimit;
use Casoware\CustomChoices\Quote\QuoteService;
use Casoware\CustomChoices\Quote\Rejection;
use Casoware\CustomChoices\Storefront\Fields\NumberFormat;
use WC_AJAX;
use WC_Product;
use WC_Product_Variable;
use WC_Product_Variation;
use WP_Block;
use WP_HTML_Tag_Processor;
use stdClass;

/**
 * Shows the choices of a product inside the add form of WooCommerce, in the classic template and in the block.
 *
 * phpcs:disable WordPress.Security.NonceVerification -- Reads which build to show. Both parameters only work with the
 * session that they came from.
 */
final class FormRenderer {
	private const HANDLE = 'cwchoice-configurator';

	/** Path of the main product in an offer. */
	private const HOST = 'host';

	/** @var array<int, FormState> By product. */
	private array $states = array();

	private readonly Dependents $dependents;

	private readonly Defaults $defaults;

	public function __construct(
		private readonly QuoteService $quotes,
		private readonly QuoteLimit $limit,
		private readonly GroupCart $groups,
		private readonly Reviews $reviews,
		private readonly FormHandler $handler,
		private readonly Placement $placement,
		private readonly Reorders $reorders,
	) {
		$this->dependents = new Dependents( $quotes );
		$this->defaults   = new Defaults( $quotes, $this->dependents );
	}

	public function register(): void {
		add_action( 'woocommerce_before_add_to_cart_button', array( $this, 'render' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'prepare_page' ) );
		add_action( 'template_redirect', array( $this, 'prevent_caching' ), 0 );
		add_action( 'wc_ajax_cwchoice_form', array( $this, 'answer' ) );

		// The controls of WooCommerce that belong to a build: attributes, quantity and button.
		add_filter( 'woocommerce_product_get_default_attributes', array( $this, 'chosen_attributes' ), 10, 2 );
		add_filter( 'woocommerce_quantity_input_args', array( $this, 'chosen_quantity' ), 10, 2 );
		add_filter( 'render_block_woocommerce/add-to-cart-with-options', array( $this, 'complete_block' ), 10, 3 );
		add_filter( 'woocommerce_product_single_add_to_cart_text', array( $this, 'button_text' ), 10, 2 );

		// Block themes make the whole page typographic, which would change "3x4" in what the shopper entered.
		add_filter( 'no_texturize_tags', static fn( mixed $tags ): array => array( ...(array) $tags, 'textarea' ) );
	}

	/** Inside the form of the current product. */
	public function render(): void {
		$product = $GLOBALS['product'] ?? null;

		if ( ! $product instanceof WC_Product || ! $this->placement->is_here( $product ) || ! $this->placement->claim( $product->get_id() ) ) {
			return;
		}

		if ( $this->is_paused( $product ) ) {
			Template::render( 'paused', array() );
			return;
		}

		self::enqueue();
		$this->show( $product, $this->state( $product ) );
	}

	/** Whether the product has a form, new configurations are paused and the page does not show one from the cart. */
	public function is_paused( WC_Product $product ): bool {
		return null !== $this->placement->of( $product ) && ! $this->quotes->accepts_new() && null === $this->requested( $product )?->group;
	}

	/** The styles belong into the head, which is written before the form. */
	public function prepare_page(): void {
		$product  = is_product() ? wc_get_product( get_queried_object_id() ) : null;
		$has_form = ( $product instanceof WC_Product && $this->placement->is_here( $product ) ) || ( is_singular() && array() !== FormPlaces::products( get_queried_object_id() ) );

		if ( $has_form && ( self::has_request() || $this->quotes->accepts_new() ) ) {
			self::enqueue();
		}
	}

	/** A page with a build shows what one shopper chose. */
	public function prevent_caching(): void {
		if ( self::has_request() ) {
			wc_maybe_define_constant( 'DONOTCACHEPAGE', true );
			nocache_headers();
		}
	}

	/**
	 * `?wc-ajax=cwchoice_form`: the form with the posted choices. The script asks for it when an answer changed what
	 * there is to choose, so that the markup always comes from the templates.
	 */
	public function answer(): void {
		$fields     = wp_unslash( $_POST );
		$submission = $this->handler->read( $fields );
		$product    = wc_get_product( $submission->host_id() );
		$group      = is_string( $fields['cwchoice_group'] ?? null ) && '' !== $fields['cwchoice_group'] ? sanitize_key( $fields['cwchoice_group'] ) : null;

		if ( ! $product instanceof WC_Product || ! $this->quotes->has_page( $submission->host_id(), $submission->variation_id() ) || null === $this->placement->of( $product ) || ( null === $group && ! $this->quotes->accepts_new() ) ) {
			wp_die( '', '', array( 'response' => 404 ) );
		}

		try {
			$this->limit->take( 'form' );
		} catch ( Rejection ) {
			wp_die( '', '', array( 'response' => 429 ) );
		}

		wc_nocache_headers();
		list( $submission, $shown ) = $this->opened( $submission, FormHandler::shown( $fields ) );
		$this->show( $product, $this->submitted( $submission, $this->offer( $submission, $group ), $group, (int) ( $fields['cwchoice_version'] ?? 0 ), $shown ) );
		wp_die( '', '', array( 'response' => 200 ) );
	}

	/**
	 * @param mixed $attributes By axis.
	 */
	public function chosen_attributes( mixed $attributes, mixed $product ): mixed {
		$state = $this->requested( $product );

		return null === $state || $state->is_fresh ? $attributes : $state->submission->attributes();
	}

	public function chosen_quantity( mixed $arguments, mixed $product ): mixed {
		$state = $this->requested( $product );

		return ! is_array( $arguments ) || null === $state || $state->is_fresh ? $arguments : array( 'input_value' => $state->submission->quantity() ) + $arguments;
	}

	/**
	 * The script of the block has a state of its own for the quantity and the button, and writes it into the page:
	 * the minimum quantity of the product, and "2 in cart" for what is in the cart already, which an edit always is.
	 *
	 * @param array<string, mixed> $block Parsed.
	 */
	public function complete_block( string $html, array $block, WP_Block $instance ): string {
		$state = $this->requested( wc_get_product( $instance->context['postId'] ?? 0 ) );
		$tags  = new WP_HTML_Tag_Processor( $html );

		if ( null === $state || $state->is_fresh || ! is_int( $state->submission->quantity() ) || ! $tags->next_tag( 'form' ) ) {
			return $html;
		}

		$context = self::block_context( $tags );

		if ( is_array( $context['quantity'] ?? null ) ) {
			self::set_block_context( $tags, array( 'quantity' => array_fill_keys( array_keys( $context['quantity'] ), $state->submission->quantity() ) ) + $context );
		}

		while ( null !== $state->group && $tags->next_tag() ) {
			$context = self::block_context( $tags );

			if ( isset( $context['inTheCartText'], $context['addToCartText'] ) ) {
				self::set_block_context(
					$tags,
					array(
						'inTheCartText' => $context['addToCartText'],
						'tempQuantity'  => 0,
					) + $context
				);
			} elseif ( 'state.addToCartAriaLabel' === $tags->get_attribute( 'data-wp-bind--aria-label' ) || 'actions.handlePressedState' === $tags->get_attribute( 'data-wp-on--click' ) ) {
				// It would read "Add to cart". Without it the button is called what it says.
				$tags->remove_attribute( 'data-wp-bind--aria-label' );
				$tags->remove_attribute( 'aria-label' );
			}
		}

		return $tags->get_updated_html();
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function block_context( WP_HTML_Tag_Processor $tags ): array {
		$context = json_decode( (string) $tags->get_attribute( 'data-wp-context' ), true );

		return is_array( $context ) ? $context : array();
	}

	/**
	 * @param array<string, mixed> $context Complete.
	 */
	private static function set_block_context( WP_HTML_Tag_Processor $tags, array $context ): void {
		$tags->set_attribute( 'data-wp-context', (string) wp_json_encode( $context, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP ) );
	}

	public function button_text( mixed $text, mixed $product ): mixed {
		return null === $this->requested( $product )?->group ? $text : __( 'Update cart', 'casoware-custom-choices' );
	}

	private function show( WC_Product $product, FormState $state ): void {
		$id     = $product->get_id();
		$offer  = null === $state->offer->plan ? $this->form_of( $id, $state->submission ) : $state->offer;
		$form   = new FormView( $id, $offer, $state->submission, $state->is_submitted() ? $state->refused ?? $state->offer : null );
		$quote  = new OfferView( $state->offer );
		$errors = $form->errors();

		foreach ( array_diff( $state->messages, array_column( $errors, 'message' ) ) as $message ) {
			array_unshift( $errors, self::error( $message ) );
		}

		Template::render(
			'configurator',
			array(
				'id'      => FormView::id( $id, 'form' ),
				'product' => $id,
				'config'  => self::config( $state->is_fresh && ( 0 !== $state->submission->host_id() || in_array( true, array_column( $quote->issues(), 'soldOut' ), true ) ), $state->again ),
				'hidden'  => array(
					// Always there, because without it every question counts as one that the shopper has seen.
					FormHandler::SHOWN => implode( ' ', array_column( array_filter( $offer->plan?->form() ?? array(), static fn( array $control ): bool => $control['visible'] ), 'path' ) ),
				) + array_filter(
					array(
						'cwchoice[hostId]'             => (string) $id,
						'cwchoice[definitionRevision]' => (string) $offer->plan?->revisions,
						'cwchoice_group'               => (string) $state->group,
						'cwchoice_version'             => null === $state->group ? '' : (string) $state->version,
						'cwchoice_review'              => $state->token,
						FormHandler::PLACED            => $this->placement->is_placing( $id ) ? '1' : '',
						// What was left out has to be looked at first.
						'cwchoice_quote'               => '' === $state->token || null !== $state->refused ? '' : (string) $state->offer->plan?->quote_fingerprint,
					),
					static fn( string $value ): bool => '' !== $value
				),
				'stock'   => null === $state->submission->variation_id() ? self::sold_out( $product ) : '',
				'message' => array(
					'id'     => FormView::id( $id, 'messages' ),
					'errors' => $errors,
					'notice' => self::notice( $state ),
				),
				'changes' => null === $state->changes ? null : array( 'id' => FormView::id( $id, 'changes' ) ) + $state->changes,
				'fields'  => $form->fields(),
				'removed' => $state->removed,
				'numbers' => $state->adjusted,
				'summary' => $state->is_fresh || ( null !== $state->refused && $state->is_submitted() ) ? null : self::summary( $quote ),
			)
		);
	}

	/**
	 * The form shows the total. Beside it stands what nothing else on the page says: that it is for several units, and the
	 * notes of the lines, each with the name of its product or choice. View.showSummary() writes the same.
	 *
	 * @return array{lines: list<array<string, mixed>>, total: string, suffix: string, title: string, notes: list<string>}|null
	 */
	private static function summary( OfferView $quote ): ?array {
		$summary = $quote->summary();

		if ( null === $summary ) {
			return null;
		}

		$title = __( 'Subtotal', 'casoware-custom-choices' );
		$notes = array();

		foreach ( $summary['lines'] as $line ) {
			$is_host = self::HOST === $line['path'];
			$name    = null !== $line['units'] || in_array( $line['label'], array( '', $line['name'] ), true ) ? $line['name'] : "{$line['label']}: {$line['name']}";
			$title   = $is_host && $line['units'] > 1 ? sprintf( self::total_for(), number_format_i18n( $line['units'] ) ) : $title;
			$notes   = array( ...$notes, ...array_map( static fn( string $note ): string => $is_host ? $note : "$name: $note", $line['notes'] ) );
		}

		return $summary + array(
			'title' => $title,
			'notes' => $notes,
		);
	}

	private static function total_for(): string {
		/* translators: %s: number of units of the main product that the price is for. */
		return __( 'Subtotal for %s', 'casoware-custom-choices' );
	}

	/**
	 * What WooCommerce says as soon as a variation is chosen, when it says the same of each of them. Empty otherwise. A
	 * product without variations has no form when it is out of stock.
	 */
	private static function sold_out( WC_Product $product ): string {
		$text = '';

		foreach ( $product instanceof WC_Product_Variable ? $product->get_children() : array() as $id ) {
			$variation = wc_get_product( $id );

			if ( ! $variation instanceof WC_Product_Variation ) {
				continue;
			}

			if ( $variation->is_in_stock() ) {
				return '';
			}

			$text = '' === $text ? wp_strip_all_tags( (string) ( $variation->get_availability()['availability'] ?? '' ) ) : $text;
		}

		return $text;
	}

	private static function notice( FormState $state ): string {
		return match ( true ) {
			null !== $state->refused => '',
			'' !== $state->token && $state->offer->is_valid() && null === $state->group => __( 'Please check your choices and the price. Then add the product to your cart.', 'casoware-custom-choices' ),
			'' !== $state->token && $state->offer->is_valid() => __( 'Please check your choices and the price. Then update your cart.', 'casoware-custom-choices' ),
			default => '',
		};
	}

	/**
	 * @return array{message: string, target: string}
	 */
	private static function error( string $message ): array {
		return array(
			'message' => $message,
			'target'  => '',
		);
	}

	private function offer( Submission $submission, ?string $group ): Offer {
		return $this->quotes->quote( $submission->json(), $group );
	}

	/**
	 * Options can belong to only some variations of a product. The page then opened without any, and the choice of such a
	 * variation comes without the revision. The form shows its options for the first time, with the defaults of the
	 * merchant. Anything else stays as it was submitted.
	 *
	 * @param list<string>|null $shown See submitted().
	 * @return array{Submission, list<string>|null} With what was shown before.
	 */
	private function opened( Submission $submission, ?array $shown ): array {
		$selection = json_decode( $submission->json() );

		if ( ! $selection instanceof stdClass || isset( $selection->definitionRevision ) || 0 === $submission->host_id() ) {
			return array( $submission, $shown );
		}

		$plan = $this->form_of( $submission->host_id(), $submission )->plan;

		if ( null === $plan || '' === $plan->revisions ) {
			return array( $submission, $shown );
		}

		$selection->definitionRevision = $plan->revisions;
		$selection->answers            = new stdClass();
		$selection->choices            = array();

		return array( Submission::from_json( (string) wp_json_encode( $selection ) ), array() );
	}

	/** What the form shows for the chosen variation, whatever else was submitted. */
	private function form_of( int $product_id, Submission $submission ): Offer {
		$variation = $submission->variation_id();

		return $this->quotes->has_page( $product_id, $variation ) ? $this->quotes->form( $product_id, $variation, $submission->attributes() ) : $this->quotes->form( $product_id );
	}

	/** The build that this page was asked to show, or null for an ordinary page. */
	private function requested( mixed $product ): ?FormState {
		return self::has_request() && $product instanceof WC_Product && ( $this->placement->is_placing( $product->get_id() ) || self::is_page_of( $product->get_id() ) ) ? $this->state( $product ) : null;
	}

	private static function is_page_of( int $product_id ): bool {
		return is_product() && get_queried_object_id() === $product_id;
	}

	private static function has_request(): bool {
		return isset( $_GET[ FormHandler::REVIEW ] ) || isset( $_GET[ FormHandler::EDIT ] );
	}

	private function state( WC_Product $product ): FormState {
		return $this->states[ $product->get_id() ] ??= $this->read_state( $product->get_id() );
	}

	private function read_state( int $product_id ): FormState {
		$token = self::parameter( FormHandler::REVIEW );
		$edit  = self::parameter( FormHandler::EDIT );

		if ( null !== WC()->cart && '' !== $token ) {
			$review = $this->reviews->find( $token );

			if ( $review && $product_id === $review['product'] ) {
				list( $submission, $shown )    = $this->opened( Submission::from_json( $review['selection'] ), $review['shown'] ?? null );
				list( $submission, $adjusted ) = self::with_possible_quantity( $submission );

				$state = $this->submitted( $submission, $this->offer( $submission, $review['group'] ), $review['group'], $review['version'], $shown, $token, $review['messages'], $review['again'], $adjusted );

				return $review['is_first'] ? $this->compared( $state ) : $state;
			}

			return $review && ! self::is_page_of( $product_id ) ? $this->fresh( $product_id ) : $this->fresh( $product_id, array( __( 'Your choices are no longer stored. Please choose again.', 'casoware-custom-choices' ) ) );
		}

		if ( null !== WC()->cart && '' !== $edit ) {
			$group      = $this->groups->groups()[ $edit ] ?? null;
			$submission = null === $group ? Submission::none() : Submission::from_json( $group->selection );

			// Another form on the page can be the one that is meant.
			if ( null !== $group && $product_id !== $submission->host_id() && ! self::is_page_of( $product_id ) ) {
				return $this->fresh( $product_id );
			}

			if ( null === $group || $product_id !== $submission->host_id() ) {
				return $this->fresh( $product_id, Rejection::because( 'group_gone' )->messages() );
			}

			list( $submission, $adjusted ) = self::with_possible_quantity( $submission );

			$offer = $this->quotes->again( $submission->json(), $group->id );
			// Under the revisions that are in force, for what is asked about it later.
			$submission = null === $offer->plan ? $submission : Submission::from_json( $offer->plan->selection->canonical_json() );

			return $this->submitted( $submission, $offer, $group->id, $group->version, null, adjusted: $adjusted );
		}

		return $this->fresh( $product_id );
	}

	/**
	 * The form with these choices, without those that the others made impossible, and with the defaults of what it did not
	 * show before.
	 *
	 * @param list<string>|null                       $shown    Paths of the controls that the shopper has seen. Null when
	 *                                                          nobody knows, as for a build that was bought: nothing is
	 *                                                          added to it.
	 * @param list<string>                            $messages
	 * @param list<array{path: string, text: string}> $adjusted See FormState.
	 */
	private function submitted( Submission $submission, Offer $offer, ?string $group, int $version, ?array $shown, string $token = '', array $messages = array(), string $again = '', array $adjusted = array() ): FormState {
		list( $left, $current, $removed, $units ) = $this->dependents->clear( $submission, $offer, $group );

		if ( null !== $shown ) {
			list( $left, $current ) = $this->defaults->fill( $left, $current, $group, $shown );

			// A default comes back with its question, so nothing is lost and nothing has to be said.
			$answered = array_filter( array_column( $offer->issues, 'path' ), static fn( string $path ): bool => null !== $left->answer( $path ) || array() !== $left->choices( $path ) );
			$open     = $offer->without_settled( array_column( $removed, 'preset' ), array_values( $answered ) );
			$messages = array_values( array_diff( $messages, array_diff( $offer->messages(), $open->messages() ) ) );
			$removed  = array_values( array_filter( $removed, static fn( array $choice ): bool => ! isset( $choice['preset'] ) ) );
			$offer    = $open;
		}

		return new FormState( $left, $current, $group, $version, $token, $messages, refused: array() === $removed ? null : $offer, removed: $removed, adjusted: array( ...$adjusted, ...$units ), again: $again );
	}

	/**
	 * WooCommerce hides its field for the quantity when there is only one that can be bought, such as of a product that is
	 * sold individually. An older quantity then takes that one.
	 *
	 * @return array{Submission, list<array{path: string, text: string}>}
	 */
	private static function with_possible_quantity( Submission $submission ): array {
		$product  = wc_get_product( $submission->host_id() );
		$quantity = $submission->quantity();
		$only     = $product instanceof WC_Product && $product->get_min_purchase_quantity() === $product->get_max_purchase_quantity() ? (int) $product->get_min_purchase_quantity() : 0;

		if ( $only < 1 || ! is_int( $quantity ) || $only === $quantity ) {
			return array( $submission, array() );
		}

		/* translators: 1: number of units now, 2: number of units before. */
		$text = sprintf( __( 'Quantity: %1$s instead of %2$s', 'casoware-custom-choices' ), number_format_i18n( $only ), number_format_i18n( $quantity ) );

		return array(
			$submission->with_quantity( $only ),
			array(
				array(
					'path' => '',
					'text' => $text,
				),
			),
		);
	}

	/**
	 * A build of an earlier order. What is no longer possible is one of its differences, all of which stand beside
	 * the price of what is left. So one look is enough to confirm it.
	 */
	private function compared( FormState $state ): FormState {
		$build = $this->reorders->build( $state->again );

		return null === $build ? $state : new FormState( $state->submission, $state->offer, token: $state->token, messages: $state->messages, again: $state->again, changes: ReorderChanges::of( $build, $state->offer, $state->removed, $state->adjusted ) );
	}

	/**
	 * The form with the defaults of the merchant.
	 *
	 * @param list<string> $messages
	 */
	private function fresh( int $product_id, array $messages = array() ): FormState {
		$offer      = $this->quotes->form( $product_id );
		$controls   = $offer->plan?->form() ?? array();
		$submission = Submission::of_defaults( $product_id, (string) $offer->plan?->revisions, $controls );

		// A default can make another one impossible, or show the next question.
		if ( 0 !== $submission->host_id() ) {
			list( $submission, $offer ) = $this->dependents->clear( $submission, $this->offer( $submission, null ), null );
			list( $submission, $offer ) = $this->defaults->fill( $submission, $offer, null, array_column( array_filter( $controls, static fn( array $control ): bool => $control['visible'] ), 'path' ) );
		}

		return new FormState( $submission, $offer, messages: $messages, is_fresh: true );
	}

	private static function parameter( string $name ): string {
		return is_string( $_GET[ $name ] ?? null ) ? sanitize_text_field( wp_unslash( $_GET[ $name ] ) ) : '';
	}

	private static function enqueue(): void {
		if ( ! wp_script_is( self::HANDLE, 'registered' ) ) {
			$asset = require dirname( CWCHOICE_FILE ) . '/build/configurator.asset.php';

			wp_register_script( self::HANDLE, plugins_url( 'build/configurator.js', CWCHOICE_FILE ), $asset['dependencies'], $asset['version'], true );
			wp_register_style( self::HANDLE, plugins_url( 'build/style-configurator.css', CWCHOICE_FILE ), array(), $asset['version'] );
			wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
		}

		wp_enqueue_script( self::HANDLE );
		wp_enqueue_style( self::HANDLE );
	}

	/**
	 * What the script needs to know.
	 *
	 * @param bool   $quotes_at_start Whether there is something to pay for, or nothing to buy, before the shopper does anything.
	 * @param string $again           See FormState.
	 * @return array<string, mixed>
	 */
	private static function config( bool $quotes_at_start, string $again ): array {
		return array(
			'quoteUrl'      => rest_url( 'casoware-custom-choices/v1/quote' ),
			'formUrl'       => WC_AJAX::get_endpoint( 'cwchoice_form' ),
			'storeUrl'      => rest_url( 'wc/store/v1/cart' ),
			'fragmentsUrl'  => WC_AJAX::get_endpoint( 'get_refreshed_fragments' ),
			'cartUrl'       => wc_get_cart_url(),
			'storeNonce'    => wp_create_nonce( 'wc_store_api' ),
			// Without it WordPress takes a customer for a guest. A guest needs none, and the page may come from a cache.
			'restNonce'     => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
			'opensCart'     => 'yes' === get_option( 'woocommerce_cart_redirect_after_add' ),
			'quotesAtStart' => $quotes_at_start,
			'requestPrefix' => '' === $again ? '' : Reorders::prefix( $again ),
			'numbers'       => NumberFormat::of_shop(),
			'texts'         => array(
				/* translators: %s: price of the product with all choices. */
				'total'    => __( 'Subtotal: %s', 'casoware-custom-choices' ),
				'forOne'   => __( 'Subtotal', 'casoware-custom-choices' ),
				'forMany'  => self::total_for(),
				'check'    => __( 'Please check your choices:', 'casoware-custom-choices' ),
				'busy'     => __( 'One moment…', 'casoware-custom-choices' ),
				'added'    => __( 'Added to your cart.', 'casoware-custom-choices' ),
				'viewCart' => __( 'View cart', 'casoware-custom-choices' ),
				'retry'    => __( 'Try again', 'casoware-custom-choices' ),
				'network'  => __( 'The shop did not answer. Your choices are still here.', 'casoware-custom-choices' ),
				'unsure'   => __( 'The shop did not answer. Your change may have reached the cart. Trying again does not add the product twice.', 'casoware-custom-choices' ),
				'again'    => __( 'The shop did not answer. Trying again…', 'casoware-custom-choices' ),
				'earlier'  => __( 'Your earlier choices are in your cart already. Press the button again to add these as well.', 'casoware-custom-choices' ),
				'limit'    => __( 'Too many requests. Please wait a moment.', 'casoware-custom-choices' ),
				'login'    => __( 'This page is out of date. Please reload it.', 'casoware-custom-choices' ),
				// As WooCommerce writes it beside the variation.
				'soldOut'  => wc_get_product_stock_status_options()['outofstock'] ?? '',
			),
		);
	}
}
