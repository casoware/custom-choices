<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Rest;

use Casoware\CustomChoices\Quote\OfferView;
use Casoware\CustomChoices\Quote\QuoteLimit;
use Casoware\CustomChoices\Quote\QuoteService;
use Casoware\CustomChoices\Quote\Rejection;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `GET products/{id}/form`: the choices of a product before the shopper made any.
 */
final readonly class FormRoute {
	/** Issues with which a product has no page either. */
	private const HIDDEN = array( 'product_unavailable', 'component_only', 'not_for_sale' );

	public function __construct(
		private QuoteService $quotes,
		private QuoteLimit $limit,
	) {}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'add' ) );
	}

	public function add(): void {
		register_rest_route(
			QuoteRoute::NAMESPACE,
			'/products/(?P<id>[1-9][0-9]*)/form',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'answer' ),
				// The same is on the product page.
				'permission_callback' => '__return_true',
				'args'                => array(
					'id'        => array(
						'description' => 'Product.',
						'type'        => 'integer',
						'minimum'     => 1,
					),
					'variation' => array(
						'description' => 'Chosen variation of the product.',
						'type'        => 'integer',
						'minimum'     => 1,
					),
					'locale'    => array(
						'description' => 'Language of the labels, such as de_DE.',
						'type'        => 'string',
						'pattern'     => '^[A-Za-z]{2,3}(_[A-Za-z0-9]{2,20})*$',
					),
				),
			)
		);
	}

	public function answer( WP_REST_Request $request ): WP_REST_Response {
		$product_id = (int) $request['id'];

		try {
			QuoteSession::open();
			$this->limit->take( 'form' );
			$offer = $this->quotes->form( $product_id, $request['variation'], array(), $request['locale'] );
		} catch ( Rejection $refusal ) {
			return QuoteRoute::refuse( $refusal );
		}

		$plan      = $offer->plan;
		$is_hidden = post_password_required( $product_id )
			|| array() !== array_filter( $offer->issues, static fn( object $issue ): bool => 'host' === $issue->path && in_array( $issue->error->value, self::HIDDEN, true ) );

		if ( null === $plan || $is_hidden ) {
			return QuoteRoute::respond(
				array(
					'code'    => 'cwchoice_product_unavailable',
					'message' => __( 'This product is not available at the moment.', 'casoware-custom-choices' ),
					'data'    => array( 'status' => 404 ),
				),
				404
			);
		}

		return QuoteRoute::respond(
			array(
				'revision'    => $plan->revisions,
				'currency'    => $plan->prices->currency,
				'decimals'    => $plan->prices->decimals,
				'taxIncluded' => $plan->prices->tax_included,
				'controls'    => ( new OfferView( $offer ) )->controls(),
			)
		);
	}
}
