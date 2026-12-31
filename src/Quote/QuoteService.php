<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

use Casoware\CustomChoices\Catalog\OtherOwners;
use Casoware\CustomChoices\Catalog\OwnerConflicts;
use Casoware\CustomChoices\Catalog\ProductResolver;
use Casoware\CustomChoices\Catalog\RequiredChoices;
use Casoware\CustomChoices\Catalog\Shopper;
use Casoware\CustomChoices\Catalog\ShopView;
use Casoware\CustomChoices\Catalog\SnapshotBuilder;
use Casoware\CustomChoices\Catalog\Targets;
use Casoware\CustomChoices\Catalog\UnclearHost;
use Casoware\CustomChoices\Catalog\VariationPrices;
use Casoware\CustomChoices\Clock;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Definition\LinkMode;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\ProductNode;
use Casoware\CustomChoices\Engine\Evaluator;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Engine\Plan;
use Casoware\CustomChoices\Engine\Plan\Line;
use Casoware\CustomChoices\Engine\RequiredParts;
use Casoware\CustomChoices\Engine\Selection;
use Casoware\CustomChoices\Engine\Selection\Choice;
use Casoware\CustomChoices\Engine\Validation\DefinitionReader;
use Casoware\CustomChoices\Engine\Validation\Publication;
use Casoware\CustomChoices\Engine\Validation\SelectionReader;
use Casoware\CustomChoices\ErrorText;
use Casoware\CustomChoices\Policy\HostPage;
use Casoware\CustomChoices\Policy\HostRules;
use Casoware\CustomChoices\Settings;
use stdClass;
use Throwable;

/**
 * The one way from a selection to a plan, for the customer and the cart of this request.
 *
 * It changes nothing. Every call reads the products, prices and balances again. Which definitions apply is read again
 * for everything that is sold, and known from before for what a page only shows: see Targets::shown().
 */
