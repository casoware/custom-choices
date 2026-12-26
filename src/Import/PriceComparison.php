<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Casoware\CustomChoices\Clock;
use Casoware\CustomChoices\Engine\Catalog\IdentityResolver;
use Casoware\CustomChoices\Engine\Catalog\Product;
use Casoware\CustomChoices\Engine\Catalog\ProductType;
use Casoware\CustomChoices\Engine\Catalog\SalesMode;
use Casoware\CustomChoices\Engine\Catalog\StockStatus;
use Casoware\CustomChoices\Engine\CatalogSnapshot;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Evaluator;
use Casoware\CustomChoices\Engine\PriceContext;
use Casoware\CustomChoices\Engine\Selection;

/**
 * Compares what shoppers pay today with what the new definition will charge: for every variation, every visible
 * answer with every value that its part leaves open, no answer where that is allowed, and one and two units. A price that the reviewer has changed is expected to
 * differ by exactly that change.
 *
 * Only prices are compared. Stock, publication and sales channels are left out here, because they say whether something
 * can be bought and not what it costs; the publication checks them. It never runs for a shopper.
 */
final readonly class PriceComparison {
	/** Selections of one host. Each is computed for every quantity. */
	private const MAX_SELECTIONS = 1000;

	public function __construct( private Evaluator $evaluator ) {}

	/**
	 * @param Definition         $definition For the host.
	 * @param CatalogSnapshot    $catalog    With the host, its variations and all parts.
	 * @param array<int, string> $old_prices Of one unit of the host or of each variation, as the shop has them.
	 * @param array<array-key, array<int, Decision>> $mapping By field ID and option index.
	 */
	public function compare( Definition $definition, SourceHost $source, CatalogSnapshot $catalog, array $old_prices, array $mapping, PriceContext $prices ): HostPrices {
		$host = $catalog->product( $source->id );

		if ( null === $host || array() === $source->groups ) {
			return new HostPrices();
		}

		$roles   = DocumentBuilder::roles( $source, $mapping );
		$answers = array();
		$counts  = array();

		foreach ( $source->groups as $group ) {
			list( $answers[], $counts[] ) = self::answers( $group, $mapping[ $group->field_id ] ?? array(), $catalog );
		}

		list( $bases, $offered ) = self::bases( $host, $catalog );

		$possible   = array_product( array( $offered, ...$counts, count( HostPrices::QUANTITIES ) ) );
		$old        = new LegacyPrices( $source->groups, $prices->decimals );
		$expected   = new LegacyPrices( $source->groups, $prices->decimals, array_map( static fn( SourceGroup $group ): array => array_filter( array_map( static fn( Decision $decision ): ?string => $decision->price, $mapping[ $group->field_id ] ?? array() ), is_string( ... ) ), $source->groups ) );
		$prices     = new PriceContext( $prices->currency, $prices->decimals, $prices->tax_included );
		$catalog    = self::prices_only( $catalog );
		$selections = array();

		foreach ( self::combinations( array( array_keys( $bases ), ...$answers ) ) as $combination ) {
			$base   = $bases[ (int) array_shift( $combination ) ];
			$chosen = array();
			$open   = array();
			$given  = array();

			foreach ( $combination as $at => list( 'index' => $index, 'open' => $values ) ) {
				if ( null !== $index ) {
					$chosen[ DocumentBuilder::node_id( $source->groups[ $at ] ) ] = DocumentBuilder::option_id( $source->groups[ $at ], $source->groups[ $at ]->options[ $index ] );
				}

				if ( array() !== $values ) {
					$open[ $at ]                                    = $values;
					$given[ $roles[ $source->groups[ $at ]->key ] ] = $values;
				}
			}

			$indexes = array_column( $combination, 'index' );

			$price        = $old_prices[ $base['variationId'] ?? $host->id ] ?? '';
			$selections[] = array(
				'variationId' => $base['variationId'],
				'attributes'  => $base['attributes'],
				'answers'     => $indexes,
				'open'        => $open,
				'old'         => array_map( static fn( int $quantity ): ?int => $old->line( $price, $indexes, $quantity ), HostPrices::QUANTITIES ),
				'expected'    => array_map( static fn( int $quantity ): ?int => $expected->line( $price, $indexes, $quantity ), HostPrices::QUANTITIES ),
				'new'         => array_map(
					fn( int $quantity ): ?int => $this->evaluator->evaluate( array( $definition ), Selection::of( $host->id, $base['variationId'], $base['attributes'], $quantity, $definition->key(), $chosen, $given, array() ), $catalog, $prices, Clock::now()->setTimezone( wp_timezone() ) )->subtotal,
					HostPrices::QUANTITIES
				),
			);
		}

		return new HostPrices( $selections, (int) $possible );
	}

	/**
	 * What a shopper can answer to a dropdown. An option whose part leaves an attribute open is there once for each value.
	 *
	 * @param array<int, Decision> $decisions By option index.
	 * @return array{list<array{index: int|null, open: array<string, string>}>, int} And how many there are.
	 */
	private static function answers( SourceGroup $group, array $decisions, CatalogSnapshot $catalog ): array {
		$answers = array();
		$count   = 0;

		foreach ( $group->answers() as $index ) {
			$part    = $catalog->product( ( $decisions[ $index ?? -1 ] ?? null )?->part_id() ?? 0 );
			$choices = null === $part ? null : OpenChoices::of( $part, $catalog );
			$count  += $choices->possible ?? 1;

			foreach ( $choices->values ?? array( array() ) as $open ) {
				$answers[] = array(
					'index' => $index,
					'open'  => $open,
				);
			}
		}

		return array( $answers, $count );
	}

	/**
	 * What can be bought of the host without its dropdowns: itself, or a variation with a value for every attribute.
	 *
	 * @return array{list<array{variationId: int|null, attributes: array<string, string>}>, int} And how many there are. An estimate from above when there are too many to look at.
	 */
	private static function bases( Product $host, CatalogSnapshot $catalog ): array {
		if ( ProductType::Variable !== $host->type ) {
			return array(
				array(
					array(
						'variationId' => null,
						'attributes'  => array(),
					),
				),
				1,
			);
		}

		$axes  = $host->axes;
		$bases = array();
		$all   = (int) array_product( array_map( count( ... ), $axes ) );
		ksort( $axes, SORT_STRING );

		foreach ( self::combinations( array_values( $axes ) ) as $values ) {
			$attributes = array_combine( array_keys( $axes ), $values );
			$variation  = IdentityResolver::first_match( $host, $attributes );

			// WooCommerce does not offer a variation without a price.
			if ( null !== $variation && null !== $catalog->product( $variation )?->active_price ) {
				$bases[] = array(
					'variationId' => $variation,
					'attributes'  => $attributes,
				);
			}
		}

		return array( $bases, $all > self::MAX_SELECTIONS ? $all : count( $bases ) );
	}

	/**
	 * One of each list, in every way, up to a limit. Beyond it every value still comes once with the first of the
	 * others, before anything is left out.
	 *
	 * @template T
	 * @param list<list<T>> $lists
	 * @return list<list<T>>
	 */
	public static function combinations( array $lists ): array {
		if ( in_array( array(), $lists, true ) ) {
			return array();
		}

		$found = array();

		if ( array_product( array_map( count( ... ), $lists ) ) > self::MAX_SELECTIONS ) {
			foreach ( $lists as $at => $values ) {
				foreach ( array_keys( $values ) as $index ) {
					$digits                             = array_fill( 0, count( $lists ), 0 );
					$digits[ $at ]                      = $index;
					$found[ implode( ',', $digits ) ] ??= $digits;
				}
			}
		}

		$sizes  = array_map( count( ... ), $lists );
		$digits = array_fill( 0, count( $lists ), 0 );
		$at     = 0;

		for ( $left = self::MAX_SELECTIONS - count( $found ); $left > 0 && $at >= 0; ) {
			$left -= isset( $found[ implode( ',', $digits ) ] ) ? 0 : 1;

			$found[ implode( ',', $digits ) ] = $digits;

			// Count up, the last list fastest.
			for ( $at = array_key_last( $sizes ); $at >= 0 && ++$digits[ $at ] >= $sizes[ $at ]; $at-- ) {
				$digits[ $at ] = 0;
			}
		}

		return array_values( array_map( static fn( array $digits ): array => array_map( static fn( array $values, int $index ): mixed => $values[ $index ], $lists, $digits ), $found ) );
	}

	/** The same products as if all of them could be bought in any number. */
	private static function prices_only( CatalogSnapshot $catalog ): CatalogSnapshot {
		return new CatalogSnapshot(
			array_map(
				static fn( Product $product ): Product => new Product(
					...array_replace(
						get_object_vars( $product->alone() ),
						array(
							'published'         => true,
							'purchasable'       => true,
							'sales_mode'        => SalesMode::Both,
							'own_sku'           => "#$product->id",
							'is_sku_unique'     => true,
							'stock_owner_id'    => null,
							'stock_status'      => StockStatus::InStock,
							'sold_individually' => false,
						)
					)
				),
				$catalog->products
			)
		);
	}
}
