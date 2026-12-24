<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Rest;

use Casoware\CustomChoices\Catalog\ProductPage;
use Casoware\CustomChoices\Catalog\ProductQuery;
use Casoware\CustomChoices\Catalog\ProductSearch;
use Casoware\CustomChoices\Catalog\ProductUsage;
use Casoware\CustomChoices\Quote\Rejection;
use Casoware\CustomChoices\Storage\Leases;
use Closure;
use Throwable;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `products`: the products of the store for the author of a definition, hidden parts and drafts included. Only for
 * staff who may manage definitions.
 */
final readonly class ProductsRoutes {
	private const BASE = '/products';

	/** The form of a product, which has an address beside these, is for shoppers. */
	private const ROUTES = '#^/products(/search|/[0-9]+/usage)?$#D';

	private const MAX_PER_PAGE = 100;

	public function __construct(
		private ProductSearch $search,
		private ProductUsage $usage,
		private Leases $leases,
	) {}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'add' ) );
		add_filter( 'rest_request_after_callbacks', array( $this, 'finish' ), 10, 3 );
	}

	public function add(): void {
		$page = array(
			'page'    => array(
				'description' => 'Page, from 1.',
				'type'        => 'integer',
				'minimum'     => 1,
				'default'     => 1,
			),
			'perPage' => array(
				'description' => 'Rows on a page.',
				'type'        => 'integer',
				'minimum'     => 1,
				'maximum'     => self::MAX_PER_PAGE,
				'default'     => 20,
			),
		);

		$this->route(
			'/search',
			'GET',
			$this->find( ... ),
			$page + array(
				'search' => array(
					'description' => 'Words in the name, the attributes or the SKU, in any order, or the ID.',
					'type'        => 'string',
					'maxLength'   => 200,
					'default'     => '',
				),
				'ids'    => array(
					'description' => 'Exactly these products and variations.',
					'type'        => 'array',
					'items'       => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'maxItems'    => self::MAX_PER_PAGE,
					'default'     => array(),
				),
				'parent' => array(
					'description' => 'The variations of this product.',
					'type'        => 'integer',
					'minimum'     => 1,
				),
			)
		);
		$this->route(
			'',
			'POST',
			$this->create( ... ),
			array(
				'kind'     => array(
					'description' => 'A part is an article with stock, a service is not shipped.',
					'type'        => 'string',
					'enum'        => ProductsCreation::KINDS,
					'required'    => true,
				),
				'name'     => array(
					'description' => 'Name of the product.',
					'type'        => 'string',
				),
				'sku'      => array(
					'description' => 'SKU that no other product has.',
					'type'        => 'string',
				),
				'price'    => array(
					'description' => 'Regular price with a decimal point, such as `12.50`. A draft can be without.',
					'type'        => 'string',
				),
				'publish'  => array(
					'description' => 'Publish it at once. It stays a draft when you may not publish products.',
					'type'        => 'boolean',
					'default'     => false,
				),
				'taxClass' => array(
					'description' => 'Slug of a tax class, `standard` by default.',
					'type'        => 'string',
					'default'     => 'standard',
				),
			)
		);
		$this->route(
			'/(?P<id>[1-9][0-9]{0,17})/usage',
			'GET',
			$this->uses( ... ),
			$page + array(
				'role' => array(
					'description' => 'Definitions in which the product is a `component`, or those that give it choices as a `host`.',
					'type'        => 'string',
					'enum'        => array( 'component', 'host' ),
					'default'     => 'component',
				),
			)
		);
	}

	/**
	 * @param mixed $response WP_REST_Response or WP_Error.
	 */
	public function finish( mixed $response, mixed $handler, WP_REST_Request $request ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The order is given.
		return StaffAccess::finish( $response, $request, self::ROUTES );
	}

	private function find( WP_REST_Request $request ): WP_REST_Response {
		$per_page = (int) $request['perPage'];
		$ids      = array_values( array_unique( array_map( intval( ... ), (array) $request['ids'] ) ) );

		return self::list( $this->search->page( new ProductQuery( $ids, $request['parent'], trim( (string) $request['search'] ), (int) $request['page'], $per_page ) ), $per_page );
	}

	private function create( WP_REST_Request $request ): WP_REST_Response {
		if ( ! ProductsCreation::is_allowed() ) {
			return DefinitionsAnswer::refuse( 'forbidden', __( 'You are not allowed to create products.', 'casoware-custom-choices' ), 403 );
		}

		$problems = ProductsCreation::problems( $request );

		if ( array() !== $problems ) {
			return DefinitionsAnswer::fields( $problems, 422 );
		}

		$id = ProductsCreation::create( $request, $this->leases );

		if ( null === $id ) {
			/* translators: %s: name of a product. */
			return DefinitionsAnswer::fields( array( 'sku' => array( 'duplicate_key', sprintf( __( 'The product "%s" has this SKU already.', 'casoware-custom-choices' ), (string) ProductsCreation::owner_of_sku( $request ) ) ) ), 409 );
		}

		return QuoteRoute::respond( ProductsView::items( $this->search->page( new ProductQuery( array( $id ) ) ) )[0], 201 );
	}

	private function uses( WP_REST_Request $request ): WP_REST_Response {
		$id       = (int) $request['id'];
		$per_page = (int) $request['perPage'];

		if ( ! in_array( get_post_type( $id ), array( 'product', 'product_variation' ), true ) ) {
			return DefinitionsAnswer::refuse( 'not_found', __( 'There is no such product.', 'casoware-custom-choices' ), 404 );
		}

		$page = 'host' === $request['role'] ? $this->usage->as_host( $id, (int) $request['page'], $per_page ) : $this->usage->as_component( $id, (int) $request['page'], $per_page );

		return QuoteRoute::respond(
			array(
				'items' => ProductsView::uses( $page ),
				'total' => $page->total,
				'pages' => (int) ceil( $page->total / $per_page ),
			)
		);
	}

	private static function list( ProductPage $page, int $per_page ): WP_REST_Response {
		return QuoteRoute::respond(
			array(
				'items' => ProductsView::items( $page ),
				'total' => $page->total,
				'pages' => (int) ceil( $page->total / $per_page ),
			)
		);
	}

	/**
	 * @param Closure(WP_REST_Request): WP_REST_Response $work
	 * @param array<string, array<string, mixed>>        $args
	 */
	private function route( string $path, string $method, Closure $work, array $args ): void {
		register_rest_route(
			QuoteRoute::NAMESPACE,
			self::BASE . $path,
			array(
				'methods'             => $method,
				'callback'            => static function ( WP_REST_Request $request ) use ( $work ): WP_REST_Response {
					try {
						return $work( $request );
					} catch ( Throwable $error ) {
						wc_get_logger()->error( $error->getMessage(), array( 'source' => 'casoware-custom-choices' ) );

						return DefinitionsAnswer::because( Rejection::from( $error ) );
					}
				},
				'permission_callback' => StaffAccess::check( ... ),
				'args'                => $args,
			)
		);
	}
}
