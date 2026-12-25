<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use Casoware\CustomChoices\Cart\AnswerText;
use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Cart\GroupCart;
use WC_Product;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Says at each row of a group what was chosen, what it costs together and what the shopper has to decide. WooCommerce
 * shows it as details of the item: in the cart, the checkout and the small carts, as templates and as blocks.
 *
 * The links work without a script. Blocks have no other place for them. The template of the classic cart page has one
 * above the details, see ClassicCart.
 */
final class CartText {
	/** Classes of the links, by which the script of the Cart and Checkout blocks finds them. */
	public const EDIT   = 'cwchoice-edit';
	public const ACCEPT = 'cwchoice-accept';
	public const VIEW   = 'cwchoice-view';

	/** Marks a part that cannot go alone, for the styles of a small cart. */
	private const FIXED = 'cwchoice-fixed';

	/** @var array<string, true> Rows of which the page said already what there is to decide. */
	private array $told = array();

	/** @var array<int, true> Main products whose places were looked up together. */
	private array $prepared = array();

	public function __construct(
		private readonly GroupCart $groups,
		private readonly Placement $placement,
	) {}

	public function register(): void {
		add_filter( 'woocommerce_get_item_data', array( $this, 'describe' ), 10, 2 );

		// Pages with blocks have the first answer in them, without a request.
		add_filter( 'rest_request_after_callbacks', array( $this, 'drop_old_prices' ), 10, 3 );
		add_filter( 'woocommerce_hydration_request_after_callbacks', array( $this, 'drop_old_prices' ), 10, 3 );
	}

	/**
	 * @param mixed $details Of the item, from others.
	 * @param mixed $row     Of the cart.
	 */
	public function describe( mixed $details, mixed $row ): mixed {
		$about = is_array( $details ) ? GroupRow::of( $this->groups, $row ) : null;

		if ( null === $about ) {
			return $details;
		}

		$host = $about->belongs_to();

		if ( '' !== $host ) {
			$details[] = self::detail( __( 'Part of', 'casoware-custom-choices' ), $host, 'cwchoice-part-of' . ( $about->group->can_remove( $about->path ) ? '' : ' ' . self::FIXED ) );
		}

		if ( '' !== $about->use() ) {
			$details[] = self::detail( __( 'Choice', 'casoware-custom-choices' ), $about->use() );
		}

		foreach ( $about->answers() as $answer ) {
			$details[] = self::detail( $answer['label'], $answer['text'] );
		}

		if ( ! $about->is_host() && '' === $about->problem() ) {
			return $details;
		}

		if ( $about->is_host() && '' !== $about->total() ) {
			$details[] = self::detail( __( 'Total with choices', 'casoware-custom-choices' ), $about->total(), 'cwchoice-group-total' );
		}

		if ( isset( $this->told[ $about->id() ] ) ) {
			unset( $this->told[ $about->id() ] );
			return $details;
		}

		foreach ( self::state( $about ) as $name => list( $label, $text ) ) {
			$details[] = self::detail( $label, $text, $name );
		}

		foreach ( 'store-api' === WC()->cart->cart_context ? $this->links( $about->group ) : array() as $name => $link ) {
			$details[] = array(
				'key'       => '',
				'value'     => esc_html( $link['text'] ),
				'display'   => self::anchor( $name, $link ),
				'className' => "$name-link",
			);
		}

		return $details;
	}

	/**
	 * The same for a place of its own, instead of the details.
	 *
	 * @return string HTML, empty for a row with nothing to decide.
	 */
	public function controls( GroupRow $about ): string {
		if ( ! $about->is_host() && '' === $about->problem() ) {
			return '';
		}

		$html = '';

		foreach ( self::state( $about ) as $name => list( $label, $text ) ) {
			/* translators: 1: name of a detail, such as "New total", 2: what it is. */
			$html .= sprintf( '<p class="%s">%s</p>', esc_attr( $name ), esc_html( AnswerText::literal( sprintf( __( '%1$s: %2$s', 'casoware-custom-choices' ), $label, $text ) ) ) );
		}

		$links = $this->links( $about->group );
		$html .= array() === $links ? '' : '<p class="cwchoice-links">' . implode( ' ', array_map( self::anchor( ... ), array_keys( $links ), $links ) ) . '</p>';

		$this->told[ $about->id() ] = true;

		return '' === $html ? '' : "<div class=\"cwchoice-controls\">$html</div>";
	}

