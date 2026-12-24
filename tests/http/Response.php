<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Http;

use RuntimeException;

/** Status 0 means that the connection ended without an answer. */
final class Response {
	/**
	 * @param array<string, string> $headers Lower-case names.
	 */
	public function __construct( public readonly int $status, public readonly array $headers, public readonly string $body ) {}

	/**
	 * @return array<mixed>
	 */
	public function json(): array {
		return json_decode( $this->body, true, 512, JSON_THROW_ON_ERROR );
	}

	/** The value of a hidden field in the page, such as a nonce. */
	public function field( string $name ): string {
		if ( ! preg_match( '/<input[^>]*\bname="' . preg_quote( $name, '/' ) . '"[^>]*\bvalue="([^"]*)"/', $this->body, $found ) ) {
			throw new RuntimeException( "The page has no field $name (status {$this->status})" );
		}

		return html_entity_decode( $found[1] );
	}
}
