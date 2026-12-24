<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Rest;

use Casoware\CustomChoices\Quote\HostPage;
use Casoware\CustomChoices\Quote\OfferView;
use Casoware\CustomChoices\Quote\QuoteLimit;
use Casoware\CustomChoices\Quote\QuoteService;
use Casoware\CustomChoices\Quote\Rejection;
use stdClass;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `POST quote`: what a selection costs now. It changes nothing and grants nothing.
 */
final readonly class QuoteRoute {
	public const NAMESPACE = 'casoware-custom-choices/v1';

	private const FIELDS = array( 'sequence', 'selection', 'groupId' );

	public function __construct(
		private QuoteService $quotes,
		private QuoteLimit $limit,
	) {}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'add' ) );
	}

	public function add(): void {
		register_rest_route(
			self::NAMESPACE,
			'/quote',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'answer' ),
				// Everyone who can see a product may ask for its price.
				'permission_callback' => '__return_true',
				'args'                => array(
					'sequence'  => array(
						'description' => 'Number that comes back in the answer, to recognize an outdated one.',
						'type'        => 'integer',
						'minimum'     => 0,
						'default'     => 0,
					),
					'selection' => array(
						'description' => 'What the shopper chose, as in selection.schema.json.',
						'type'        => 'object',
						'required'    => true,
					),
					'groupId'   => array(
						'description' => 'Configured product in the cart that the selection would replace.',
						'type'        => 'string',
						'maxLength'   => 64,
					),
				),
			)
		);
	}

	public function answer( WP_REST_Request $request ): WP_REST_Response {
		$head = array( 'sequence' => (int) $request['sequence'] );

		try {
			QuoteSession::open();
			$this->limit->take( 'quote' );
			$offer = $this->quotes->quote( self::selection( $request ), $request['groupId'] );
		} catch ( Rejection $refusal ) {
			return self::refuse( $refusal, $head );
		}

		// The controls are in the answer whatever is wrong, but not those of a product without a page.
		$selected = $offer->plan?->selection;
		$view     = null === $selected || HostPage::is_open( $selected->host_id, $selected->variation_id ) ? ( new OfferView( $offer ) )->quote() : array();

		return $offer->is_valid() ? self::respond( $head + $view ) : self::refuse( Rejection::with( $offer->issues, $offer ), $head + $view );
	}

	/**
	 * An answer that no cache may keep.
	 *
	 * @param array<string, mixed> $data
	 */
	public static function respond( array $data, int $status = 200 ): WP_REST_Response {
		return new WP_REST_Response( $data, $status, array( 'Cache-Control' => 'no-store, private' ) );
	}

	/**
	 * An error in the form of WordPress, with whatever can be said all the same.
	 *
	 * @param array<string, mixed> $data
	 */
	public static function refuse( Rejection $refusal, array $data = array() ): WP_REST_Response {
		$status   = $refusal->http_status();
		$response = self::respond(
			array(
				'code'    => $refusal->denial()->getErrorCode(),
				'message' => implode( ' ', $refusal->messages() ),
				'data'    => array( 'status' => $status ),
			) + $data + array(
				'valid'  => false,
				'issues' => $refusal->details(),
			),
			$status
		);

		if ( 429 === $status ) {
			$response->header( 'Retry-After', '60' );
		}

		return $response;
	}

	/**
	 * From the text of the body: WordPress decodes it to arrays, in which an empty object is an empty list.
	 *
	 * @throws Rejection When the body holds anything that is not a part of a quote.
	 */
	private static function selection( WP_REST_Request $request ): stdClass {
		$body = json_decode( $request->get_body() );

		if ( ! $body instanceof stdClass || ! ( $body->selection ?? null ) instanceof stdClass ) {
			throw Rejection::because( 'malformed_input', 'selection' );
		}

		foreach ( array_diff( array_keys( get_object_vars( $body ) ), self::FIELDS ) as $name ) {
			throw Rejection::because( 'unexpected_property', (string) $name ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Carries data; it is answered as JSON.
		}

		return $body->selection;
	}
}
