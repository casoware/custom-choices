<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Policy;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;

/**
 * A change of the cart that is refused. The cart of WooCommerce shows its message, the Store API also answers with
 * the code and the status.
 */
final class Denial extends RouteException {
	public const PREFIX = 'cwchoice_';

	/**
	 * @param string                     $code    Of an issue, such as `component_only`.
	 * @param list<array<string, mixed>> $issues  Details for the client.
	 */
	public static function because( string $code, string $message, int $status, array $issues = array() ): self {
		return new self( self::PREFIX . $code, $message, $status, array( 'issues' => $issues ) );
	}
}
