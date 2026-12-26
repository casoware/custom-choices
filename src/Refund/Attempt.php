<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

use Casoware\CustomChoices\Clock;
use Casoware\CustomChoices\Engine\Json;
use WC_Order_Refund;

/**
 * A refund for which the payment provider was about to be asked. It is stored with the order before that, and removed
 * when the refund is complete or the provider has declined.
 *
 * WooCommerce deletes a refund when something fails after the payment, and a process can die at any moment. An attempt
 * that is left over says that the money may have been returned, and has all that is needed to record the refund then.
 */
final readonly class Attempt {
	private const SCHEMA = 1;

	/** Characters of a message. Some payment methods put a whole answer of the provider into it. */
	private const DETAIL = 500;

	/**
	 * @param string               $id        Random. The same confirmation can be tried again after the first attempt was settled.
	 * @param string               $request   See RefundNote.
	 * @param string               $version   See RefundNote.
	 * @param array<string, Share> $shares    By path.
	 * @param array<string, int>   $stocked   Units that were to go back into stock, by path.
	 * @param array<string, int>   $taken     Units of the same lines that WooCommerce had taken from stock, by path.
	 * @param int                  $at        Unix time.
	 * @param bool                 $is_paid   Whether it is known that the provider returned the money.
	 * @param string               $detail    Message of what went wrong. Empty when the process died.
	 * @param Payment|null         $payment   Of the order when the provider was asked. Null when it was not noted.
	 * @param int|null             $refund_id Of the refund in WooCommerce when it is still there. Not stored.
	 */
	public function __construct(
		public string $id,
		public string $group,
		public string $request,
		public string $version,
		public Way $way,
		public array $shares,
		public array $stocked,
		public array $taken,
		public string $reason,
		public string $currency,
		public int $decimals,
		public int $at,
		public bool $is_paid = false,
		public string $detail = '',
		public ?Payment $payment = null,
		public ?int $refund_id = null,
	) {}

	/** The one that carries out a preview. */
	public static function of( Preview $preview, string $request, string $reason ): self {
		return new self(
			bin2hex( random_bytes( 16 ) ),
			$preview->account->group,
			$request,
			$preview->version,
			$preview->choice->way,
			$preview->shares,
			$preview->stocked,
			Restock::taken( $preview->account, $preview->stocked ),
			$reason,
			$preview->schedule->currency,
			$preview->schedule->decimals,
			Clock::now()->getTimestamp(),
			payment: $preview->payment
		);
	}

	/**
	 * After something went wrong.
	 *
	 * @param array<string, int> $back Units that are in stock again already, by path. They do not go back a second time.
	 */
	public function failed( bool $is_paid, string $detail, array $back = array() ): self {
		$less = static fn( array $units ): array => array_combine( array_keys( $units ), array_map( static fn( string $path, int $count ): int => max( 0, $count - ( $back[ $path ] ?? 0 ) ), array_keys( $units ), $units ) );

		return $this->with(
			array(
				'stocked' => $less( $this->stocked ),
				'taken'   => $less( $this->taken ),
				'is_paid' => $this->is_paid || $is_paid,
				'detail'  => mb_substr( wp_check_invalid_utf8( $detail, true ), 0, self::DETAIL ),
			)
		);
	}

	/** With the refund that it left in WooCommerce, which knows whether it was paid. */
	public function left( WC_Order_Refund $refund ): self {
		return $this->with(
			array(
				'is_paid'   => $this->is_paid || $refund->get_refunded_payment( 'edit' ),
				'refund_id' => $refund->get_id(),
			)
		);
	}

	/** Minor units, with tax. */
	public function gross(): int {
		return Balance::sum( $this->shares );
	}

	/** What its refund says about itself. */
	public function note(): RefundNote {
		return new RefundNote( $this->group, $this->request, $this->version, $this->way, $this->shares, attempt: $this->id );
	}

	public function to_json(): string {
		return Json::canonical(
			array(
				'schema'   => self::SCHEMA,
				'id'       => $this->id,
				'group'    => $this->group,
				'request'  => $this->request,
				'version'  => $this->version,
				'way'      => $this->way->value,
				'lines'    => (object) array_map( static fn( Share $share ): array => $share->to_array(), $this->shares ),
				'stocked'  => (object) $this->stocked,
				'taken'    => (object) $this->taken,
				'reason'   => $this->reason,
				'currency' => $this->currency,
				'decimals' => $this->decimals,
				'at'       => $this->at,
				'isPaid'   => $this->is_paid,
				'detail'   => $this->detail,
			) + ( null === $this->payment ? array() : array( 'payment' => $this->payment->to_array() ) )
		);
	}

	/**
	 * @return self|null Null when the data are no attempt.
	 */
	public static function from( mixed $json ): ?self {
		$data   = is_string( $json ) ? json_decode( $json, true ) : null;
		$data   = is_array( $data ) && self::SCHEMA === ( $data['schema'] ?? null ) ? $data : array();
		$way    = is_string( $data['way'] ?? null ) ? Way::tryFrom( $data['way'] ) : null;
		$shares = is_array( $data['lines'] ?? null ) ? array_map( Share::from( ... ), $data['lines'] ) : array( null );
		$texts  = array_filter( array_intersect_key( $data, array_flip( array( 'id', 'group', 'request', 'version', 'reason', 'currency', 'detail' ) ) ), is_string( ... ) );
		$counts = array_filter( array_intersect_key( $data, array_flip( array( 'stocked', 'taken' ) ) ), static fn( mixed $units ): bool => is_array( $units ) && array() === array_filter( $units, static fn( mixed $count ): bool => ! is_int( $count ) ) );

		if ( null === $way || in_array( null, $shares, true ) || count( $texts ) < 7 || count( $counts ) < 2 || ! is_int( $data['decimals'] ?? null ) || ! is_int( $data['at'] ?? null ) ) {
			return null;
		}

		$is_paid = $data['isPaid'] ?? null;

		return new self( $texts['id'], $texts['group'], $texts['request'], $texts['version'], $way, $shares, $counts['stocked'], $counts['taken'], $texts['reason'], $texts['currency'], $data['decimals'], $data['at'], true === $is_paid, $texts['detail'], Payment::from( $data['payment'] ?? null ) );
	}

	/**
	 * @param array<string, mixed> $changes By property.
	 */
	private function with( array $changes ): self {
		return new self( ...$changes + get_object_vars( $this ) );
	}
}
