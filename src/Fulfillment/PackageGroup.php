<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Fulfillment;

use Casoware\CustomChoices\Cart\Group;
use WC_Product;

/**
 * How the rows of one group in the cart are packed.
 *
 * The row of the host has kept what the plan says, see Engine\Plan::packing(). When there is nothing, the installed
 * parts travel in the host.
 *
 * | Mode      | The host                                          | An installed part  | Any other part |
 * |-----------|---------------------------------------------------|--------------------|----------------|
 * | none      | is shipped as the product that it is              | is in the host     | is shipped     |
 * | assembled | is the container, even if its product is virtual  | is in the host     | is shipped     |
 * | loose     | is not shipped, and its amounts go to the parts   | is shipped         | is shipped     |
 * | virtual   | is not shipped                                    | is not shipped     | is not shipped |
 *
 * A service is never shipped.
 */
final readonly class PackageGroup {
	/**
	 * @param string                                       $mode      One of the table, `host` for none.
	 * @param array<string, mixed>                         $container What the host is when it is packed, by the names of
	 *                                                                Engine\Plan::packing(). Empty for the product that it is.
	 * @param list<array{int|string, int|string, float}>   $places    Package, key of the row and share of the units, for
	 *                                                                every row that has the amounts of those that leave.
	 * @param array<string, mixed>|null                    $outside   Row of a host that WooCommerce does not ship, and that
	 *                                                                counts all the same.
	 */
	private function __construct(
		public string $mode,
		public array $container,
		public array $places,
		public ?array $outside,
	) {}

	/**
	 * @param array<array<array<string, mixed>>> $packages Rows by package.
	 * @param array<array<string, mixed>>        $cart     All rows, for the hosts that are in no package.
	 * @return array<string, self> By group.
	 */
	public static function read( array $packages, array $cart ): array {
		$members = array();
		$hosts   = array();

		foreach ( $packages as $index => $rows ) {
			foreach ( $rows as $key => $row ) {
				$group = self::id( $row );

				if ( null !== $group && (float) ( $row['quantity'] ?? 0 ) > 0 ) {
					$members[ $group ][] = array( $index, $key, $row );
				}
			}
		}

		foreach ( array() === $members ? array() : $cart as $row ) {
			if ( self::is_host( $row ) ) {
				$hosts[ (string) self::id( $row ) ] = $row;
			}
		}

		$groups = array();

		foreach ( $members as $group => $rows ) {
			$groups[ $group ] = self::of( $rows, $hosts[ $group ] ?? null );
		}

		return $groups;
	}

	/**
	 * @param non-empty-list<array{int|string, int|string, array<string, mixed>}> $members Package, key and row.
	 * @param array<string, mixed>|null                                           $in_cart Row of the host.
	 */
	private static function of( array $members, ?array $in_cart ): self {
		$hosts     = array_values( array_filter( $members, static fn( array $member ): bool => self::is_host( $member[2] ) ) );
		$parts     = array_values( array_filter( $members, static fn( array $member ): bool => ! self::is_host( $member[2] ) && 'virtual' !== self::supply( $member[2] ) ) );
		$installed = array_values( array_filter( $parts, static fn( array $member ): bool => 'installed' === self::supply( $member[2] ) ) );
		$host      = $hosts[0][2] ?? $in_cart;
		$packing   = $host['cwchoice']['packing'] ?? null;
		$packing   = is_array( $packing ) && is_string( $packing['mode'] ?? null ) ? $packing : array( 'mode' => 'host' );
		$container = 'assembled' === $packing['mode'] && ( $packing['containers'] ?? 0 ) > 0 ? $packing : array();
		$is_absent = array() === $hosts && ( $host['data'] ?? null ) instanceof WC_Product && ! $host['data']->needs_shipping();

		if ( 'loose' === $packing['mode'] ) {
			return new self( 'loose', array(), self::shares( $parts ), $is_absent ? $host : null );
		}

		if ( $is_absent && array() !== $container && array() !== $installed ) {
			return new self( 'assembled', $container, array( array( $installed[0][0], $host['key'], 1.0 ) ), $host );
		}

		return new self( $packing['mode'], $container, 'virtual' === $packing['mode'] ? array() : self::shares( $hosts ), null );
	}

	/**
	 * Whether a row of the group is goods, alone or in the host.
	 *
	 * @param array<string, mixed> $row
	 */
	public function ships( array $row ): bool {
		return 'virtual' !== $this->mode && 'virtual' !== self::supply( $row ) && ! ( 'loose' === $this->mode && self::is_host( $row ) );
	}

	/**
	 * Whether a row of the group is no item of the package.
	 *
	 * @param array<string, mixed> $row
	 */
	public function leaves( array $row ): bool {
		return ! $this->ships( $row ) || ( 'loose' !== $this->mode && 'installed' === self::supply( $row ) && array() !== $this->places );
	}

	/**
	 * Whether the amounts of a row that leaves are part of the value of the goods.
	 *
	 * @param array<string, mixed> $row
	 */
	public function counts( array $row ): bool {
		return $this->ships( $row ) || ( 'loose' === $this->mode && self::is_host( $row ) );
	}

	/**
	 * The group that a row says it belongs to.
	 *
	 * @param array<string, mixed> $row
	 */
	public static function id( array $row ): ?string {
		$group = is_array( $row['cwchoice'] ?? null ) ? $row['cwchoice']['group'] ?? null : null;

		return is_string( $group ) ? $group : null;
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function is_host( array $row ): bool {
		return null !== self::id( $row ) && Group::HOST === ( $row['cwchoice']['path'] ?? null );
	}

	/**
	 * @param array<string, mixed> $row Of a group.
	 */
	private static function supply( array $row ): ?string {
		return $row['cwchoice']['fulfillment'] ?? null;
	}

	/**
	 * An extension can divide the units of a row among packages; each then has its share.
	 *
	 * @param list<array{int|string, int|string, array<string, mixed>}> $members
	 * @return list<array{int|string, int|string, float}>
	 */
	private static function shares( array $members ): array {
		$units = array_sum( array_map( static fn( array $member ): float => (float) $member[2]['quantity'], $members ) );

		return array_map( static fn( array $member ): array => array( $member[0], $member[1], (float) $member[2]['quantity'] / $units ), $members );
	}
}
