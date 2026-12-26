<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Closure;

/**
 * A plan as a table for a spreadsheet: one row for each option. Names of columns and states stay the same in every
 * language; problems are in words.
 */
final class PlanCsv {
	private const COLUMNS = array( 'Product ID', 'SKU', 'Name', 'Visibility', 'State', 'Dropdown ID', 'Dropdown', 'Required', 'Option', 'Label', 'Visible', 'Price type', 'Price', 'Decision', 'Part ID', 'Part SKU', 'Supplied', 'Compared prices', 'Different prices', 'Problems', 'New price' );

	/** Characters with which a spreadsheet starts a formula. */
	private const FORMULA = '/^[\s\x00-\x1F]*[=+\-@|%]/u';

	/**
	 * @param Closure(Problem): string $say What a problem is, in words for staff.
	 */
	public static function of( ImportPlan $plan, Closure $say ): string {
		$lines = array( self::COLUMNS );

		foreach ( $plan->hosts as $host ) {
			$product = array( $host->id, $host->facts->sku ?? $host->source->sku, $host->facts->name ?? '', $host->visibility(), $host->state );
			$prices  = array( $host->prices->cases . '/' . $host->prices->possible, count( $host->prices->differences ) );

			// Metadata that cannot be read has no options, and has to be seen all the same.
			if ( array() === $host->source->groups ) {
				$lines[] = array( ...$product, ...array_fill( 0, 12, '' ), ...$prices, self::problems( $host, null, null, $say ), '' );
			}

			foreach ( $host->source->groups as $group ) {
				foreach ( $group->options as $option ) {
					$decision = $host->decision( $group, $option );
					$part_ids = $decision?->part_ids() ?? array();
					$lines[]  = array(
						...$product,
						"id:$group->field_id",
						$group->name,
						$group->is_required ? 1 : 0,
						$option->index,
						$option->label,
						$option->is_visible ? 1 : 0,
						$option->price_type,
						$option->price,
						$decision->use ?? '',
						implode( ' ', $part_ids ),
						implode( ' ', array_map( static fn( int $id ): string => $host->parts[ $id ]->sku ?? '', $part_ids ) ),
						$decision->fulfillment ?? '',
						...$prices,
						self::problems( $host, $group, $option, $say ),
						$host->new_price( $group, $option ),
					);
				}
			}
		}

		return "\u{FEFF}" . implode( '', array_map( self::line( ... ), $lines ) );
	}

	/**
	 * Problems of the option, and of everything around it.
	 *
	 * @param Closure(Problem): string $say
	 */
	private static function problems( PlannedHost $host, ?SourceGroup $group, ?SourceOption $option, Closure $say ): string {
		$found = array();

		foreach ( $host->problems as $problem ) {
			$is_here = array() === $problem->options || ( null !== $option && in_array( $option->index, $problem->options, true ) );

			if ( $is_here && in_array( $problem->path, array( (string) $host->id, $group?->key ), true ) ) {
				$found[] = $say( $problem );
			}
		}

		return implode( ' ', array_unique( $found ) );
	}

	/**
	 * @param array<int|string> $cells
	 */
	private static function line( array $cells ): string {
		return implode( ',', array_map( static fn( int|string $cell ): string => '"' . str_replace( '"', '""', self::harmless( (string) $cell ) ) . '"', $cells ) ) . "\r\n";
	}

	/** The text with a sign before it that keeps a spreadsheet from calculating with it. */
	private static function harmless( string $text ): string {
		return 1 === preg_match( self::FORMULA, $text ) ? "'$text" : $text;
	}
}
