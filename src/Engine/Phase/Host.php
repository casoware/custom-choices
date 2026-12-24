<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Phase;

use Casoware\CustomChoices\Engine\Catalog\IdentityResolver;
use Casoware\CustomChoices\Engine\Catalog\SalesMode;
use Casoware\CustomChoices\Engine\Evaluation\Evaluation;
use Casoware\CustomChoices\Engine\Evaluation\Occurrence;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Validation\Publication;

/**
 * Phase 2: the selection was made for the revisions in force, and the host is exactly one product for sale.
 */
final class Host implements Phase {
	public function run( Evaluation $evaluation ): array {
		$issues = array();

		if ( $evaluation->selection->revisions !== $evaluation->revisions() ) {
			$issues[] = new Issue( IssueCode::StaleRevision, 'definitionRevision', allowed: array( $evaluation->revisions() ) );
		}

		array_push( $issues, ...Publication::collisions( ...$evaluation->definitions ) );

		$selection = $evaluation->selection;
		$identity  = ( new IdentityResolver( $evaluation->catalog ) )->resolve( Occurrence::HOST, $selection->host_id, $selection->variation_id, $selection->attributes );
		$refused   = $this->refuse_sale( $evaluation );

		if ( null !== $refused ) {
			$issues[] = new Issue( $refused, Occurrence::HOST );
		} elseif ( is_array( $identity ) ) {
			array_push( $issues, ...$identity );
		} else {
			$evaluation->host = $identity;
		}

		return $issues;
	}

	private function refuse_sale( Evaluation $evaluation ): ?IssueCode {
		$product = $evaluation->catalog->product( $evaluation->selection->concrete_host_id() );

		if ( null === $product || $evaluation->catalog->sells_standalone( $product ) ) {
			return null;
		}

		$modes = array( $product->sales_mode, $evaluation->catalog->parent_of( $product )?->sales_mode );

		return in_array( SalesMode::ComponentOnly, $modes, true ) && ! in_array( SalesMode::Disabled, $modes, true ) ? IssueCode::ComponentOnly : IssueCode::NotForSale;
	}
}
