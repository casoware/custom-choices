<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cart;

use Casoware\CustomChoices\Quote\CartRows;

/**
 * Reads the groups out of the rows of a cart. The host row says which rows belong to it; every other one that
 * claims to, and every one that is missing, makes the group broken.
 */
final class GroupGraph {
	/**
	 * @param array<string, array<string, mixed>> $contents Of the cart.
	 * @return array<string, Group> By ID, in the order of the cart.
	 */
	public static function read( array $contents ): array {
		$rows = array();

		foreach ( $contents as $key => $row ) {
			$id = CartRows::group_of( $row );

			if ( null !== $id ) {
				$rows[ $id ][ $key ] = self::facts( $row );
			}
		}

		$groups = array();

		foreach ( $rows as $id => $facts ) {
			$groups[ $id ] = self::group( (string) $id, $facts );
		}

		return $groups;
	}

	/**
	 * Rows that a saved cart brings back when it is merged at login, although the cart has them already: those of an
	 * older version of a group that is complete without them, and those of a group that the same request had put into
	 * the cart before the shopper logged out.
	 *
	 * @param array<string, array<string, mixed>> $contents Of the cart.
	 * @return list<string> Cart keys.
	 */
	public static function outdated( array $contents ): array {
		$outdated = array();
		$seen     = array();

		// WooCommerce puts the rows of the saved cart first.
		foreach ( array_reverse( self::read( $contents ) ) as $group ) {
			if ( null === $group->host_key ) {
				continue;
			}

			if ( $group->is_complete() ) {
				$submission = "$group->request $group->selection";

				if ( '' !== $group->request && isset( $seen[ $submission ] ) ) {
					array_push( $outdated, ...array_map( strval( ... ), array_keys( $group->paths ) ) );
				}

				$seen[ $submission ] = true;
				continue;
			}

			$older = array_filter( array_keys( $group->paths ), static fn( string $key ): bool => self::facts( $contents[ $key ] )['version'] < $group->version );
			$rest  = self::read( array_diff_key( array_intersect_key( $contents, $group->paths ), array_flip( $older ) ) )[ $group->id ] ?? null;

			if ( true === $rest?->is_complete() ) {
				array_push( $outdated, ...$older );
			}
		}

		return $outdated;
	}

	/**
	 * @param non-empty-array<string, array<string, mixed>> $rows By cart key.
	 */
	private static function group( string $id, array $rows ): Group {
		$host_key = null;

		foreach ( $rows as $key => $row ) {
			// Of two hosts, the newer one.
			if ( null !== $row['host'] && $row['version'] > ( null === $host_key ? -1 : $rows[ $host_key ]['version'] ) ) {
				$host_key = $key;
			}
		}

		$host    = null === $host_key ? null : $rows[ $host_key ]['host'];
		$version = null === $host_key ? max( array_column( $rows, 'version' ) ) : $rows[ $host_key ]['version'];
		$members = $host['members'] ?? array();
		$broken  = array();

		foreach ( $rows as $key => $row ) {
			if ( ( $members[ $row['path'] ] ?? null ) !== $key || $row['version'] !== $version || ! $row['is_whole'] ) {
				$broken[] = $row['path'];
			}
		}

		array_push( $broken, ...array_map( strval( ... ), array_keys( array_diff( $members, array_keys( $rows ) ) ) ) );

		return new Group(
			$id,
			$version,
			$host_key,
			array_map( static fn( array $row ): string => $row['path'], $rows ),
			array_column( $rows, 'amount', 'path' ),
			array_column( $rows, 'quantity', 'path' ),
			null === $host_key ? 0 : $rows[ $host_key ]['quantity'],
			$host['selection'] ?? '',
			$host['record'] ?? null,
			$host['independent'] ?? array(),
			$host['apart'] ?? array(),
			$host['request'] ?? '',
			array_values( array_unique( $broken ) ),
			$host['items'] ?? array()
		);
	}

	/**
	 * What GroupWriter stored in a row, whatever became of it.
	 *
	 * @param array<string, mixed> $row
	 * @return array{path: string, version: int, amount: int, quantity: int, is_whole: bool, host: array<string, mixed>|null}
	 */
	private static function facts( array $row ): array {
		$facts    = is_array( $row[ CartRows::KEY ] ) ? $row[ CartRows::KEY ] : array();
		$path     = is_string( $facts['path'] ?? null ) ? $facts['path'] : '';
		$quantity = $row['quantity'] ?? 0;
		$is_host  = Group::HOST === $path && is_string( $facts['selection'] ?? null ) && is_array( $facts['members'] ?? null ) && is_array( $facts['record'] ?? null );

		return array(
			'path'     => $path,
			'version'  => is_int( $facts['version'] ?? null ) ? $facts['version'] : 0,
			'amount'   => is_int( $facts['amount'] ?? null ) ? $facts['amount'] : 0,
			'quantity' => (int) $quantity,
			'is_whole' => is_int( $facts['amount'] ?? null ) && is_int( $facts['units'] ?? null ) && (float) $facts['units'] === (float) $quantity,
			'host'     => $is_host ? $facts : null,
		);
	}
}
