<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

use Casoware\CustomChoices\Engine\Json;
use WC_Order;
use WC_Order_Item_Product;

/** One refund before anything is done. */
final readonly class Preview {
	/** What the preview was made from, and its result. A confirmation has to name it. */
	public string $version;

	/** Whom a refund through the payment provider would ask. */
	public Payment $payment;

	/**
	 * @param array<string, Share>    $shares    By path, in the order of the lines.
	 * @param array<string, int>      $stocked   Units that are in stock afterwards, by path. See Restock::of().
	 * @param array<string, Obstacle> $obstacles Why others do not, by path.
	 */
	public function __construct(
		WC_Order $order,
		public Account $account,
		public Schedule $schedule,
		public Balance $rest,
		public Choice $choice,
		public array $shares,
		public array $stocked,
		public array $obstacles = array(),
	) {
		$texts = static fn( array $by_path ): object => (object) array_map( static fn( Share $share ): array => $share->to_array(), $by_path );

		$this->payment = Payment::of( $order );
		$this->version = hash(
			'sha256',
			Json::canonical(
				array(
					'order'   => $order->get_id(),
					'payment' => $this->payment->identity(),
					'last'    => (string) $order->get_meta( Attempts::LAST ),
					'refunds' => array_map( static fn( object $refund ): int => $refund->get_id(), Accounts::refunds( $order ) ),
					'limit'   => $account->limit,
					'group'   => $account->group,
					'items'   => (object) array_map( static fn( WC_Order_Item_Product $item ): array => array( $item->get_id(), ...Restock::target( $item ) ), $account->items ),
					'way'     => $choice->way->value,
					'given'   => $texts( $shares ),
					'rest'    => $texts( $rest->left ),
					'stocked' => (object) $stocked,
				)
			)
		);
	}

	/** Minor units, with tax. */
	public function gross(): int {
		return Balance::sum( $this->shares );
	}
}
