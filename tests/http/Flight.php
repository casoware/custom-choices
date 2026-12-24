<?php
// phpcs:disable WordPress.WP.AlternativeFunctions -- See Shopper.

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Http;

use Casoware\CustomChoices\Tests\Doubles\Log;
use Closure;
use CurlHandle;
use CurlMultiHandle;
use RuntimeException;

/**
 * One request that is on its way while the test does something else, so that two of them certainly overlap. See the
 * double "interruption" for the points at which a request can wait.
 */
final class Flight {
	private const SECONDS = 30;

	private CurlMultiHandle $multi;

	/**
	 * Send a request and go on once the server is where the condition says.
	 *
	 * @param array{Shopper, CurlHandle} $request
	 * @param Closure(): bool            $is_there
	 */
	public function __construct( private readonly array $request, Closure $is_there ) {
		$this->multi = curl_multi_init();
		curl_multi_add_handle( $this->multi, $request[1] );
		$this->wait( $is_there );
	}

	/** The first request that waits at its point. */
	public static function is_paused(): bool {
		return array() !== Log::read( 'paused' );
	}

	/** Let the request go on that waits at its point. */
	public static function release(): void {
		touch( Log::FOLDER . '/go.log' );
	}

	/** The request went on because the test said so. */
	public static function was_released(): bool {
		return array( 'arrived', 'left' ) === array_column( Log::read( 'paused' ), 'event' );
	}

	/**
	 * Processes that tried to get the lease of a cart, each as often as it tried.
	 *
	 * @return array<int, int> By process.
	 */
	public static function lease_attempts(): array {
		return array_count_values( array_column( Log::read( 'lease' ), 'process' ) );
	}

	/** Wait for the answer. */
	public function answer(): Response {
		$this->wait( null );
		$response = $this->request[0]->read( $this->request[1] );
		curl_multi_remove_handle( $this->multi, $this->request[1] );

		return $response;
	}

	/** The connection breaks, and nobody gets the answer. The server does not notice before it sends one. */
	public function break_off(): void {
		curl_multi_remove_handle( $this->multi, $this->request[1] );
		curl_multi_close( $this->multi );
	}

	/**
	 * @param (Closure(): bool)|null $is_there Null for the end of the request.
	 */
	private function wait( ?Closure $is_there ): void {
		$start = microtime( true );

		do {
			curl_multi_exec( $this->multi, $running );

			if ( null === $is_there ? 0 === $running : $is_there() ) {
				return;
			}

			curl_multi_select( $this->multi, 0.005 );
		} while ( ( null === $is_there || $running > 0 ) && microtime( true ) - $start < self::SECONDS * 2 );

		throw new RuntimeException( 'The request did not come to its point: ' . curl_multi_getcontent( $this->request[1] ) );
	}
}
