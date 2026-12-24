<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Evaluation;

use Casoware\CustomChoices\Engine\Definition\Fulfillment;
use Casoware\CustomChoices\Engine\Definition\PackageRule;
use Casoware\CustomChoices\Engine\Money;
use Casoware\CustomChoices\Engine\Overflow;
use Casoware\CustomChoices\Engine\Plan\Line;
use Casoware\CustomChoices\Engine\Plan\Package;

/**
 * Sorts the lines into the parcel of the host and separate goods.
 *
 * Without a package rule an installed part counts as part of the host's own weight. Of several definitions, the
 * first one with a rule decides.
 */
final class PackagePlan {
	/**
	 * @return list<Package>
	 * @throws Overflow When a weight or value is too large.
	 */
	public static function of( Evaluation $evaluation ): array {
		$rule = null;

		foreach ( $evaluation->definitions as $definition ) {
			$rule ??= $definition->package;
		}

		$mode     = $rule->mode ?? 'host';
		$grams    = array();
		$assembly = array();
		$separate = array();

		foreach ( 'virtual' === $mode ? array() : $evaluation->lines as $line ) {
			$product = $evaluation->catalog->product( $line->product->concrete_id() );

			if ( null === $product || $product->virtual || Fulfillment::Virtual === $line->fulfillment ) {
				continue;
			}

			$grams[ $line->path ] = Money::multiply( $product->grams ?? 0, $line->units );
			$is_host              = null === $line->fulfillment;

			if ( 'loose' !== $mode && ( $is_host || ( Fulfillment::Installed === $line->fulfillment && ! $line->independent ) ) ) {
				$assembly[] = $line;
			} elseif ( ! $is_host ) {
				$separate[] = $line;
			}
		}

		$quantity = $evaluation->selection->quantity;
		$packages = array();

		if ( array() !== $assembly ) {
			$packages[] = self::package( Package::ASSEMBLY, $assembly, $quantity, self::assembly_grams( 'assembled' === $mode ? $rule : null, $quantity, $grams, $assembly ) );
		}

		if ( array() !== $separate ) {
			$packages[] = self::package( Package::SEPARATE, $separate, 1, self::sum( $grams, $separate ) );
		}

		return $packages;
	}

	/**
	 * @param array<string, int> $grams By path.
	 * @param list<Line>         $lines
	 */
	private static function assembly_grams( ?PackageRule $rule, int $quantity, array $grams, array $lines ): int {
		$parts = array_values( array_filter( $lines, static fn( Line $line ): bool => null !== $line->fulfillment ) );

		return match ( $rule?->weight ) {
			'fixed'           => Money::multiply( $rule->fixed_grams ?? 0, $quantity ),
			'tare_plus_parts' => Money::add( Money::multiply( $rule->tare_grams ?? 0, $quantity ), self::sum( $grams, $parts ) ),
			default           => $grams[ Occurrence::HOST ] ?? 0,
		};
	}

	/**
	 * @param array<string, int> $grams By path.
	 * @param list<Line>         $lines
	 */
	private static function sum( array $grams, array $lines ): int {
		return Money::add( ...array_map( static fn( Line $line ): int => $grams[ $line->path ], $lines ) );
	}

	/**
	 * @param list<Line> $lines
	 */
	private static function package( string $id, array $lines, int $containers, int $grams ): Package {
		return new Package( $id, array_column( $lines, 'units', 'path' ), $containers, $grams, Money::add( ...array_map( static fn( Line $line ): int => $line->amount, $lines ) ) );
	}
}
