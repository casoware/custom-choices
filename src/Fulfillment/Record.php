<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Fulfillment;

use Casoware\CustomChoices\Order\Snapshot;

/**
 * The snapshot of a build whose parts that this module reads are all there. Other plugins and imports can write to an
 * order, and a list for the warehouse must not break in the middle because of one of them.
 *
 * @phpstan-type RecordedLine array{path: string, role: string, label: string, name: string, units: int, fulfillment: string|null, independent: bool, product: array{productId: int, variationId?: int|null, effectiveSku: string}, perHost?: bool}
 * @phpstan-type RecordedAnswer array{path: string, label: string, type: string, outcome: string, value: string|bool|list<string>|null, labels: list<string>, codes: list<string>, instructions: list<string>, private?: bool}
 */
final readonly class Record {
	/**
	 * @param array<string, RecordedLine> $lines   By path, without products that were bought as items of their own.
	 * @param list<RecordedAnswer>        $answers
	 * @param array<string, bool>         $packed  Paths of the goods that were in a parcel.
	 * @param array<string, int>          $apart   Units of the products that were chosen as items of their own, by name.
	 */
	private function __construct(
		public Snapshot $snapshot,
		public array $lines,
		public array $answers,
		public array $packed,
		public array $apart,
		public string $definition,
		public string $locale,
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

		if ( ! is_array( $data['packages'] ?? null ) || ! is_string( $data['currency'] ?? null ) || ! is_int( $data['decimals'] ?? null ) || ! is_string( $data['locale'] ?? null ) || ! is_string( $data['selection']['definitionRevision'] ?? null )
			|| ! self::all( $lines, self::is_line( ... ) ) || ! self::all( $data['answers'], self::is_answer( ... ) ) || ! is_array( $data['independent'] ?? array() ) ) {
			return null;
		}

		foreach ( $data['packages'] as $package ) {
			if ( ! is_array( $package ) || ! is_array( $package['contents'] ?? null ) ) {
				return null;
			}

			$packed += array_fill_keys( array_map( strval( ... ), array_keys( $package['contents'] ) ), true );
		}

		foreach ( $data['independent'] ?? array() as $product ) {
			if ( ! is_array( $product ) || ! is_string( $product['name'] ?? null ) || ! is_int( $product['units'] ?? null ) ) {
				return null;
			}

			$apart[ $product['name'] ] = ( $apart[ $product['name'] ] ?? 0 ) + $product['units'];
		}

		$own = array_column( array_filter( $lines, static fn( array $line ): bool => ! $line['independent'] ), null, 'path' );

		return new self( $snapshot, $own, $data['answers'], $packed, $apart, $data['selection']['definitionRevision'], $data['locale'] );
	}

	/**
	 * @param array<mixed>            $values
	 * @param callable( mixed ): bool $is
	 */
	private static function all( array $values, callable $is ): bool {
		return array_is_list( $values ) && count( $values ) === count( array_filter( $values, $is ) );
	}

	private static function is_line( mixed $line ): bool {
		if ( ! is_array( $line ) || ! self::has_texts( $line, array( 'path', 'role', 'label', 'name' ) ) || ! is_int( $line['units'] ?? null ) || ! is_bool( $line['independent'] ?? null ) || ! is_bool( $line['perHost'] ?? false ) ) {
			return false;
		}

		$product     = $line['product'] ?? null;
		$fulfillment = $line['fulfillment'] ?? null;

		return ( null === $fulfillment || is_string( $fulfillment ) ) && is_array( $product ) && self::has_texts( $product, array( 'effectiveSku' ) ) && is_int( $product['productId'] ?? null ) && is_int( $product['variationId'] ?? 0 );
	}

	private static function is_answer( mixed $answer ): bool {
		if ( ! is_array( $answer ) || ! self::has_texts( $answer, array( 'path', 'label', 'type', 'outcome' ) ) || ! array_key_exists( 'value', $answer ) ) {
			return false;
		}

		foreach ( array( 'labels', 'codes', 'instructions' ) as $list ) {
			if ( ! is_array( $answer[ $list ] ?? null ) || ! self::all( $answer[ $list ], is_string( ... ) ) ) {
				return false;
			}
		}

		$value = $answer['value'];

		return null === $value || is_string( $value ) || is_bool( $value ) || ( is_array( $value ) && self::all( $value, is_string( ... ) ) );
	}

	/**
	 * @param array<mixed> $values
	 * @param list<string> $keys
	 */
	private static function has_texts( array $values, array $keys ): bool {
		foreach ( $keys as $key ) {
			if ( ! is_string( $values[ $key ] ?? null ) ) {
				return false;
			}
		}

		return true;
	}
}
