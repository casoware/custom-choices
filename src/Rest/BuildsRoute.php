<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Rest;

use Casoware\CustomChoices\Fulfillment\Unlisted;
use Casoware\CustomChoices\Fulfillment\WorkOrder;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `GET orders/{id}/builds`: what to pick and to build for an order. For whoever may edit it: the right to see pick
 * lists is not enough.
 */
final readonly class BuildsRoute {
	public function __construct( private WorkOrder $work_order ) {}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'add' ) );
	}

	public function add(): void {
		register_rest_route(
			QuoteRoute::NAMESPACE,
			'/orders/(?P<id>[1-9][0-9]{0,17})/builds',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'answer' ),
				'permission_callback' => static fn( WP_REST_Request $request ): bool => WorkOrder::is_allowed( (int) $request['id'] ),
				'args'                => array(
					'id' => array(
						'description' => 'Order.',
						'type'        => 'integer',
						'minimum'     => 1,
					),
				),
			)
		);
	}

	public function answer( WP_REST_Request $request ): WP_REST_Response {
		$work_order = $this->work_order->get( (int) $request['id'] );

		return match ( true ) {
			is_array( $work_order )         => QuoteRoute::respond( $work_order ),
			! $work_order instanceof Unlisted => DefinitionsAnswer::refuse( 'lease_busy', __( 'The order is being changed. Please try again.', 'casoware-custom-choices' ), 503 ),
			'' === $work_order->status      => DefinitionsAnswer::refuse( 'not_found', $work_order->text(), 404 ),
			default                         => DefinitionsAnswer::refuse( 'order_not_listed', $work_order->text(), 409 ),
		};
	}
}
