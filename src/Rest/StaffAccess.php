<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Rest;

use WP_Error;
use WP_REST_Request;

/** Who may use the routes for staff, and what everybody else gets to know. */
final class StaffAccess {
	private const CAPABILITY = 'cwchoice_manage';

	/** The permission check of every such route. */
	public static function check(): true|WP_Error {
		if ( current_user_can( self::CAPABILITY ) ) {
			return true;
		}

		return new WP_Error(
			'cwchoice_forbidden',
			is_user_logged_in() ? __( 'You are not allowed to manage custom choices.', 'casoware-custom-choices' ) : __( 'Please log in again.', 'casoware-custom-choices' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Gives whatever WordPress says about these routes the form that their other answers have, and lets nobody without
	 * the capability learn more than that: WordPress looks at the arguments first. It takes a route in any case.
	 *
	 * @param mixed  $response WP_REST_Response or WP_Error.
	 * @param string $routes   Pattern for the part of the route behind the namespace, without delimiters.
	 */
	public static function finish( mixed $response, WP_REST_Request $request, string $routes ): mixed {
		if ( ! $response instanceof WP_Error || 1 !== preg_match( '#^/' . QuoteRoute::NAMESPACE . $routes . '#iD', $request->get_route() ) ) {
			return $response;
		}

		$denied = self::check();

		return DefinitionsAnswer::of_wordpress( true === $denied ? $response : $denied );
	}
}
