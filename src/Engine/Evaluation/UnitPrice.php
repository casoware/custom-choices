<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Evaluation;

use Casoware\CustomChoices\Engine\Catalog\Product;
use Casoware\CustomChoices\Engine\Definition\PriceBasis;
use Casoware\CustomChoices\Engine\Definition\PriceMode;
use Casoware\CustomChoices\Engine\Definition\PriceRule;
use Casoware\CustomChoices\Engine\Fraction;
use Casoware\CustomChoices\Engine\Overflow;

/**
 * The exact price of one unit under a price rule. It is rounded later, once per line.
 */
final class UnitPrice {
	/**
	 * @param Product|null $host    With its clean catalog price, null when it is not known.
	 * @param int|null     $entered Minor units that the shopper entered.
	 * @return Fraction|null Never negative. Null when a price that the rule needs is missing.
	 * @throws Overflow When the price cannot be exact.
	 */
	public static function of( PriceRule $rule, Product $product, ?Product $host, ?int $entered = null ): ?Fraction {
		if ( null === $product->active_price ) {
			return null;
		}

		$own    = self::basis( $rule->basis, $product );
		$whole  = null === $host ? null : self::basis( $rule->basis, $host );
		$amount = $rule->amount ?? 0;
		$bps    = $rule->bps ?? 0;
		$nought = Fraction::of( 0 );
		$price  = match ( $rule->mode ) {
			PriceMode::Catalog        => Fraction::of( $product->active_price ),
			PriceMode::Included       => $nought,
			PriceMode::Fixed          => Fraction::of( $amount ),
			PriceMode::AmountOff      => $own?->minus( Fraction::of( $amount ) )->at_least( $nought ),
			PriceMode::PercentOff     => $own?->minus( $own->share( $bps ) )->at_least( $nought ),
			PriceMode::PercentPayable => $own?->share( $bps ),
			PriceMode::PercentOfHost  => $whole?->share( $bps ),
			PriceMode::Answer         => null === $entered ? null : Fraction::of( $entered ),
		};

		return $rule->sale_cap ? $price?->at_most( Fraction::of( $product->active_price ) ) : $price;
	}

	private static function basis( PriceBasis $basis, Product $product ): ?Fraction {
		$amount = PriceBasis::Regular === $basis ? $product->regular_price ?? $product->active_price : $product->active_price;

		return null === $amount ? null : Fraction::of( $amount );
	}
}
