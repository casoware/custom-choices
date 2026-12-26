<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Casoware\CustomChoices\Catalog\FoundProduct;
use Casoware\CustomChoices\Catalog\ProductQuery;
use Casoware\CustomChoices\Catalog\ProductSearch;
use Casoware\CustomChoices\Catalog\Publisher;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\Definitions;
use Casoware\CustomChoices\Storage\DefinitionStatus;
use Casoware\CustomChoices\Storage\Leases;
use Casoware\CustomChoices\Storage\Refused;
use Casoware\CustomChoices\Storage\StorageFailure;

/**
 * The import of dropdowns that products keep in `_product_addons`, from choosing a source to the way back. Screens and
 * commands use this class and nothing else of the module.
 *
 * Reading and planning change nothing. Approving and applying change nothing that a shopper can see. Only activate()
 * and roll_back() do, one product at a time.
 */
final readonly class Importer {
	/** Products that are planned together. */
	private const BATCH = 100;

	private const LEASE_SECONDS = 120;
	private const WAIT_SECONDS  = 10;

	private const MAX_TITLE = 200;

	private StoreReader $store;

	private Planner $planner;

	private Records $records;

	private Switchover $switch;

	private OpenCarts $carts;

	public function __construct(
		private Database $database,
		private Definitions $definitions,
		Publisher $publisher,
		private Leases $leases,
	) {
		$this->store   = new StoreReader( $database );
		$this->planner = new Planner( $database, $definitions );
		$this->records = new Records( $database, $definitions );
		$this->switch  = new Switchover( $database, $definitions, $publisher, $this->records );
		$this->carts   = new OpenCarts( $database );
	}

	public function register(): void {
		add_action( Switchover::SETTLE, array( $this, 'settle' ) );
		add_filter( 'woocommerce_duplicate_product_exclude_meta', array( $this, 'keep_from_copies' ) );
	}

	/** Review the products of this store. */
	public function use_store(): void {
		NotAllowed::check();
		( new WorkingImport( scope: WorkingImport::load()->scope ) )->save();
	}

	/**
	 * Review a product file of WooCommerce. Nothing is stored when any part of it is malformed.
	 *
	 * @throws Unreadable With row and column.
	 */
	public function use_file( string $name, string $text ): void {
		NotAllowed::check();
		self::read_file( $name, $text )->save();
	}

	/**
	 * A product file of WooCommerce for plan(). Nothing is stored.
	 *
	 * @throws Unreadable With row and column.
	 */
	public static function read_file( string $name, string $text ): WorkingImport {
		$products = CsvReader::read( $text );
		$source   = self::file( $name, hash( 'sha256', $text ), $products );

		if ( array() === $source->hosts ) {
			Unreadable::because( 'no_dropdowns' );
		}

		if ( array_sum( array_map( strlen( ... ), array_column( $products, 'text' ) ) ) > WorkingImport::MAX_BYTES ) {
			Unreadable::because( 'file_too_long', error: IssueCode::LimitExceeded );
		}

		return new WorkingImport( Source::FILE, $source->name, $source->digest, $products, WorkingImport::load()->scope );
	}

	/**
	 * Say what is known about groups for many products.
	 *
	 * @param string $scope One of ImportPlan::SCOPES.
	 */
	public function declare_scope( string $scope ): void {
		NotAllowed::check();
		WorkingImport::load()->with_scope( $scope )->save();
	}

	public function working(): WorkingImport {
		return WorkingImport::load();
	}

	/**
	 * Products with dropdowns in the source, and those that were imported, ascending.
	 *
	 * @return list<int>
	 */
	public function ids(): array {
		$ids = array_unique( array( ...$this->source_ids( WorkingImport::load() ), ...$this->records->ids() ) );
		sort( $ids );

		return $ids;
	}

	/**
	 * What the import would do. It reads and never writes.
	 *
	 * @param list<int>|null     $ids     Products to look at; null for all of the source.
	 * @param WorkingImport|null $working Another source than the one that is being reviewed.
	 */
	public function plan( ?array $ids = null, ?WorkingImport $working = null ): ImportPlan {
		$working ??= WorkingImport::load();
		$all       = $this->source_ids( $working );
		$ids       = null === $ids ? $all : array_values( array_intersect( $all, $ids ) );
		$plans     = array();

		foreach ( array() === $ids ? array( array() ) : array_chunk( $ids, self::BATCH ) as $some ) {
			$plans[] = $this->planner->plan( $this->source( $working, $some, count( $all ) ), array_map( static fn( HostRecord $record ): array => $record->mapping, $this->records->read( $some ) ), $working->scope );

			// The products of one part are not needed for the next one.
			if ( count( $ids ) > self::BATCH && wp_cache_supports( 'flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
		}

		return new ImportPlan( ...array( 'hosts' => array_merge( ...array_column( $plans, 'hosts' ) ) ) + get_object_vars( $plans[0] ) );
	}

	/**
	 * Where products stand.
	 *
	 * @param list<int> $ids
	 * @return array<int, HostState> By ID.
	 */
	public function states( array $ids ): array {
		return $this->records->states( $ids );
	}

	/**
	 * What products still lack before activate() can work: the product itself, its variations and its parts.
	 *
	 * @return list<Problem>
	 */
	public function missing( PlannedHost $host ): array {
		return $this->switch->missing( $host );
	}

	/**
	 * What keeps a prepared product from going live, as far as it can be known before.
	 *
	 * @return list<Problem>
	 */
	public function holding( ImportPlan $plan, PlannedHost $host ): array {
		$known = array_filter( $host->problems, static fn( Problem $problem ): bool => in_array( $problem->reason, array( 'part_not_ready', 'global_group' ), true ) );

		return array( ...ImportPlan::scope_problems( $plan->scope, $plan->global_count ), ...array_values( $known ), ...$this->missing( $host ) );
	}

	/**
	 * Groups that the other plugin keeps for many products.
	 *
	 * @return array<int, list<int>|null> Categories by the ID of the group; null for all products.
	 */
	public function global_groups(): array {
		return GlobalGroups::read( $this->database )->groups;
	}

	/** Open carts with choices of the old dropdowns. */
	public function old_carts(): int {
		return $this->carts->with_old_choices();
	}

	/** Open carts with a product. */
	public function open_carts( int $host_id ): int {
		return $this->carts->with_product( $host_id );
	}

	/**
	 * Store what the options of a product are. An approval of other decisions ends with it.
	 *
	 * @param array<array-key, array<int, Decision>> $mapping By field ID and option index. It replaces all earlier decisions.
	 * @throws ImportRefused When the product is switched already.
	 */
	public function decide( int $host_id, array $mapping ): void {
		NotAllowed::check( $host_id );
		$this->alone(
			$host_id,
			function () use ( $host_id, $mapping ): void {
				$state = $this->records->states( array( $host_id ) )[ $host_id ];
				self::refuse_switched( $state );

				if ( Json::canonical( PlannedHost::plain( $mapping ) ) !== Json::canonical( PlannedHost::plain( $state->record->mapping ) ) ) {
					$this->records->write(
						$state->record->with(
							'decided',
							array(
								'mapping'  => $mapping,
								'approval' => null,
							)
						)
					);
				}
			}
		);
	}

	/**
	 * Decide the same for every option with this label and amount about which nobody has decided yet, on all products of
	 * the source. Each of them still has to be approved by itself.
	 *
	 * @return list<int> Products that have changed.
	 */
	public function decide_alike( SourceOption $option, Decision $decision ): array {
		NotAllowed::check();
		$working = WorkingImport::load();
		$ids     = $this->source_ids( $working );
		$changed = array();

		foreach ( array_chunk( $ids, self::BATCH ) as $some ) {
			$source  = $this->source( $working, $some, count( $ids ) );
			$records = $this->records->read( $some );

			foreach ( $source->hosts as $id => $host ) {
				$mapping = self::with_alike( $host, $records[ $id ]->mapping, $option, $decision );

				if ( $mapping !== $records[ $id ]->mapping && ! in_array( $id, array( $decision->product_id, $decision->variation_id ), true ) && NotAllowed::may( $id ) ) {
					$this->decide( $id, $mapping );
					$changed[] = $id;
				}
			}
		}

		return $changed;
	}

	/**
	 * @param array<array-key, array<int, Decision>> $mapping
	 * @return array<array-key, array<int, Decision>>
	 */
	private static function with_alike( SourceHost $host, array $mapping, SourceOption $option, Decision $decision ): array {
		foreach ( $host->groups as $group ) {
			foreach ( $group->options as $other ) {
				if ( $other->is_visible && array( $option->label, $option->price, $option->price_type ) === array( $other->label, $other->price, $other->price_type ) ) {
					$mapping[ $group->field_id ][ $other->index ] ??= $decision;
				}
			}
		}

		return $mapping;
	}

	/**
	 * The product or variation that somebody means.
	 *
	 * @param string $text Its SKU, or its ID as `#123`. A number without the sign is an ID when no product has it as SKU.
	 * @throws ImportRefused When there is none, or more than one with the SKU.
	 */
	public function part( string $text ): FoundProduct {
		$search = new ProductSearch( $this->database );
		$is_id  = 1 === preg_match( '/^#[1-9][0-9]{0,17}$/D', $text );
		$found  = $is_id ? array() : array_values( array_filter( $search->page( new ProductQuery( search: $text, per_page: self::BATCH ) )->products, static fn( FoundProduct $product ): bool => 0 === strcasecmp( (string) $product->product->own_sku, $text ) ) );

		if ( array() === $found && 1 === preg_match( '/^#?([1-9][0-9]{0,17})$/D', $text, $id ) ) {
			$found = array_values( array_filter( $search->page( new ProductQuery( array( (int) $id[1] ) ) )->products, static fn( FoundProduct $product ): bool => 'trash' !== $product->status ) );
		}

		if ( 1 !== count( $found ) ) {
			ImportRefused::because( array() === $found ? IssueCode::UnmappedComponent : IssueCode::DuplicateKey, '', array() === $found ? 'part_missing' : 'repeated_sku' );
		}

		return $found[0];
	}

	/** A product with all of its variations. */
	public function with_variations( int $product_id ): Family {
		$search = new ProductSearch( $this->database );
		$found  = $search->page( new ProductQuery( array( $product_id ) ) )->products[0];
		$ids    = array_keys( $found->product->variations );

		return new Family( $found, array() === $ids ? array() : $search->page( new ProductQuery( ids: $ids, per_page: count( $ids ) ) )->products );
	}

	/**
	 * Approve the plans of products as they were seen.
	 *
	 * @param array<int, string> $digests            Of the plan that the user saw, by product.
	 * @param bool               $accepts_incomplete Whether the user knows that some prices were not compared.
	 * @throws ImportRefused When any of them cannot be approved, or looks different now. None is approved then.
	 */
	public function approve( array $digests, bool $accepts_incomplete = false ): void {
		$ids = array_keys( $digests );
		NotAllowed::check( ...$ids );
		$plan     = $this->plan( $ids );
		$states   = $this->records->states( $ids );
		$problems = array();

		foreach ( $digests as $id => $digest ) {
			self::refuse_switched( $states[ $id ] );
			$host     = $plan->host( $id );
			$problems = array( ...$problems, ...$this->against_approval( $id, $host, $digest, $accepts_incomplete ) );
		}

		ImportRefused::throw_if( $problems );

		foreach ( $plan->hosts as $host ) {
			$this->alone(
				$host->id,
				fn() => $this->records->write(
					$this->records->read( array( $host->id ) )[ $host->id ]->with(
						'approved',
						array(
							'approval' => array(
								'digest' => $host->digest,
								'lock'   => $host->definition?->lock_version,
							),
							// A draft that somebody has edited since is stored anew.
							'applied'  => null,
						)
					)
				)
			);
		}
	}

	/**
	 * Store the definitions of approved plans as drafts for no product. A plan that was applied before is left as it is.
	 *
	 * @param list<int>|null $ids Null for everything that is approved.
	 * @return list<int> Products for which something was stored.
	 * @throws ImportRefused When any of them is not as it was approved. Nothing is stored then.
	 */
	public function apply( ?array $ids = null ): array {
		$ids ??= array_keys( array_filter( $this->records->read( $this->records->ids() ), static fn( HostRecord $record ): bool => null !== $record->approval ) );
		NotAllowed::check( ...$ids );
		$states   = array_filter( $this->records->states( $ids ), static fn( HostState $state ): bool => ! $state->is_switched() && ( ! $state->record->is_applied() || null === $state->definition ) );
		$plan     = $this->plan( array_keys( $states ) );
		$problems = array();

		foreach ( $states as $id => $state ) {
			$problems = array( ...$problems, ...self::against_application( $id, $plan->host( $id ), $state ) );
		}

		ImportRefused::throw_if( $problems );

		foreach ( array_keys( $states ) as $id ) {
			$this->alone( $id, fn() => $this->database->atomically( fn() => $this->store_draft( $plan->host( $id ) ) ) );
		}

		return array_keys( $states );
	}

	/**
	 * Let the definition of a product sell its options, and put the old dropdowns aside.
	 *
	 * @param bool $accepts_carts Whether the user knows that there are open carts with the product.
	 * @return bool False when it was done before.
	 * @throws ImportRefused  When it is not certain that exactly one side charges afterwards.
	 * @throws StorageFailure When the database fails. Nothing has changed then.
	 */
	public function activate( int $host_id, bool $accepts_carts = false ): bool {
		NotAllowed::check( $host_id );

		return $this->alone(
			$host_id,
			function () use ( $host_id, $accepts_carts ): bool {
				$plan = $this->plan( array( $host_id ) );

				return $this->switch->activate( $host_id, $plan->host( $host_id ), ImportPlan::scope_problems( $plan->scope, $plan->global_count ), $accepts_carts );
			}
		);
	}

	/**
	 * Give a product its old dropdowns back, exactly as they were.
	 *
	 * @param bool $accepts_carts See activate().
	 * @return bool False when there is nothing to go back to.
	 * @throws ImportRefused  When the way back would leave two owners, or lose something.
	 * @throws StorageFailure When the database fails. Nothing has changed then.
	 */
	public function roll_back( int $host_id, bool $accepts_carts = false ): bool {
		NotAllowed::check( $host_id );

		return $this->alone( $host_id, fn(): bool => $this->switch->roll_back( $host_id, $accepts_carts ) );
	}

	/** Finish or undo a switch that was interrupted. */
	public function settle( int $host_id ): void {
		try {
			$this->alone( $host_id, fn() => $this->switch->settle( $host_id ) );
		} catch ( Refused ) {
			// Somebody is working on the product right now.
			Switchover::schedule( $host_id );
		}
	}

	/**
	 * A copy of a product has not been imported.
	 *
	 * @param mixed $keys Of metadata that a copy does not get.
	 */
	public function keep_from_copies( mixed $keys ): mixed {
		return is_array( $keys ) ? array( ...$keys, Records::META, Records::BACKUP ) : $keys;
	}

	/**
	 * @return list<Problem>
	 */
	private function against_approval( int $id, ?PlannedHost $host, string $digest, bool $accepts_incomplete ): array {
		return match ( true ) {
			null === $host                                             => array( new Problem( IssueCode::SourceChanged, (string) $id, 'gone' ) ),
			PlannedHost::REPORT_ONLY === $host->state                  => array( new Problem( IssueCode::ProductUnavailable, (string) $id, 'not_published' ) ),
			PlannedHost::MAPPED !== $host->state                       => $host->blocking(),
			$digest !== $host->digest                                  => array( new Problem( IssueCode::SourceChanged, (string) $id, 'changed_since_seen' ) ),
			$host->prices->is_incomplete() && ! $accepts_incomplete    => array( new Problem( IssueCode::LimitExceeded, (string) $id, 'incomplete' ) ),
			default                                                    => array(),
		};
	}

	/**
	 * @return list<Problem>
	 */
	private static function against_application( int $id, ?PlannedHost $host, HostState $state ): array {
		$approval = $state->record->approval;

		return match ( true ) {
			null === $approval                                                    => null === $host || array() === $host->blocking() ? array( new Problem( IssueCode::StaleRevision, (string) $id, 'not_approved' ) ) : $host->blocking(),
			$approval['digest'] !== $host?->digest                                => array( new Problem( IssueCode::SourceChanged, (string) $id, 'changed_since_approval' ) ),
			$approval['lock'] !== $host->definition?->lock_version                => array( new Problem( IssueCode::StaleRevision, (string) $id, 'definition_changed' ) ),
			DefinitionStatus::Trashed === $host->definition?->status              => array( new Problem( IssueCode::StaleRevision, (string) $id, 'definition_trashed' ) ),
			default                                                               => array(),
		};
	}

	private function store_draft( PlannedHost $host ): void {
		$json   = Json::canonical( $host->document );
		$stored = $host->definition;

		if ( null === $stored ) {
			/* translators: %s: name of a product. */
			$this->definitions->create( mb_substr( sprintf( __( 'Options of %s', 'casoware-custom-choices' ), $host->facts->name ?? "#$host->id" ), 0, self::MAX_TITLE ), $json );
		} else {
			$this->definitions->save_draft( $stored->key, $stored->lock_version, $stored->title, $json );
		}

		$this->records->write(
			$this->records->read( array( $host->id ) )[ $host->id ]->with(
				'applied',
				array(
					'applied' => array(
						'digest'   => $host->digest,
						'document' => (string) Switchover::content_hash( $json ),
					),
				)
			)
		);
	}

	private static function refuse_switched( HostState $state ): void {
		if ( $state->is_switched() || null !== $state->record->pending ) {
			ImportRefused::because( IssueCode::StaleRevision, (string) $state->record->host_id, 'switched' );
		}
	}

	/**
	 * Nobody else works on the import of the product at the same time.
	 *
	 * @template T
	 * @param callable(): T $work
	 * @return T
	 * @throws ImportRefused  What the work throws.
	 * @throws StorageFailure What the work throws.
	 * @throws Refused        With lease_busy.
	 */
	private function alone( int $host_id, callable $work ): mixed {
		$lease = $this->leases->acquire( "import:$host_id", self::LEASE_SECONDS, self::WAIT_SECONDS );

		if ( null === $lease ) {
			Refused::because( IssueCode::LeaseBusy );
		}

		try {
			return $work();
		} finally {
			$this->leases->release( $lease );
		}
	}

	/**
	 * @return list<int>
	 */
	private function source_ids( WorkingImport $working ): array {
		$ids = Source::FILE === $working->format ? array_column( $working->products, 'id' ) : $this->store->ids();
		sort( $ids );

		return $ids;
	}

	/**
	 * @param list<int> $ids
	 */
	private function source( WorkingImport $working, array $ids, int $total ): Source {
		if ( Source::STORE === $working->format ) {
			return new Source( Source::STORE, '', '', $this->store->hosts( $ids ), $total );
		}

		$source = self::file( $working->name, $working->digest, array_values( array_filter( $working->products, static fn( array $product ): bool => in_array( $product['id'], $ids, true ) ) ) );

		return new Source( $source->format, $source->name, $source->digest, $source->hosts, $total );
	}

	/**
	 * @param list<array{id: int, sku: string, text: string, excludes_global: bool, row: int}> $products
	 * @throws Unreadable When the dropdowns of any product do not have the right form.
	 */
	private static function file( string $name, string $digest, array $products ): Source {
		$hosts = array();

		foreach ( $products as $product ) {
			try {
				$host = GroupReader::host( $product['id'], $product['text'], $product['excludes_global'], $product['sku'], $product['row'], true );
			} catch ( Unreadable $error ) {
				Unreadable::because( $error->reason, StoreReader::GROUPS . $error->property, $product['row'], $error->error );
			}

			if ( array() !== $host->groups ) {
				$hosts[ $host->id ] = $host;
			}
		}

		ksort( $hosts );

		return new Source( Source::FILE, $name, $digest, $hosts, count( $hosts ) );
	}
}
