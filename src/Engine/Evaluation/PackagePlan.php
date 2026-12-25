<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Evaluation;

use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Definition\Fulfillment;
use Casoware\CustomChoices\Engine\Definition\PackageRule;
use Casoware\CustomChoices\Engine\Money;
use Casoware\CustomChoices\Engine\Overflow;
use Casoware\CustomChoices\Engine\Plan\Line;
use Casoware\CustomChoices\Engine\Plan\Package;

/**
 * Sorts the lines into the parcel of the host and separate goods.
 *
 * Without a package rule an installed part counts as part of the host's own weight. When that host is not shipped, there
 * is nothing that contains the part, and it is a separate one. Of several definitions, the first one with a rule decides.
 */
final class PackagePlan {
	/**
	 * @param list<Definition> $definitions In resolved order.
	 */
	public static function rule( array $definitions ): ?PackageRule {
		foreach ( $definitions as $definition ) {
			if ( null !== $definition->package ) {
				return $definition->package;
			}
		}

		return null;
	}

	/**
	 * @return list<Package>
	 * @throws Overflow When a weight or value is too large.
	 */
	public static function of( Evaluation $evaluation ): array {
		$rule     = self::rule( $evaluation->definitions );
		$mode     = $rule->mode ?? PackageRule::HOST;
		$quantity = $evaluation->selection->quantity;
		$has_host = PackageRule::LOOSE !== $mode && ( PackageRule::ASSEMBLED === $mode || false === $evaluation->catalog->product( $evaluation->selection->concrete_host_id() )?->virtual );
		$grams    = array();
		$assembly = array();
		$separate = array();

		foreach ( PackageRule::VIRTUAL === $mode ? array() : $evaluation->lines as $line ) {
			$product = $evaluation->catalog->product( $line->product->concrete_id() );
			$is_host = null === $line->fulfillment;

			// A container is shipped even if the shop sells its product as a virtual one.
			$is_goods = $is_host && PackageRule::ASSEMBLED === $mode ? null !== $product : false === $product?->virtual;

			if ( ! $is_goods || Fulfillment::Virtual === $line->fulfillment ) {
				continue;
			}

			$grams[ $line->path ] = Money::multiply( $product->grams ?? 0, $line->units );

			if ( $has_host && ( $is_host || ( Fulfillment::Installed === $line->fulfillment && ! $line->independent ) ) ) {
				$assembly[] = $line;
			} elseif ( ! $is_host ) {
				$separate[] = $line;
			}
		}

		// Such a container for nothing is not shipped.
		if ( 1 === count( $assembly ) && null === $assembly[0]->fulfillment && true === $evaluation->catalog->product( $assembly[0]->product->concrete_id() )?->virtual ) {
			$assembly = array();
		}

		$packages = array();

		if ( array() !== $assembly ) {
			$box        = PackageRule::ASSEMBLED === $mode ? $rule : null;
			$packages[] = new Package( Package::ASSEMBLY, self::contents( $assembly ), $quantity, self::assembly_grams( $box, $quantity, $grams, $assembly ), self::value( $assembly ), $box?->size, $box?->shipping_class, null !== $box );
		}

		if ( array() !== $separate ) {
			// What was paid for a host that only stands for its parts is what they are worth.
			$is_sold_as_host = PackageRule::LOOSE === $mode && array() !== array_filter( $separate, static fn( Line $line ): bool => ! $line->independent );
			$packages[]      = new Package( Package::SEPARATE, self::contents( $separate ), 1, self::sum( $grams, $separate ), self::value( $is_sold_as_host ? array( $evaluation->lines[0], ...$separate ) : $separate ) );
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
	 * @return array<string, int> Units by path.
	 */
	private static function contents( array $lines ): array {
		return array_column( $lines, 'units', 'path' );
	}

	/**
	 * @param list<Line> $lines
	 */
	private static function value( array $lines ): int {
		return Money::add( ...array_map( static fn( Line $line ): int => $line->amount, $lines ) );
	}
}