	/**
	 * Nobody saves the price of something that comes with the product. Blocks would strike it through next to the zero;
	 * the templates show only what a row costs. This changes the answer and not the product in the cart, whose sale
	 * counts for coupons.
	 *
	 * @param mixed $response To a request to the REST API.
	 * @param mixed $handler
	 * @param mixed $request
	 */
	public function drop_old_prices( mixed $response, mixed $handler, mixed $request ): mixed {
		if ( ! $response instanceof WP_REST_Response || ! $request instanceof WP_REST_Request || ! str_starts_with( $request->get_route(), '/wc/store/' ) || null === WC()->cart ) {
			return $response;
		}

		$data = (array) $response->get_data();

		// The checkout answers with the cart inside, and so does every refusal because of a conflict, such as too little
		// stock. Each request of a batch comes here by itself.
		$cart = (array) ( $data['__experimentalCart'] ?? ( (array) ( $data['data'] ?? array() ) )['cart'] ?? $data );

		foreach ( (array) ( $cart['items'] ?? array() ) as $item ) {
			$prices = $item['prices'] ?? null;
			$about  = is_object( $prices ) && 0 === (int) ( $prices->raw_prices['price'] ?? 1 ) ? GroupRow::of( $this->groups, WC()->cart->get_cart_item( (string) ( $item['key'] ?? '' ) ) ) : null;

			if ( null === $about || $about->is_host() ) {
				continue;
			}

			foreach ( array( 'regular_price', 'sale_price' ) as $name ) {
				$prices->$name               = $prices->price;
				$prices->raw_prices[ $name ] = $prices->raw_prices['price'];
			}
		}

		return $response;
	}

	/**
	 * What stands between the group and the checkout.
	 *
	 * @return array<string, array{string, string}> Label and text by class.
	 */
	private static function state( GroupRow $about ): array {
		return array_filter(
			array(
				'cwchoice-problem'   => array( __( 'Please check', 'casoware-custom-choices' ), $about->problem() ),
				'cwchoice-new-total' => array( __( 'New total', 'casoware-custom-choices' ), $about->new_price() ),
			),
			static fn( array $detail ): bool => '' !== $detail[1]
		);
	}

	/**
	 * What the shopper can do with a group, besides what WooCommerce offers for its main product.
	 *
	 * @return array<string, array{text: string, url: string}> By class.
	 */
	private function links( Group $group ): array {
		$links      = array();
		$operations = $group->operations();
		$plan       = $group->assessment?->offer?->plan;

		if ( in_array( 'accept', $operations, true ) && null !== $plan ) {
			$links[ self::ACCEPT ] = array(
				'text' => __( 'Accept new price', 'casoware-custom-choices' ),
				'url'  => AcceptLink::url( $group, (string) $plan->quote_fingerprint ),
			);
		}

		if ( in_array( 'replace', $operations, true ) ) {
			$product = (int) WC()->cart->get_cart_item( (string) $group->host_key )['product_id'];
			$host    = wc_get_product( $product );

			$links[ self::EDIT ] = array(
				'text' => null === $group->assessment?->reason ? __( 'Edit choices', 'casoware-custom-choices' ) : __( 'Reconfigure', 'casoware-custom-choices' ),
				'url'  => add_query_arg( FormHandler::EDIT, $group->id, FormPlaces::url( $product, $host instanceof WC_Product ? $this->place_of( $host ) : null ) ),
			);
		}

		if ( null !== $group->host_key && true === $group->assessment?->is_plain ) {
			$links[ self::VIEW ] = array(
				'text' => __( 'View product', 'casoware-custom-choices' ),
				'url'  => (string) get_permalink( (int) WC()->cart->get_cart_item( $group->host_key )['product_id'] ),
			);
		}

		return $links;
	}

	/** The first question looks at the main products of all groups. */
	private function place_of( WC_Product $host ): ?string {
		if ( ! isset( $this->prepared[ $host->get_id() ] ) ) {
			$ids      = array_filter( array_map( static fn( Group $group ): int => (int) ( WC()->cart->get_cart_item( (string) $group->host_key )['product_id'] ?? 0 ), $this->groups->groups() ) );
			$products = array_filter( array_map( wc_get_product( ... ), array_values( array_unique( $ids ) ) ) );

			$this->prepared = array_fill_keys( array( $host->get_id(), ...$ids ), true );
			$this->placement->prepare( ...array_values( $products ) );
		}

		return $this->placement->of( $host );
	}

	/**
	 * @param array{text: string, url: string} $link
	 */
	private static function anchor( string $name, array $link ): string {
		return sprintf( '<a class="%s" href="%s">%s</a>', esc_attr( $name ), esc_url( $link['url'] ), esc_html( $link['text'] ) );
	}

	/**
	 * @param string $name Classes; without any, blocks make one of the label.
	 * @return array<string, string>
	 */
	private static function detail( string $label, string $text, string $name = '' ): array {
		$html = nl2br( esc_html( AnswerText::literal( $text ) ) );

		return array(
			'key'     => esc_html( AnswerText::literal( $label ) ),
			'value'   => $html,
			// The Mini-Cart block leaves out the class of the detail.
			'display' => '' === $name ? $html : '<span class="' . esc_attr( $name ) . '">' . $html . '</span>',
		) + ( '' === $name ? array() : array( 'className' => $name ) );
	}
}
