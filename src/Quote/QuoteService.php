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
use Casoware\CustomChoices\Engine\Definition\LinkMode;
use Casoware\CustomChoices\Engine\Definition\ProductNode;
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
use Throwable;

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

		return Offer::of( $this->plan( self::unanswered( array( $product_id, $variation_id ), $definitions, $attributes ), $definitions, null ) );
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
		$independent = array_column( array_filter( $plan->lines ?? array(), static fn( Line $line ): bool => $line->independent ), 'path' );

		if ( null === $plan || array() === $independent ) {
			return $offer;
		}

		$selection = self::without( $plan->selection, $independent );

		try {
			$linked = $this->plan( $selection, $this->definitions( $selection ), $group_id );
		} catch ( UnclearHost $refusal ) {
			return self::refuse( $refusal );
		}

		return $linked->is_valid() && $linked->record()['amounts'] === $plan->record()['amounts'] ? Offer::of( $linked ) : $offer;
	}

	/**
	 * {@inheritDoc}
	 *
	 * It evaluates each host without any answer.
	 */
	public function need_configuration( array $hosts ): array {
		try {
			$definitions = $this->targets->for_hosts( $hosts );
			$reachable   = array();

			foreach ( $definitions as $key => $found ) {
				if ( is_array( $found ) && array() !== $found ) {
					array_push( $reachable, ...ProductResolver::reachable( $found, self::unanswered( $hosts[ $key ], $found ) ) );
				}
			}

			$view = array() === $reachable ? null : $this->catalog->build( array_values( array_unique( $reachable ) ) );
		} catch ( Throwable $error ) {
			// One product that cannot be read is no reason to refuse the others.
			return 1 === count( $hosts ) ? array_map( static fn(): Throwable => $error, $hosts ) : array_map( fn( array $host ): bool|Throwable => $this->need_configuration( array( $host ) )[0], $hosts );
		}

		$answers = array();

		foreach ( $definitions as $key => $found ) {
			try {
				$answers[ $key ] = $found instanceof UnclearHost ? $found : null !== $view && array() !== $found && $this->needs_answers( $hosts[ $key ], $found, $view );
			} catch ( Throwable $error ) {
				$answers[ $key ] = $error;
			}
		}

		return $answers;
	}

	/**
	 * With attributes that the shopper has yet to choose, one combination that asks for something is enough.
	 *
	 * @param array{int, int|null}       $host        Product and variation.
	 * @param non-empty-list<Definition> $definitions
	 */
	private function needs_answers( array $host, array $definitions, ShopView $view ): bool {
		$empty      = self::unanswered( $host, $definitions );
		$known      = array_filter( $view->catalog->product( $empty->concrete_host_id() )->attributes ?? array(), is_string( ... ) );
		$candidates = array( $known );
		$has_rules  = array() !== array_merge( ...array_map( static fn( Definition $definition ): array => $definition->rules, $definitions ) );

		for ( $attempt = 0; array() !== $candidates; $attempt++ ) {
			$attributes = array_pop( $candidates );
			$plan       = $this->evaluate( $definitions, self::unanswered( $host, $definitions, $attributes ), $view );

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

	/**
	 * One piece of a host for which nothing was chosen.
	 *
	 * @param array{int, int|null}  $host        Product and variation.
	 * @param list<Definition>      $definitions
	 * @param array<string, string> $attributes  By axis.
	 */
	private static function unanswered( array $host, array $definitions, array $attributes = array() ): Selection {
		return Selection::of( $host[0], $host[1], $attributes, 1, self::revisions( $definitions ), array(), array(), array() );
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
		$view     = $this->catalog->build( ProductResolver::reachable( $definitions, $selection ), CartRows::units_beside( $contents, $group_id ) );

		return $this->evaluate( $definitions, $selection, new ShopView( $view->catalog->with_unfinished( $this->unfinished( $definitions ) ), $view->prices ) );
	}

	/**
	 * Products that the definitions offer as items of their own, although a shopper has to configure them first.
	 *
	 * @param list<Definition> $definitions
	 * @return list<int>
	 */
	private function unfinished( array $definitions ): array {
		$alone = array();

		foreach ( $definitions as $definition ) {
			foreach ( $definition->all_nodes() as $node ) {
				foreach ( $node instanceof ProductNode && LinkMode::Linked !== $node->link ? $node->products : array() as $product ) {
					$alone[ $product->concrete_id() ] = array( $product->product_id, $product->variation_id );
				}
			}
		}

		return array() === $alone ? array() : array_keys( array_filter( $this->need_configuration( $alone ), static fn( bool|Throwable $answer ): bool => false !== $answer ) );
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
