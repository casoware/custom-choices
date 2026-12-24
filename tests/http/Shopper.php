<?php
// phpcs:disable WordPress.WP.AlternativeFunctions -- The WordPress HTTP API cannot send requests side by side with separate cookies.

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Http;

use CurlHandle;

/** One browser: it keeps its cookies and does not follow redirects. */
final class Shopper {
	/** @var array<string, string> */
	private array $cookies = array();

	private ?string $store_nonce = null;

	/**
	 * @param array<string, string> $headers
	 */
	public function get( string $path, array $headers = array() ): Response {
		return self::parallel( array( $this->request( 'GET', $path, null, $headers ) ) )[0];
	}

	/**
	 * @return list<string> The names.
	 */
	public function cookies(): array {
		return array_keys( $this->cookies );
	}

	/**
	 * Submit a form.
	 *
	 * @param array<string, mixed> $fields
	 */
	public function post( string $path, array $fields ): Response {
		return self::parallel( array( $this->request( 'POST', $path, http_build_query( $fields ) ) ) )[0];
	}

	/**
	 * Call the Store API with the cart of this browser, for example store( 'POST', 'cart/add-item', ... ).
	 *
	 * @param array<string, mixed>|null $body
	 */
	public function store( string $method, string $route, ?array $body = null ): Response {
		return self::parallel( array( $this->store_request( $method, $route, $body ) ) )[0];
	}

	/**
	 * A Store API call that is not sent yet; pass several to parallel().
	 *
	 * @param array<string, mixed>|null $body
	 * @return array{Shopper, CurlHandle}
	 */
	public function store_request( string $method, string $route, ?array $body = null ): array {
		$headers = array();

		if ( 'GET' !== $method ) {
			$this->store_nonce ??= $this->get( '/wp-json/wc/store/v1/cart' )->headers['nonce'];
			$headers             = array(
				'Nonce'        => $this->store_nonce,
				'Content-Type' => 'application/json',
			);
		}

		return $this->request( $method, "/wp-json/wc/store/v1/$route", null === $body ? null : (string) wp_json_encode( $body ), $headers );
	}

	/** Log in with a user whose password is the name: customer, manager or admin. */
	public function log_in( string $login ): Response {
		// WordPress refuses a login without its test cookie.
		$this->get( '/wp-login.php' );
		$this->store_nonce = null;

		return $this->post(
			'/wp-login.php',
			array(
				'log'        => $login,
				'pwd'        => $login,
				'testcookie' => '1',
			)
		);
	}

	/**
	 * A request that is not sent yet; pass several to parallel().
	 *
	 * @param array<string, string> $headers
	 * @return array{Shopper, CurlHandle}
	 */
	public function request( string $method, string $path, ?string $body = null, array $headers = array() ): array {
		$handle  = curl_init( 'http://shop.test' . $path );
		$cookies = array();
		$lines   = array( 'Expect:' );

		foreach ( $this->cookies as $name => $value ) {
			$cookies[] = "$name=$value";
		}

		foreach ( $headers as $name => $value ) {
			$lines[] = "$name: $value";
		}

		curl_setopt_array(
			$handle,
			array(
				CURLOPT_CUSTOMREQUEST  => $method,
				CURLOPT_COOKIE         => implode( '; ', $cookies ),
				CURLOPT_HTTPHEADER     => $lines,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_HEADER         => true,
				CURLOPT_TIMEOUT        => 60,
				CURLOPT_FORBID_REUSE   => true,
			)
		);

		if ( null !== $body ) {
			curl_setopt( $handle, CURLOPT_POSTFIELDS, $body );
		}

		return array( $this, $handle );
	}

	/**
	 * Send requests at the same moment and wait for all answers.
	 *
	 * @param list<array{Shopper, CurlHandle}> $requests
	 * @return list<Response> In the order of the requests.
	 */
	public static function parallel( array $requests ): array {
		$multi = curl_multi_init();

		foreach ( $requests as list( , $handle ) ) {
			curl_multi_add_handle( $multi, $handle );
		}

		do {
			curl_multi_exec( $multi, $running );
			curl_multi_select( $multi, 0.1 );
		} while ( $running > 0 );

		$responses = array();

		foreach ( $requests as list( $shopper, $handle ) ) {
			$size        = (int) curl_getinfo( $handle, CURLINFO_HEADER_SIZE );
			$raw         = (string) curl_multi_getcontent( $handle );
			$responses[] = new Response( (int) curl_getinfo( $handle, CURLINFO_RESPONSE_CODE ), $shopper->read_headers( substr( $raw, 0, $size ) ), substr( $raw, $size ) );
			curl_multi_remove_handle( $multi, $handle );
		}

		return $responses;
	}

	/**
	 * @return array<string, string>
	 */
	private function read_headers( string $raw ): array {
		$headers = array();

		foreach ( explode( "\r\n", $raw ) as $line ) {
			if ( ! str_contains( $line, ': ' ) ) {
				continue;
			}

			list( $name, $value ) = explode( ': ', $line, 2 );
			$name                 = strtolower( $name );

			if ( 'set-cookie' !== $name ) {
				$headers[ $name ] = $value;
				continue;
			}

			$parts                    = explode( ';', $value );
			list( $cookie, $content ) = explode( '=', $parts[0], 2 );
			$this->cookies[ $cookie ] = $content;

			if ( preg_match( '/;\s*expires=([^;]+)/i', $value, $expires ) && strtotime( $expires[1] ) < time() ) {
				unset( $this->cookies[ $cookie ] );
			}
		}

		return $headers;
	}
}