final readonly class QuoteService implements HostRules, RequiredChoices {
	/** Combinations of open attributes, and numbers of units, that are tried before a host counts as one to configure. */
	private const MAX_ATTEMPTS = 100;

	private CartOwners $cart_owners;

	public function __construct(
		private Targets $targets,
		private SnapshotBuilder $catalog,
		private Evaluator $evaluator,
		private OtherOwners $owners,
		private OwnerConflicts $conflicts,
	) {
		$this->cart_owners = new CartOwners( $owners );
	}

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

		// Whoever cannot open the page learns why, but not from the definitions: even that there are some is not told.
		if ( ! $this->has_page( $read->host_id, $read->variation_id ) ) {
			return Offer::closed( $this->plan( self::unanswered( array( $read->host_id, $read->variation_id ), array(), $read->attributes ), array(), null )->issues );
		}

		try {
			$definitions = $this->definitions( $read );

			if ( null === $group_id && array() !== $definitions && ! $this->accepts_new() ) {
				return Offer::closed( array() );
			}

			return Offer::of( $this->plan( $read, $definitions, $group_id ) );
		} catch ( UnclearHost $refusal ) {
			return self::refuse( $refusal );
		}
	}

	/** Whether products can be configured. While that is paused, only what is in a cart already goes on. */
	public function accepts_new(): bool {
		return ! Settings::load()->is_paused;
	}

	/** Whether the shopper can open the page of a product. The choices of any other one are not told. */
	public function has_page( int $product_id, ?int $variation_id ): bool {
		return HostPage::is_open( $product_id, $variation_id );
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
			$definitions = self::translated( $this->undisputed( $this->targets->shown( array( array( $product_id, $variation_id ) ) )[0], $product_id ), $locale );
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
	 * Whether nobody can buy a product because the choices with its parts are taken off, see Targets. A variable one
	 * is closed as a whole when that is so for each of its variations.
	 *
	 * @param list<int> $variation_ids Of the product.
	 */
	public function is_on_hold( int $product_id, array $variation_ids = array() ): bool {
		$found = array_map( static fn( array|UnclearHost $answer ): bool => $answer instanceof UnclearHost && $answer->is_on_hold(), $this->targets->shown( array_map( static fn( ?int $id ): array => array( $product_id, $id ), array( null, ...$variation_ids ) ) ) );

		return $found[0] || ( array() !== $variation_ids && ! in_array( false, array_slice( $found, 1 ), true ) );
	}

	/**
	 * Look at many products at once, before placement() is asked for each.
	 *
	 * @param array<int, list<int>> $variation_ids By product.
	 */
	public function prepare_placements( array $variation_ids ): void {
		$hosts = array();

		foreach ( $variation_ids as $product_id => $ids ) {
			array_push( $hosts, ...array_map( static fn( ?int $id ): array => array( $product_id, $id ), array( null, ...$ids ) ) );
		}

		$this->targets->shown( $hosts );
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
	 * What a selection that is stored in the cart or in an order buys now, under the revisions that are in force now.
	 *
	 * @param string|null $group_id The group in the cart. Null for a selection that is not there.
	 * @param int|null    $quantity Another number of hosts.
	 * @param string|null $without  Path of a choice to leave out.
	 */
	public function again( string $stored, ?string $group_id, ?int $quantity = null, ?string $without = null ): Offer {
		try {
			$read        = Selection::from_json( $stored );
			$definitions = $this->definitions( $read, $group_id );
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
	 * The same as again() for several groups of the cart, all about one moment. It reads the store now, with as many
	 * statements as for one group.
	 *
	 * @param array<string, string> $stored Selection by group.
	 * @return array<string, Offer> By group.
	 */
	public function again_all( array $stored ): array {
		$offers = array();
		$reads  = array();
		$builds = array();

		foreach ( $stored as $group_id => $selection ) {
			try {
				$reads[ $group_id ] = Selection::from_json( $selection );
			} catch ( InvalidInput $error ) {
				$offers[ $group_id ] = Offer::unreadable( $error );
			}
		}

		$found = $this->targets->shown( array_map( static fn( Selection $read ): array => array( $read->host_id, $read->variation_id ), $reads ), true );

		foreach ( $reads as $group_id => $read ) {
			try {
				$definitions         = self::translated( $this->undisputed( $found[ $group_id ], $read->host_id, (string) $group_id ), null );
				$builds[ $group_id ] = array( $read->with_revisions( self::revisions( $definitions ) ), $definitions, (string) $group_id );
			} catch ( UnclearHost $refusal ) {
				$offers[ $group_id ] = self::refuse( $refusal );
			}
		}

		return $offers + array_map( Offer::of( ... ), $this->plans( $builds ) );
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
	 * It evaluates each host without any answer, unless a look at the definitions is enough.
	 *
	 * @param bool $is_shown Whether the answer is only for a page that is shown, see Targets::shown().
	 */
	public function need_configuration( array $hosts, array $units = array(), bool $is_shown = false ): array {
		return $this->ask( $hosts, $units, null, false, $is_shown );
	}

	/** {@inheritDoc} */
	public function ask_as_parts( array $hosts, ?Definition $upcoming = null, bool $is_owner_known = false ): array {
		return $this->ask( $hosts, null, $upcoming, $is_owner_known );
	}

	/**
	 * @template K of array-key
	 * @param array<K, array{int, int|null}> $hosts Product and variation.
	 * @param array<K, int|float>|null       $units By the same key; one piece where it is missing. Null for any number.
	 * @return array<K, bool|Throwable> By the same key.
	 */
	private function ask( array $hosts, ?array $units, ?Definition $upcoming, bool $is_owner_known, bool $is_shown = false ): array {
		try {
			$definitions = $is_shown ? $this->targets->shown( $hosts ) : $this->targets->for_hosts( $hosts, $upcoming );
			$definitions = null === $upcoming && ! $is_owner_known ? $this->with_one_owner( $hosts, $definitions ) : $definitions;
			$reachable   = array();

			foreach ( $definitions as $key => $found ) {
				if ( is_array( $found ) && array() !== $found && ! self::always_asks( $found ) ) {
					array_push( $reachable, ...ProductResolver::reachable( $found, self::unanswered( $hosts[ $key ], $found ) ) );
				}
			}

			$view = array() === $reachable ? null : $this->catalog->build( array_values( array_unique( $reachable ) ) );
		} catch ( Throwable $error ) {
			// One product that cannot be read is no reason to refuse the others.
			$answers = array_map( static fn(): Throwable => $error, $hosts );

			foreach ( count( $hosts ) > 1 ? $hosts : array() as $key => $host ) {
				$answers[ $key ] = $this->ask( array( $host ), null === $units ? null : array( $units[ $key ] ?? 1 ), $upcoming, $is_owner_known, $is_shown )[0];
			}

			return $answers;
		}

		$answers = array();

		foreach ( $definitions as $key => $found ) {
			try {
				$answers[ $key ] = $found instanceof UnclearHost ? $found : self::always_asks( $found ) || ( null !== $view && array() !== $found && $this->needs_answers( $hosts[ $key ], $found, $view, null === $units ? HostUnits::cases( $found ) : array( HostUnits::of( $units[ $key ] ?? 1 ) ) ) );
			} catch ( Throwable $error ) {
				$answers[ $key ] = $error;
			}
		}

		return $answers;
	}

	/** {@inheritDoc} */
	public function lack_parts( array $hosts ): array {
		try {
			return array_map( static fn( array|UnclearHost $found ): bool|UnclearHost => is_array( $found ) ? RequiredParts::are_in( $found ) : $found, $this->targets->for_hosts( $hosts ) );
		} catch ( Throwable $error ) {
			return array_map( static fn(): Throwable => $error, $hosts );
		}
	}

	/**
	 * What products cost with everything that the shopper has to choose, for the price that a page shows. All of them
	 * are looked up together. Stock and cart do not count, because the page can come from a cache. It never fails, because
	 * every list asks.
	 *
	 * @template K of array-key
	 * @param array<K, array{int, int|null}> $hosts  Product and variation.
	 * @param array<array{int, int|null}>    $others What the page will ask about next, without a price: see decisive().
	 * @return array<K, PriceRange|null> By the same key. Null for a product whose own price is what the shopper pays at least,
	 *                              and when nobody can say what has to be chosen.
	 */
	public function price_ranges( array $hosts, array $others = array() ): array {
		$found = array_map( static fn(): null => null, $hosts );

		try {
			$prices  = VariationPrices::read( array_column( array_filter( $hosts, static fn( array $host ): bool => null === $host[1] ), 0 ) );
			$prices  = array_map( static fn( array $host ): ?VariationPrices => null === $host[1] ? $prices[ $host[0] ] ?? null : null, $hosts );
			$needed  = array();
			$nothing = array();
			$known   = array();

			foreach ( $this->decisive( $hosts, $prices, $others ) as $key => $definitions ) {
				$found[ $key ] = is_array( $definitions ) ? PriceRange::unknown() : $definitions;

				if ( is_array( $definitions ) ) {
					$ends            = null === $prices[ $key ] ? array() : array( $prices[ $key ]->cheapest, $prices[ $key ]->dearest );
					$known[ $key ]   = $definitions;
					$needed[ $key ]  = array( ...ProductResolver::reachable( $definitions, self::unanswered( $hosts[ $key ], $definitions ) ), ...$ends );
					$nothing[ $key ] = array();
				}
			}

			$views = array() === $needed ? array() : $this->catalog->build_all( $needed, $nothing );
		} catch ( Throwable $error ) {
			self::log_price( 'The prices with the required choices', $error );
			return $found;
		}

		foreach ( $views as $key => $view ) {
			try {
				$cost          = new RequiredCost( $this->evaluator, $known[ $key ], new ShopView( $view->catalog->without_stock(), $view->prices ) );
				$found[ $key ] = null === $prices[ $key ] ? $cost->of( ...$hosts[ $key ] ) : $cost->of_variations( $hosts[ $key ][0], $prices[ $key ] );
			} catch ( Throwable $error ) {
				self::log_price( "The price of product {$hosts[ $key ][0]} with its required choices", $error );
			}
		}

		return $found;
	}

	private static function log_price( string $what, Throwable $error ): void {
		wc_get_logger()->error( "$what could not be calculated for a page: " . ErrorText::of( $error ), array( 'source' => 'casoware-custom-choices' ) );
	}

	/**
	 * The definitions of the hosts with a required choice that can cost something.
	 *
	 * @template K of array-key
	 * @param array<K, array{int, int|null}>  $hosts
	 * @param array<K, VariationPrices|null>  $prices By the same key, for a variable product.
	 * @param array<array{int, int|null}>     $others Hosts that the buttons of the same page ask about.
	 * @return array<K, non-empty-list<Definition>|PriceRange|null> By the same key. A price that is not known when the
	 *                                                              variations of a product do not have the same definitions.
	 */
	private function decisive( array $hosts, array $prices, array $others ): array {
		$sold = array();

		foreach ( $hosts as $key => list( $product_id, $variation_id ) ) {
			foreach ( null === $prices[ $key ] ? array( $variation_id ) : $prices[ $key ]->ids() as $id ) {
				$sold[ "$key $id" ] = array( $product_id, $id );
			}
		}

		$sets    = array();
		$matters = array();

		// The buttons of the same page ask about a variable product and not about its variations, and about variations that
		// are in the list themselves. Looked up together, it is one statement for all.
		$shown = $this->targets->shown( array( ...$sold, ...array_values( $hosts ), ...array_values( $others ) ) );

		foreach ( array_keys( $sold ) as $name ) {
			$definitions = $shown[ $name ] instanceof UnclearHost ? array() : $shown[ $name ];
			$revisions   = self::revisions( $definitions );

			$sets[ strtok( $name, ' ' ) ][ $revisions ] = $definitions;
			$matters[ $revisions ]                    ??= RequiredCost::matters( $definitions );
		}

		return array_map(
			static fn( int|string $key ): array|PriceRange|null => match ( true ) {
				array() === array_filter( array_intersect_key( $matters, $sets[ $key ] ) ) => null,
				1 === count( $sets[ $key ] )                                             => reset( $sets[ $key ] ),
				default                                                                    => PriceRange::unknown(),
			},
			array_combine( array_keys( $hosts ), array_keys( $hosts ) )
		);
	}

	/**
	 * What a draft would do on a product together with the other definitions there, as a visitor sees it who has nothing
	 * in the cart. For staff only.
	 *
	 * A product that the draft is not meant for shows it all the same; `staff.reaches` then says so.
	 *
	 * @param Definition            $draft      From Definitions::upcoming().
	 * @param array<string, string> $attributes Of the host, by axis.
	 * @param string|null           $chosen     JSON with `answers`, `choices` and `bindingAttributes` of a selection.
	 *                                          Null for what the draft preselects.
	 * @param string                $role       Whose prices count; empty for a guest.
	 * @return array<string, mixed>
	 * @throws InvalidInput When the parts of the draft cannot be told apart or refer to something that is not there.
	 */
	public function preview( Definition $draft, int $product_id, ?int $variation_id, array $attributes, int $quantity, ?string $chosen, string $role ): array {
		self::refuse_broken( ( new Publication() )->check( $draft ) );

		return Shopper::with_role(
			$role,
			function () use ( $draft, $product_id, $variation_id, $attributes, $quantity, $chosen ): array {
				$host    = array( $product_id, $variation_id );
				$found   = $this->targets->for_hosts( array( $host ), $draft )[0];
				$reaches = is_array( $found ) && in_array( $draft, $found, true );

				if ( is_array( $found ) && ! $reaches ) {
					$found = $this->targets->for_hosts( array( $host ), self::aimed_at( $draft, $product_id ) )[0];
				}

				if ( $found instanceof UnclearHost ) {
					return ( new PreviewView( Offer::refused( $found ), array(), null, $reaches ) )->to_array();
				}

				self::refuse_broken( Publication::collisions( ...$found ) );

				// As the pages of the shop, whatever language the author works in.
				$definitions = self::translated( $found, get_locale() );

				try {
					$selection = null === $chosen ? null : Selection::from_data( self::submitted( $chosen, $host, $definitions, $attributes, $quantity ) );
				} catch ( InvalidInput $error ) {
					return ( new PreviewView( Offer::unreadable( $error ), $definitions, null, $reaches ) )->to_array();
				}

				$empty = self::unanswered( $host, $definitions, $attributes )->with_quantity( $quantity );
				$view  = $this->catalog->build( ProductResolver::reachable( $definitions, $selection ?? $empty ) );
				$plan  = null === $selection ? $this->preselected( $definitions, $empty, $view ) : $this->evaluate( $definitions, $selection, $view );

				return ( new PreviewView( Offer::of( $plan ), $definitions, $view, $reaches ) )->to_array();
			}
		);
	}

	/**
	 * Only what makes an evaluation impossible. Whatever else is unfinished can be looked at.
	 *
	 * @param list<Issue> $issues
	 */
	private static function refuse_broken( array $issues ): void {
		InvalidInput::throw_if( array_values( array_filter( $issues, static fn( Issue $issue ): bool => in_array( $issue->error, array( IssueCode::IdCollision, IssueCode::InvalidReference, IssueCode::Cycle ), true ) && ! str_starts_with( $issue->path, 'example' ) ) ) );
	}

	/** The same definition, meant for this product only. */
	private static function aimed_at( Definition $draft, int $product_id ): Definition {
		$document          = Json::decode( $draft->canonical_json(), null, DefinitionReader::MAX_DEPTH );
		$document->targets = (object) array(
			'include' => array( (object) array( 'productId' => $product_id ) ),
			'exclude' => array(),
		);

		return Definition::from_data( $document );
	}

	/**
	 * The choices of a client, for a host that the request names.
	 *
	 * @param array{int, int|null}  $host
	 * @param list<Definition>      $definitions
	 * @param array<string, string> $attributes
	 */
	private static function submitted( string $json, array $host, array $definitions, array $attributes, int $quantity ): stdClass {
		$chosen    = Json::decode( $json, SelectionReader::MAX_BYTES, SelectionReader::MAX_DEPTH );
		$selection = Json::decode( self::unanswered( $host, $definitions, $attributes )->with_quantity( $quantity )->canonical_json(), null, SelectionReader::MAX_DEPTH );

		if ( ! $chosen instanceof stdClass ) {
			InvalidInput::refuse( IssueCode::MalformedInput );
		}

		foreach ( array( 'answers', 'choices', 'bindingAttributes' ) as $part ) {
			if ( isset( $chosen->{$part} ) ) {
				$selection->{$part} = $chosen->{$part};
			}
		}

		return $selection;
	}

	/**
	 * What the merchant preselected, also in the questions that a default shows. An answer that a rule does not allow is
	 * left out, as the form does it.
	 *
	 * @param list<Definition> $definitions
	 */
	private function preselected( array $definitions, Selection $empty, ShopView $view ): Plan {
		$plan = $this->evaluate( $definitions, $empty, $view );
		$seen = array();

		do {
			$new    = array_filter( $plan->form(), static fn( array $control ): bool => $control['visible'] && ! isset( $seen[ $control['path'] ] ) );
			$seen  += array_column( $new, 'path', 'path' );
			$filled = $this->with_defaults( $definitions, $plan, $new, $view );
			$plan   = $filled ?? $plan;
		} while ( null !== $filled );

		return $plan;
	}

	/**
	 * @param list<Definition>                $definitions
	 * @param array<int, array<string, mixed>> $controls    Of the form.
	 * @return Plan|null Null when nothing is preselected in them.
	 */
	private function with_defaults( array $definitions, Plan $plan, array $controls, ShopView $view ): ?Plan {
		do {
			$selection = Preselection::add( Json::decode( $plan->selection->canonical_json(), null, SelectionReader::MAX_DEPTH ), array_values( $controls ) );

			if ( null === $selection ) {
				return null;
			}

			$filled   = $this->evaluate( $definitions, Selection::from_data( $selection ), $view );
			$denied   = array_column( array_filter( $filled->issues, static fn( Issue $issue ): bool => in_array( $issue->error, array( IssueCode::InactiveAnswer, IssueCode::HiddenOption ), true ) ), 'path', 'path' );
			$possible = array_filter( $controls, static fn( array $control ): bool => ! isset( $denied[ $control['path'] ] ) );
			$is_same  = count( $possible ) === count( $controls );
			$controls = $possible;
		} while ( ! $is_same );

		// Not in place of one that is there already.
		return array() === $denied ? $filled : null;
	}

	/**
	 * Whether something is required that no rule can take away. No product has to be read to know it.
	 *
	 * @param list<Definition> $definitions
	 */
	private static function always_asks( array $definitions ): bool {
		foreach ( $definitions as $definition ) {
			if ( array() === $definition->rules && array() !== array_filter( $definition->nodes, static fn( Node $node ): bool => $node->visible && $node->required ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * With attributes that the shopper has yet to choose, one combination that asks for something is enough.
	 *
	 * @param array{int, int|null}       $host        Product and variation.
	 * @param non-empty-list<Definition> $definitions
	 * @param list<int>                  $units       Numbers of units to try. One that asks for something is enough.
	 */
	private function needs_answers( array $host, array $definitions, ShopView $view, array $units ): bool {
		$empty     = self::unanswered( $host, $definitions );
		$known     = array_filter( $view->catalog->product( $empty->concrete_host_id() )->attributes ?? array(), is_string( ... ) );
		$has_rules = array() !== array_merge( ...array_map( static fn( Definition $definition ): array => $definition->rules, $definitions ) );

		if ( count( $units ) > self::MAX_ATTEMPTS ) {
			return true;
		}

		foreach ( $units as $quantity ) {
			$candidates = array( $known );

			for ( $attempt = 0; array() !== $candidates; $attempt++ ) {
				$attributes = array_pop( $candidates );
				$plan       = $this->evaluate( $definitions, self::unanswered( $host, $definitions, $attributes )->with_quantity( $quantity ), $view );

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
		// OwnerConflicts writes that down once, and not for every page with the cart. Whoever paused a definition knows it.
		if ( ! $refusal->is_owned() && ! $refusal->is_on_hold() ) {
			wc_get_logger()->critical( $refusal->getMessage(), array( 'source' => 'casoware-custom-choices' ) );
		}

		return Offer::refused( $refusal );
	}

	/**
	 * @param string|null $group_id The group in the cart that is evaluated again.
	 * @return list<Definition>
	 * @throws UnclearHost When the host may not be sold.
	 */
	private function definitions( Selection $selection, ?string $group_id = null ): array {
		return self::translated( $this->undisputed( $this->targets->for_host( $selection->host_id, $selection->variation_id ), $selection->host_id, $group_id ), null );
	}

	/**
	 * @param list<Definition>|UnclearHost $found What applies to the product.
	 * @return list<Definition> None when the product has no choices, whoever else charges for it.
	 * @throws UnclearHost When it cannot be said which ones apply, or when another plugin charges for options as well.
	 */
	private function undisputed( array|UnclearHost $found, int $product_id, ?string $group_id = null ): array {
		if ( $found instanceof UnclearHost ) {
			throw $found;
		}

		if ( array() !== $found && ( null === $group_id ? array() !== $this->owners->charging_for( array( $product_id ) ) : $this->cart_owners->charge_for( $product_id, $group_id ) ) ) {
			$this->conflicts->note( array( $product_id ) );
			throw UnclearHost::owned( $product_id ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- For the log; whoever shows it escapes it.
		}

		return $found;
	}

	/**
	 * The definitions of many hosts, without those of products for whose options another plugin charges as well.
	 *
	 * @template K of array-key
	 * @param array<K, array{int, int|null}>             $hosts       Product and variation.
	 * @param array<K, list<Definition>|UnclearHost>     $definitions In force, by the same key.
	 * @return array<K, list<Definition>|UnclearHost>
	 */
	private function with_one_owner( array $hosts, array $definitions ): array {
		$ids   = array_values( array_unique( array_column( array_intersect_key( $hosts, array_filter( $definitions, static fn( array|UnclearHost $found ): bool => is_array( $found ) && array() !== $found ) ), 0 ) ) );
		$owned = array() === $ids ? array() : $this->owners->charging_for( $ids );

		if ( array() === $owned ) {
			return $definitions;
		}

		$this->conflicts->note( $owned );

		foreach ( $definitions as $key => $found ) {
			if ( array() !== $found && in_array( $hosts[ $key ][0], $owned, true ) ) {
				$definitions[ $key ] = $found instanceof UnclearHost ? $found : UnclearHost::owned( $hosts[ $key ][0] );
			}
		}

		return $definitions;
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
		return $this->plans( array( array( $selection, $definitions, $group_id ) ) )[0];
	}

	/**
	 * @template K of array-key
	 * @param array<K, array{Selection, list<Definition>, string|null}> $builds Each with the group in the cart that is evaluated again.
	 * @return array<K, Plan>
	 */
	private function plans( array $builds ): array {
		if ( array() === $builds ) {
			return array();
		}

		$contents = null === WC()->cart ? array() : WC()->cart->get_cart();
		$views    = $this->catalog->build_all(
			array_map( static fn( array $build ): array => ProductResolver::reachable( $build[1], $build[0] ), $builds ),
			array_map( static fn( array $build ): array => CartRows::units_beside( $contents, $build[2] ), $builds )
		);

		// Products that are offered as items of their own, although a shopper has to configure them first.
		$alone      = array_map( static fn( array $build ): array => self::sold_alone( $build[1] ), $builds );
		$all        = array_replace( ...array_values( $alone ) );
		$unfinished = array() === $all ? array() : array_filter( $this->need_configuration( $all ), static fn( bool|Throwable $answer ): bool => false !== $answer );
		$asking     = $this->asking( array_merge( ...array_column( array_values( $builds ), 1 ) ) );
		$plans      = array();

		foreach ( $builds as $key => list( $selection, $definitions ) ) {
			$catalog = $views[ $key ]->catalog->with_unfinished( array_keys( array_intersect_key( $alone[ $key ], $unfinished ) ), $asking );

			// Whoever may edit the product can try it before it is published.
			if ( false === $catalog->product( $selection->host_id )?->published && $this->has_page( $selection->host_id, null ) ) {
				$catalog = $catalog->with_published( array( $selection->host_id ) );
			}

			$plans[ $key ] = $this->evaluate( $definitions, $selection, new ShopView( $catalog, $views[ $key ]->prices ) );
		}

		return $plans;
	}

	/**
	 * Products that the definitions offer or add, whatever the link, and that have required choices of their own. Inside
	 * another product nobody would ask for those, and what they add would be missing. When nobody can say what applies to
	 * a product, for example because its definition is damaged, it counts as well.
	 *
	 * That another plugin charges for one does not count: as a part it is sold without those options.
	 *
	 * @param list<Definition> $definitions
	 * @return list<int> The IDs of what is sold.
	 */
	private function asking( array $definitions ): array {
		$parts = ProductResolver::parts( $definitions );

		return array() === $parts ? array() : array_keys( array_filter( $this->ask_as_parts( $parts, null, true ), static fn( bool|Throwable $answer ): bool => false !== $answer ) );
	}

	/**
	 * What the definitions offer as items of their own.
	 *
	 * @param list<Definition> $definitions
	 * @return array<int, array{int, int|null}> Product and variation, by the ID of what is sold.
	 */
	private static function sold_alone( array $definitions ): array {
		$alone = array();

		foreach ( $definitions as $definition ) {
			foreach ( $definition->all_nodes() as $node ) {
				foreach ( $node instanceof ProductNode && LinkMode::Linked !== $node->link ? $node->products : array() as $product ) {
					$alone[ $product->concrete_id() ] = array( $product->product_id, $product->variation_id );
				}
			}
		}

		return $alone;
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
