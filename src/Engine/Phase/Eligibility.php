<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Phase;

use Casoware\CustomChoices\Engine\Catalog\IdentityResolver;
use Casoware\CustomChoices\Engine\Catalog\Product;
use Casoware\CustomChoices\Engine\Catalog\ProductIdentity;
use Casoware\CustomChoices\Engine\Catalog\SalesMode;
use Casoware\CustomChoices\Engine\Catalog\StockStatus;
use Casoware\CustomChoices\Engine\CatalogSnapshot;
use Casoware\CustomChoices\Engine\Evaluation\Evaluation;
use Casoware\CustomChoices\Engine\Evaluation\Occurrence;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;

/**
 * Phase 5: every occurrence is one exact product that may be sold in this role, has a price and can be had.
 *
 * Of each occurrence the first problem is reported. A product whose quantity is tracked is judged by its
 * balance, in the next phase.
 */
final class Eligibility implements Phase {
	public function run( Evaluation $evaluation ): array {
		$issues   = array();
		$resolver = new IdentityResolver( $evaluation->catalog );

		foreach ( $evaluation->occurrences as $occurrence ) {
			$given    = $occurrence->given + ( $evaluation->selection->binding_attributes[ $occurrence->path ] ?? array() );
			$identity = Occurrence::HOST === $occurrence->path && null !== $evaluation->host
				? $evaluation->host
				: $resolver->resolve( $occurrence->path, $occurrence->product_id, $occurrence->variation_id, $given, $occurrence->fixed );

			if ( $identity instanceof ProductIdentity ) {
				$product = $evaluation->catalog->product( $identity->concrete_id() );
				$code    = null === $product ? IssueCode::ProductUnavailable : $this->refuse( $occurrence, $product, $evaluation->catalog );

				$evaluation->names[ $occurrence->path ] = null !== $product && $evaluation->catalog->is_published( $product ) ? $product->name : '';

				if ( null === $code ) {
					$evaluation->identities[ $occurrence->path ] = $identity;
				} else {
					$issues[] = new Issue( $code, $occurrence->path );
				}
			} else {
				array_push( $issues, ...$identity );
			}
		}

		return $issues;
	}

	private function refuse( Occurrence $occurrence, Product $product, CatalogSnapshot $catalog ): ?IssueCode {
		return match ( true ) {
			Occurrence::HOST !== $occurrence->path && ! $catalog->sells_as_component( $product ) => IssueCode::NotAComponent,
			$occurrence->independent && ! $catalog->sells_standalone( $product )                => IssueCode::ComponentOnlyDetach,
			$occurrence->independent && ! $catalog->sells_alone( $product ),
			Occurrence::HOST !== $occurrence->path && $catalog->has_required_choices( $product ) => IssueCode::RequiredChoices,
			null === $product->active_price                                                    => IssueCode::MissingPrice,
			null === $product->stock_owner_id && StockStatus::OutOfStock === $product->stock_status => IssueCode::OutOfStock,
			default                                                                            => null,
		};
	}
}
