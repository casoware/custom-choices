<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

use Casoware\CustomChoices\Engine\Json;
use WC_Order_Refund;

/**
 * What a refund says about itself when it was made here: the request that asked for it and what each line got. It is
 * stored together with the refund, so there is never one without the other, and it goes when somebody deletes the refund.
 */
final readonly class RefundNote {
	public const KEY = '_cwchoice_refund';

	private const SCHEMA = 1;

	/**
	 * @param string               $request Chosen by the client; the same again is the same refund.
	 * @param string               $version Of the preview that was confirmed.
	 * @param array<string, Share> $shares  By path.
	 * @param bool                 $is_done False while it is made. It stays so when the process dies before payment and
	 *                                      stock were taken care of.
	 * @param string               $attempt ID of the Attempt that it belongs to. Empty when the payment provider was not asked.
	 */
	public function __construct(
		public string $group,
		public string $request,
		public string $version,
		public Way $way,
		public array $shares,
		public bool $is_done = false,
		public string $attempt = '',
	) {}

	/** The caller saves the refund. */
	public function write( WC_Order_Refund $refund ): void {
		$refund->update_meta_data(
			self::KEY,
			Json::canonical(
				array(
					'schema'  => self::SCHEMA,
					'group'   => $this->group,
					'request' => $this->request,
					'version' => $this->version,
					'way'     => $this->way->value,
					'lines'   => (object) array_map( static fn( Share $share ): array => $share->to_array(), $this->shares ),
					'isDone'  => $this->is_done,
				) + ( '' === $this->attempt ? array() : array( 'attempt' => $this->attempt ) )
			)
		);
	}

	public function done(): self {
		return new self( ...array( 'is_done' => true ) + get_object_vars( $this ) );
	}

	/**
	 * @return self|null Null for a refund that was made elsewhere.
	 */
	public static function of( WC_Order_Refund $refund ): ?self {
		$json   = $refund->get_meta( self::KEY );
		$data   = is_string( $json ) ? json_decode( $json, true ) : null;
		$way    = is_array( $data ) && is_string( $data['way'] ?? null ) ? Way::tryFrom( $data['way'] ) : null;
		$shares = is_array( $data ) && is_array( $data['lines'] ?? null ) ? array_map( Share::from( ... ), $data['lines'] ) : array( null );

		if ( null === $way || in_array( null, $shares, true ) || ! is_string( $data['group'] ?? null ) || ! is_string( $data['request'] ?? null ) || ! is_string( $data['version'] ?? null ) || self::SCHEMA !== ( $data['schema'] ?? null ) ) {
			return null;
		}

		$is_done = $data['isDone'] ?? null;
		$attempt = $data['attempt'] ?? null;

		return new self( $data['group'], $data['request'], $data['version'], $way, $shares, true === $is_done, is_string( $attempt ) ? $attempt : '' );
	}
}
