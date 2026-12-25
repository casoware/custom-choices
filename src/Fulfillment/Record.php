<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Fulfillment;

use Casoware\CustomChoices\Order\Snapshot;

/**
 * The snapshot of a build whose parts that this module reads are all there. Other plugins and imports can write to an
 * order, and a list for the warehouse must not break in the middle because of one of them.
 *
 * @phpstan-type RecordedLine array{path: string, role: string, label: string, name: string, units: int, fulfillment: string|null, independent: bool, product: array{productId: int, variationId?: int|null, effectiveSku: string}, perHost?: bool}
 * @phpstan-type RecordedAnswer array{path: string, label: string, type: string, outcome: string, value: string|bool|list<string>|null, labels: list<string>, codes: list<string>, instructions: list<string>, private?: bool, erased?: bool}
 */
final readonly class Record {
	/**
	 * @param array<string, RecordedLine> $lines   By path, without products that were bought as items of their own.
	 * @param list<RecordedAnswer>        $answers
	 * @param array<string, bool>         $packed  Paths of the goods that were in a parcel.
	 * @param array<string, int>          $apart   Units of the products that were chosen as items of their own, by name.
	 * @param Container|null              $container Of the main product, when it was to be packed in one.
	 */
	private function __construct(
		public Snapshot $snapshot,
		public array $lines,
		public array $answers,
		public array $packed,
		public array $apart,
		public string $definition,
		public string $locale,
		public ?Container $container,
	) {}

	/**
	 * @return self|null Null when there is none, or when something in it is missing or is something else.
	 */
	public static function of( ?Snapshot $snapshot ): ?self {
		if ( null === $snapshot ) {
			return null;
		}

		$data   = $snapshot->data;
		$lines  = $data['lines'];
		$packed = array();
		$apart  = array();
		$box    = null;

		if ( ! is_array( $data['packages'] ?? null ) || ! is_string( $data['locale'] ?? null ) || ! is_string( $data['selection']['definitionRevision'] ?? null ) || ! is_array( $data['independent'] ?? array() ) ) {
			return null;
		}

		foreach ( $data['packages'] as $package ) {
			if ( ! is_array( $package ) || ! is_array( $package['contents'] ?? null ) ) {
				return null;
			}

			$packed += array_fill_keys( array_map( strval( ... ), array_keys( $package['contents'] ) ), true );
			$box   ??= Container::of( $package );
		}

		foreach ( $data['independent'] ?? array() as $product ) {
			if ( ! is_array( $product ) || ! is_string( $product['name'] ?? null ) || ! is_int( $product['units'] ?? null ) ) {
				return null;
			}

			$apart[ $product['name'] ] = ( $apart[ $product['name'] ] ?? 0 ) + $product['units'];
		}

		$own = array_column( array_filter( $lines, static fn( array $line ): bool => ! $line['independent'] ), null, 'path' );

		return new self( $snapshot, $own, $data['answers'], $packed, $apart, $data['selection']['definitionRevision'], $data['locale'], $box );
	}
}
