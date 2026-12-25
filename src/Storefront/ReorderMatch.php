<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use Casoware\CustomChoices\Quote\QuoteService;

/**
 * The choices of an earlier order for the definitions of today. Questions, options and products keep their IDs from
 * one revision to the next, so whatever still has a place goes there.
 *
 * It only leaves out what the form could not show: answers to questions that are gone or of another type now, and a
 * variation that nobody can buy. An option that is no longer offered stays, for the form to say so. Nothing is ever
 * chosen in the place of something else.
 */
final readonly class ReorderMatch {
	/** Each round leaves out everything that has no place. One more can follow from that. */
	private const MAX_ROUNDS = 5;

	/** What the evaluation says about an answer of another type than the question has now. */
	private const MISFITS = array( 'malformed_input', 'multiple_answers' );

	public function __construct( private QuoteService $quotes ) {}

	/**
	 * @param string $selection JSON, from the order.
	 */
	public function find( string $selection ): Submission {
		$submission = Submission::from_json( $selection );

		if ( null !== $submission->variation_id() && ! $this->quotes->has_page( $submission->host_id(), $submission->variation_id() ) ) {
			$submission = $submission->without_variation();
		}

		for ( $round = 0; $round < self::MAX_ROUNDS; $round++ ) {
			$offer = $this->quotes->again( $submission->json(), null );

			// Under the revisions that are in force.
			$submission = null === $offer->plan ? $submission : Submission::from_json( $offer->plan->selection->canonical_json() );
			$paths      = array();

			foreach ( $offer->issues as $issue ) {
				if ( 'unknown_node' === $issue->error->value ) {
					$paths[] = $submission->path_at( $issue->path );
				} elseif ( in_array( $issue->error->value, self::MISFITS, true ) ) {
					$paths[] = array( 'answer', $issue->path );
				}
			}

			if ( array() === $paths ) {
				break;
			}

			foreach ( $paths as list( $what, $path ) ) {
				$submission = match ( $what ) {
					'choice'  => $submission->without_choices( $path ),
					'binding' => $submission->with_attributes_of( array_values( array_diff( array_keys( $submission->attributes_of_answers() ), array( $path ) ) ) ),
					default   => $submission->without_answer( $path ),
				};
			}
		}

		return $submission;
	}
}
