<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Policy;

use Closure;
use LogicException;

/**
 * The permission to add one row of a group. It names the exact row and ends with the add, whatever happens.
 *
 * It lives in the memory of this request, so nothing that a client sends can open it.
 */
final class ChildAddContext {
	/** @var array{group: string, path: string, product_id: int, variation_id: int, units: int}|null */
	private ?array $open = null;

	/**
	 * @template T
	 * @param int          $variation_id 0 without one.
	 * @param Closure(): T $add
	 * @return T
	 */
	public function during( string $group, string $path, int $product_id, int $variation_id, int $units, Closure $add ): mixed {
		if ( null !== $this->open ) {
			throw new LogicException( 'A row of a group cannot be added while another one is.' );
		}

		$this->open = compact( 'group', 'path', 'product_id', 'variation_id', 'units' );

		try {
			return $add();
		} finally {
			$this->open = null;
		}
	}

	/**
	 * @param mixed $claim What the new row says about its group.
	 */
	public function permits( mixed $claim, int $product_id, int $variation_id, float $quantity ): bool {
		return null !== $this->open
			&& array(
				'group' => $this->open['group'],
				'path'  => $this->open['path'],
			) === $claim
			&& $this->open['product_id'] === $product_id
			&& $this->open['variation_id'] === $variation_id
			&& (float) $this->open['units'] === $quantity;
	}
}
