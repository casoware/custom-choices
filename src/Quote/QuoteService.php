<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

use Casoware\CustomChoices\Catalog\ProductResolver;
use Casoware\CustomChoices\Catalog\ShopView;
use Casoware\CustomChoices\Catalog\SnapshotBuilder;
use Casoware\CustomChoices\Catalog\Targets;
use Casoware\CustomChoices\Catalog\UnclearHost;
use Casoware\CustomChoices\Clock;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Evaluator;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Plan;
use Casoware\CustomChoices\Engine\Plan\Line;
use Casoware\CustomChoices\Engine\Selection;
use Casoware\CustomChoices\Engine\Selection\Choice;
use Casoware\CustomChoices\Policy\HostRules;
use stdClass;

/**
 * The one way from a selection to a plan, for the customer and the cart of this request.
 *
 * It changes nothing. Every call reads the products, prices and balances again.
 */
final readonly class QuoteService implements HostRules {
	/** Combinations of open attributes that are tried before a host counts as one to configure. */
	private const MAX_ATTEMPTS = 100;

	public function __construct(
		private Targets $targets,
		private SnapshotBuilder $catalog,
		private Evaluator $evaluator,
	) {}

	/**
	 * What a submitted selection buys now.
	 *
	 * @param string|stdClass $selection As JSON, or decoded with objects as stdClass.
	 * @param string|null     $group_id  The group in the cart that the selection would replace; its rows then do not
	 *                                   count as demand.
	 */
	public function quote( string|stdClass $selection, ?string $group_id = null ): Offer {
		try {
			$read = is_string( $selection ) ? Selection::from_json( $selection ) : Selection::from_data( $selection );
		} catch ( InvalidInput $error ) {
			return Offer::unreadable( $error );
		}

		try {
			return Offer::of( $this->plan( $read, $this->definitions( $read ), $group_id ) );
		} catch ( UnclearHost $refusal ) {
			return self::refuse( $refusal );
		}
	}

	/**
	 * What the form of a product shows before the shopper made any choice. The issues say what is still open.
	 *
	 * @param int|null              $variation_id Null while none is chosen.
	 * @param array<string, string> $attributes   Of the host, by axis.
	 * @param string|null           $locale       Such as `de_DE`; null for the language of the request.
	 */
	public function form( int $product_id, ?int $variation_id = null, array $attributes = array(), ?string $locale = null ): Offer {
		try {
			$definitions = self::translated( $this->targets->for_host( $product_id, $variation_id ), $locale );
		} catch ( UnclearHost $refusal ) {
			return self::refuse( $refusal );
		}

		$selection = Selection::of( $product_id, $variation_id, $attributes, 1, self::revisions( $definitions ), array(), array(), array() );

		return Offer::of( $this->plan( $selection, $definitions, null ) );
	}

	/**
	 * Where the choices of a product are asked: `form` for its add form, `manual` for a place that the merchant
	 * chose, null when it has none.
	 *
	 * @param list<int> $variation_ids Of the product. One with choices is enough.
	 */
	public function placement( int $product_id, array $variation_ids = array() ): ?string {
		$definitions = $this->targets->around( $product_id, $variation_ids );

		return array() === $definitions ? null : ( in_array( 'manual', array_column( $definitions, 'placement' ), true ) ? 'manual' : 'form' );
	}

	/**
	 * The variation that some attributes mean, for a form that sends no ID.
	 *
	 * @param array<string, string> $attributes By axis.
	 */
	public function variation( int $product_id, array $attributes ): ?int {
		return ProductResolver::variation( $this->catalog->build( array( $product_id ) )->catalog, $product_id, $attributes );
	}

	/**
	 * What a selection that is stored in the cart buys now, under the revisions that are in force now.
	 *
	 * @param int|null    $quantity Another number of hosts.
	 * @param string|null $without  Path of a choice to leave out.
	 */
	public function again( string $stored, string $group_id, ?int $quantity = null, ?string $without = null ): Offer {
		try {
			$read        = Selection::from_json( $stored );
			$definitions = $this->definitions( $read );
		} catch ( InvalidInput $error ) {
			return Offer::unreadable( $error );
		} catch ( UnclearHost $refusal ) {
			return self::refuse( $refusal );
		}

		$read = $read->with_revisions( self::revisions( $definitions ) );
		$read = null === $quantity ? $read : $read->with_quantity( $quantity );
		$read = null === $without ? $read : self::without( $read, array( $without ) );

		return Offer::of( $this->plan( $read, $definitions, $group_id ) );
	}

	/**
	 * The part of an offer that stays together in the cart: the same without the choices that become ordinary rows
	 * beside the group. When the group would be another one without them, such as with a required choice, the offer
	 * stays whole.
	 */
	public function linked_part( Offer $offer, ?string $group_id = null ): Offer {
		$plan        = $offer->plan;
		$independent = array_column( array_filter( $plan->lines ?? array(), static fn( Line $line ): bool => $line->independent ), 'amount', 'path' );

		if ( null === $plan || array() === $independent ) {
			return $offer;
		}

		$selection = self::without( $plan->selection, array_map( strval( ... ), array_keys( $independent ) ) );

		try {
			$linked = $this->plan( $selection, $this->definitions( $selection ), $group_id );
		} catch ( UnclearHost $refusal ) {
			return self::refuse( $refusal );
		}

		$amounts = array_diff_key( $plan->record()['amounts'], $independent );

		return $linked->is_valid() && $linked->record()['amounts'] === $amounts ? Offer::of( $linked ) : $offer;
	}

	/**
	 * {@inheritDoc}
	 *
	 * It evaluates the host without any answer. With attributes that the shopper has yet to choose, one combination
	 * that asks for something is enough.
	 *
	 * @throws UnclearHost When it cannot be said what the shopper has to choose. The product may not be bought then.
	 */
	public function needs_configuration( int $product_id, ?int $variation_id ): bool {
		$definitions = $this->targets->for_host( $product_id, $variation_id );

		if ( array() === $definitions ) {
			return false;
		}

		$empty      = Selection::of( $product_id, $variation_id, array(), 1, self::revisions( $definitions ), array(), array(), array() );
		$view       = $this->catalog->build( ProductResolver::reachable( $definitions, $empty ) );
		$known      = array_filter( $view->catalog->product( $variation_id ?? $product_id )->attributes ?? array(), is_string( ... ) );
		$candidates = array( $known );
		$has_rules  = array() !== array_merge( ...array_map( static fn( Definition $definition ): array => $definition->rules, $definitions ) );

		for ( $attempt = 0; array() !== $candidates; $attempt++ ) {
			$attributes = array_pop( $candidates );
			$plan       = $this->evaluate( $definitions, Selection::of( $product_id, $variation_id, $attributes, 1, $empty->revisions, array(), array(), array() ), $view );

			if ( $attempt >= self::MAX_ATTEMPTS || self::asks_for_something( $plan ) ) {
				return true;
			}

			// Without rules it makes no difference what the shopper chooses.
			foreach ( $has_rules ? $plan->issues : array() as $issue ) {
				if ( IssueCode::MissingAttribute === $issue->error && null !== $issue->attribute ) {
					foreach ( $issue->allowed ?? array() as $value ) {
						$candidates[] = array( $issue->attribute => (string) $value ) + $attributes;
					}

					break;
				}
			}
		}

		return false;
	}

	private static function asks_for_something( Plan $plan ): bool {
		foreach ( $plan->controls as $control ) {
			if ( $control->visible && $control->required ) {
				return true;
			}
		}

		// Of the host itself, WooCommerce judges.
		return array() !== array_filter( $plan->issues, static fn( Issue $issue ): bool => 'host' !== $issue->path );
	}

	private static function refuse( UnclearHost $refusal ): Offer {
		wc_get_logger()->critical( $refusal->getMessage(), array( 'source' => 'casoware-custom-choices' ) );

		return Offer::refused( $refusal );
	}

	/**
	 * @return list<Definition>
	 * @throws UnclearHost When it cannot be said which ones apply.
	 */
	private function definitions( Selection $selection ): array {
		return self::translated( $this->targets->for_host( $selection->host_id, $selection->variation_id ), null );
	}

	/**
	 * @param list<Definition> $definitions
	 * @return list<Definition>
	 */
	private static function translated( array $definitions, ?string $locale ): array {
		$locale ??= determine_locale();

		return array_map( static fn( Definition $definition ): Definition => $definition->in_locale( $locale ), $definitions );
	}

	/**
	 * @param list<Definition> $definitions
	 */
	private function plan( Selection $selection, array $definitions, ?string $group_id ): Plan {
		$contents = null === WC()->cart ? array() : WC()->cart->get_cart();

		return $this->evaluate( $definitions, $selection, $this->catalog->build( ProductResolver::reachable( $definitions, $selection ), CartRows::units_beside( $contents, $group_id ) ) );
	}

	/**
	 * @param list<Definition> $definitions
	 */
	private function evaluate( array $definitions, Selection $selection, ShopView $view ): Plan {
		return $this->evaluator->evaluate( $definitions, $selection, $view->catalog, $view->prices, Clock::now()->setTimezone( wp_timezone() ) );
	}

	/**
	 * @param list<Definition> $definitions
	 */
	private static function revisions( array $definitions ): string {
		return implode( '+', array_map( static fn( Definition $definition ): string => $definition->key(), $definitions ) );
	}

	/**
	 * @param list<string> $paths Of choices.
	 */
	private static function without( Selection $selection, array $paths ): Selection {
		$choices = array_values( array_filter( $selection->choices, static fn( Choice $choice ): bool => ! in_array( $choice->path, $paths, true ) ) );

		return Selection::of( $selection->host_id, $selection->variation_id, $selection->attributes, $selection->quantity, $selection->revisions, $selection->answers, $selection->binding_attributes, $choices );
	}
}
