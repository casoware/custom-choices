<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Diagnostics;

use Casoware\CustomChoices\Catalog\Lockdown;
use Casoware\CustomChoices\Catalog\LockdownReport;
use Casoware\CustomChoices\Import\OpenCarts;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\References;

/** What happens in the shop when the plugin is switched off now. */
final readonly class ShutdownReport {
	/**
	 * @param LockdownReport $products    Products that could be bought on their own then.
	 * @param int            $definitions Definitions in force. Their products are sold without choices then.
	 * @param int            $carts       Open carts with a configured product, whose parts become ordinary items.
	 */
	private function __construct(
		public LockdownReport $products,
		public int $definitions,
		public int $carts,
	) {}

	public static function make( Database $database ): self {
		return new self(
			( new Lockdown( $database ) )->report(),
			self::definitions( $database ),
			( new OpenCarts( $database ) )->with_groups()
		);
	}

	/** Those in force, and the paused and trashed ones that keep products from being sold without their parts. */
	private static function definitions( Database $database ): int {
		$known = ( new References( $database ) )->look();

		return count( array_unique( array_column( array( ...$known['in_force'], ...$known['on_hold'] ), 'id' ) ) );
	}

	public function is_harmless(): bool {
		return 0 === $this->products->open && 0 === $this->definitions && 0 === $this->carts;
	}

	/**
	 * For people.
	 *
	 * @return list<string>
	 */
	public function sentences(): array {
		$sentences = array(
			/* translators: %s: number of products and variations. */
			array( $this->products->open, _n( '%s product is not sold on its own. Without the plugin, everybody who has its address can buy it.', '%s products are not sold on their own. Without the plugin, everybody who has their address can buy them.', $this->products->open, 'casoware-custom-choices' ) ),
			/* translators: %s: number of definitions. */
			array( $this->definitions, _n( '%s definition is published, or paused with required parts. Its products are sold without choices then.', '%s definitions are published, or paused with required parts. Their products are sold without choices then.', $this->definitions, 'casoware-custom-choices' ) ),
			/* translators: %s: number of carts. */
			array( $this->carts, _n( '%s open cart has a configured product. Its parts become ordinary items at their ordinary prices.', '%s open carts have configured products. Their parts become ordinary items at their ordinary prices.', $this->carts, 'casoware-custom-choices' ) ),
		);

		return array_values( array_map( static fn( array $sentence ): string => sprintf( $sentence[1], number_format_i18n( $sentence[0] ) ), array_filter( $sentences, static fn( array $sentence ): bool => $sentence[0] > 0 ) ) );
	}
}
