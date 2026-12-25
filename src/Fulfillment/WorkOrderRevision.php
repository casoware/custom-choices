<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Fulfillment;

use WC_Order;

/**
 * How often it has changed what there is to pick and to build for an order. It is stored with the order, together
 * with what there was at that time, so that anybody can tell whether something is different now.
 *
 * What counts is every item to pick and every part of a build, services included, with its units after refunds. The
 * status, prices and addresses are not part of it, and neither is what the catalog says about a product today.
 *
 * @phpstan-type WorkOrderLine array{build: string, path: string, label?: string, host: string, mark: string, name: string, sku: string, units: int|float}
 */
final readonly class WorkOrderRevision {
	/** Order metadata. It has no answers of the customer. */
	public const KEY = '_cwchoice_work_order';

	/** So many corrections are told; who holds an older sheet prints a new one in any case. */
	private const KEPT = 5;

	/**
	 * @param int                               $number    From 1.
	 * @param int                               $announced The last one that other plugins were told of. 0 for none.
	 * @param array<string, WorkOrderLine>      $lines
	 * @param array<int, list<WorkOrderChange>> $changes   By number of the revision, the latest first.
	 */
	private function __construct(
		public int $number,
		public int $announced,
		private array $lines,
		public array $changes,
	) {}

	/**
	 * @return self|null Null when the order has none yet. A part of it that cannot be read counts as different, so that no
	 *                   number is used twice.
	 */
	public static function of( WC_Order $order ): ?self {
		$json = $order->get_meta( self::KEY );
		$data = is_string( $json ) ? json_decode( $json, true ) : null;

		// Extensions copy orders with all their metadata.
		if ( ! is_array( $data ) || ( $data['order'] ?? null ) !== $order->get_id() || ! is_int( $data['revision'] ?? null ) ) {
			return null;
		}

		$lines   = array();
		$changes = array();

		foreach ( (array) ( $data['lines'] ?? array() ) as $line ) {
			if ( self::has( $line, array( 'build', 'path', 'host', 'mark', 'name', 'sku' ), array( 'units' ) ) ) {
				$lines[ self::key( $line ) ] = $line;
			}
		}

		foreach ( (array) ( $data['changes'] ?? array() ) as $number => $entries ) {
			foreach ( (array) $entries as $entry ) {
				if ( self::has( $entry, array( 'build', 'path', 'host', 'name', 'sku' ), array( 'from', 'to' ) ) ) {
					$changes[ (int) $number ][] = new WorkOrderChange( $entry['build'], $entry['path'], (string) ( $entry['label'] ?? '' ), $entry['host'], $entry['name'], $entry['sku'], $entry['from'], $entry['to'] );
				}
			}
		}

		return new self( $data['revision'], (int) ( $data['announced'] ?? 0 ), $lines, $changes );
	}

	public static function first( OrderSheet $sheet ): self {
		return new self( 1, 0, self::lines( $sheet ), array() );
	}

	/** Whether there is still the same to pick and to build. */
	public function covers( OrderSheet $sheet ): bool {
		// In any order: another plugin can sort the items, and a second payment creates them again.
		return self::units( $this->lines ) === self::units( self::lines( $sheet ) );
	}

	public function next( OrderSheet $sheet ): self {
		$lines = self::lines( $sheet );

		return new self( $this->number + 1, $this->announced, $lines, array_slice( array( $this->number + 1 => self::changes( $this->lines, $lines ) ) + $this->changes, 0, self::KEPT, true ) );
	}

	/** The same after others were told of it. */
	public function told(): self {
		return new self( $this->number, $this->number, $this->lines, $this->changes );
	}

	/** It is not stored yet. */
	public function write( WC_Order $order ): void {
		// As text: WordPress takes backslashes out of a list in the posts table.
		$order->update_meta_data(
			self::KEY,
			(string) wp_json_encode(
				array(
					'order'     => $order->get_id(),
					'revision'  => $this->number,
					'announced' => $this->announced,
					'lines'     => array_values( $this->lines ),
					'changes'   => (object) $this->changes,
				),
				JSON_INVALID_UTF8_SUBSTITUTE
			)
		);
	}

	/**
	 * @return array<string, WorkOrderLine> By what makes them the same.
	 */
	private static function lines( OrderSheet $sheet ): array {
		$found = array_filter( $sheet->lines, static fn( PickLine $line ): bool => '' === $line->build );
		$lines = array();

		foreach ( $sheet->builds as $build ) {
			array_push( $found, ...array_filter( $build->parts, static fn( PickLine $part ): bool => $part->units > 0 ) );
		}

		foreach ( $found as $line ) {
			$entry = array(
				'build' => $line->build,
				'path'  => $line->path,
				'label' => $line->label,
				'host'  => $line->host,
				'mark'  => $line->mark,
				'name'  => $line->name,
				'sku'   => $line->sku,
				'units' => $line->units,
			);
			$key   = self::key( $entry );

			$entry['units'] = Units::of( $entry['units'] + ( $lines[ $key ]['units'] ?? 0 ) );
			$lines[ $key ]  = $entry;
		}

		return $lines;
	}

	/**
	 * @param array<string, WorkOrderLine> $before
	 * @param array<string, WorkOrderLine> $now
	 * @return list<WorkOrderChange>
	 */
	private static function changes( array $before, array $now ): array {
		$changes = array();

		foreach ( $now + $before as $key => $line ) {
			// The same item with other units, or one that was there with other details, has one change and not two.
			$id   = isset( $before[ $key ], $now[ $key ] ) ? $key : implode( '|', array( $line['build'], $line['path'], $line['name'], $line['sku'] ) );
			$from = $before[ $key ]['units'] ?? 0;
			$to   = $now[ $key ]['units'] ?? 0;

			if ( $from !== $to ) {
				$known          = $changes[ $id ] ?? null;
				$changes[ $id ] = new WorkOrderChange( $line['build'], $line['path'], $line['label'] ?? '', $line['host'], $line['name'], $line['sku'], Units::of( $from + ( $known->from ?? 0 ) ), Units::of( $to + ( $known->to ?? 0 ) ) );
			}
		}

		return array_values( $changes );
	}

	/**
	 * @param array<string, WorkOrderLine> $lines
	 * @return array<string, int|float> Sorted.
	 */
	private static function units( array $lines ): array {
		$units = array_map( static fn( array $line ): int|float => $line['units'], $lines );
		ksort( $units );

		return $units;
	}

	/**
	 * @param array<string, mixed> $line
	 */
	private static function key( array $line ): string {
		return "$line[build]|$line[path]|$line[mark]";
	}

	/**
	 * @param list<string> $texts
	 * @param list<string> $numbers
	 * @phpstan-assert-if-true array<string, mixed> $entry
	 */
	private static function has( mixed $entry, array $texts, array $numbers ): bool {
		return is_array( $entry )
			&& array() === array_filter( $texts, static fn( string $key ): bool => ! is_string( $entry[ $key ] ?? null ) )
			&& array() === array_filter( $numbers, static fn( string $key ): bool => ! is_int( $entry[ $key ] ?? null ) && ! is_float( $entry[ $key ] ?? null ) );
	}
}
