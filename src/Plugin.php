<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Casoware\CustomChoices\Admin\CasowareMenu;
use Casoware\CustomChoices\Admin\ImportPage;
use Casoware\CustomChoices\Admin\LibraryPage;
use Casoware\CustomChoices\Admin\OrderLines;
use Casoware\CustomChoices\Admin\OwnerNotices;
use Casoware\CustomChoices\Admin\PickListFile;
use Casoware\CustomChoices\Admin\PickListLinks;
use Casoware\CustomChoices\Admin\PickListPage;
use Casoware\CustomChoices\Admin\ProductModes;
use Casoware\CustomChoices\Admin\ProductNotices;
use Casoware\CustomChoices\Admin\ProductTab;
use Casoware\CustomChoices\Admin\ProductUses;
use Casoware\CustomChoices\Admin\ProductWatch;
use Casoware\CustomChoices\Admin\RefundActions;
use Casoware\CustomChoices\Admin\RefundPanel;
use Casoware\CustomChoices\Admin\SettingsPage;
use Casoware\CustomChoices\Admin\SettingsRow;
use Casoware\CustomChoices\Admin\TableNotices;
use Casoware\CustomChoices\Cart\Assessor;
use Casoware\CustomChoices\Cart\GroupCart;
use Casoware\CustomChoices\Cart\GroupWriter;
use Casoware\CustomChoices\Cart\NativeEdits;
use Casoware\CustomChoices\Cart\Operations;
use Casoware\CustomChoices\Cart\Reorders;
use Casoware\CustomChoices\Cart\RowPrices;
use Casoware\CustomChoices\Cart\StoredCart;
use Casoware\CustomChoices\Catalog\BrokenDefinitions;
use Casoware\CustomChoices\Catalog\Capacity;
use Casoware\CustomChoices\Catalog\LibrarySearch;
use Casoware\CustomChoices\Catalog\Lockdown;
use Casoware\CustomChoices\Catalog\OwnerConflicts;
use Casoware\CustomChoices\Catalog\ProductSearch;
use Casoware\CustomChoices\Catalog\ProductUsage;
use Casoware\CustomChoices\Catalog\PublicationCheck;
use Casoware\CustomChoices\Catalog\Publisher;
use Casoware\CustomChoices\Catalog\SalesModes;
use Casoware\CustomChoices\Catalog\SnapshotBuilder;
use Casoware\CustomChoices\Catalog\Targets;
use Casoware\CustomChoices\Catalog\UnclearHost;
use Casoware\CustomChoices\Cli\Commands;
use Casoware\CustomChoices\Cli\DefinitionCommands;
use Casoware\CustomChoices\Cli\IndexCommands;
use Casoware\CustomChoices\Cli\PolicyCommands;
use Casoware\CustomChoices\Cli\SupportCommands;
use Casoware\CustomChoices\Cli\TransferCommands;
use Casoware\CustomChoices\Diagnostics\Health;
use Casoware\CustomChoices\Diagnostics\Log;
use Casoware\CustomChoices\Diagnostics\SiteHealth;
use Casoware\CustomChoices\Engine\Evaluator;
use Casoware\CustomChoices\Fulfillment\PickList;
use Casoware\CustomChoices\Fulfillment\PickOrders;
use Casoware\CustomChoices\Fulfillment\ShippingPackages;
use Casoware\CustomChoices\Fulfillment\WorkOrder;
use Casoware\CustomChoices\Fulfillment\WorkOrderEvents;
use Casoware\CustomChoices\Fulfillment\WorkOrders;
use Casoware\CustomChoices\Import\ActiveOwner;
use Casoware\CustomChoices\Import\Importer;
use Casoware\CustomChoices\Order\ChoiceView;
use Casoware\CustomChoices\Order\Completeness;
use Casoware\CustomChoices\Order\Events;
use Casoware\CustomChoices\Order\ItemMeta;
use Casoware\CustomChoices\Order\OrderView;
use Casoware\CustomChoices\Order\RecordedGroupContext;
use Casoware\CustomChoices\Order\PayMessages;
use Casoware\CustomChoices\Order\Recorder;
use Casoware\CustomChoices\Order\Reorder;
use Casoware\CustomChoices\Order\ReorderSource;
use Casoware\CustomChoices\Order\ShownItems;
use Casoware\CustomChoices\Order\SnapshotRepository;
use Casoware\CustomChoices\Order\StaffView;
use Casoware\CustomChoices\Policy\ChildAddContext;
use Casoware\CustomChoices\Policy\ClosedProducts;
use Casoware\CustomChoices\Policy\ModeChange;
use Casoware\CustomChoices\Policy\OrderPayment;
use Casoware\CustomChoices\Policy\OwnedProducts;
use Casoware\CustomChoices\Policy\PublicPages;
use Casoware\CustomChoices\Policy\PublicQueries;
use Casoware\CustomChoices\Policy\PurchaseGuard;
use Casoware\CustomChoices\Policy\RestGate;
use Casoware\CustomChoices\Policy\RowUnits;
use Casoware\CustomChoices\Policy\SalesPolicy;
use Casoware\CustomChoices\Privacy\PersonalData;
use Casoware\CustomChoices\Privacy\Retention;
use Casoware\CustomChoices\Quote\ImpactReport;
use Casoware\CustomChoices\Quote\QuoteLimit;
use Casoware\CustomChoices\Quote\QuoteService;
use Casoware\CustomChoices\Refund\Accounts;
use Casoware\CustomChoices\Refund\Attempts;
use Casoware\CustomChoices\Refund\RefundPlanner;
use Casoware\CustomChoices\Refund\Restocking;
use Casoware\CustomChoices\Refund\ScheduleRepository;
use Casoware\CustomChoices\Refund\TakenFrom;
use Casoware\CustomChoices\Rest\BuildsRoute;
use Casoware\CustomChoices\Rest\DefinitionsRoutes;
use Casoware\CustomChoices\Rest\FormRoute;
use Casoware\CustomChoices\Rest\ProductsRoutes;
use Casoware\CustomChoices\Rest\QuoteRoute;
use Casoware\CustomChoices\Storage\CheckRecords;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\Definitions;
use Casoware\CustomChoices\Storage\Leases;
use Casoware\CustomChoices\Storage\Maintenance;
use Casoware\CustomChoices\Storage\Migrator;
use Casoware\CustomChoices\Storage\RateLimits;
use Casoware\CustomChoices\Storage\References;
use Casoware\CustomChoices\Storage\Repair;
use Casoware\CustomChoices\Storage\Requests;
use Casoware\CustomChoices\Storage\Revisions;
use Casoware\CustomChoices\Storage\Usage;
use Casoware\CustomChoices\StoreApi\CartExtension;
use Casoware\CustomChoices\StoreApi\Integration;
use Casoware\CustomChoices\StoreApi\OrderLinks;
use Casoware\CustomChoices\Storefront\AcceptLink;
use Casoware\CustomChoices\Storefront\ArchiveButtons;
use Casoware\CustomChoices\Storefront\Block;
use Casoware\CustomChoices\Storefront\CartText;
use Casoware\CustomChoices\Storefront\ChoiceNames;
use Casoware\CustomChoices\Storefront\ClassicCart;
use Casoware\CustomChoices\Storefront\FormHandler;
use Casoware\CustomChoices\Storefront\FormPlaces;
use Casoware\CustomChoices\Storefront\FormRenderer;
use Casoware\CustomChoices\Storefront\KitPrices;
use Casoware\CustomChoices\Storefront\ListedProducts;
use Casoware\CustomChoices\Storefront\PausedForms;
use Casoware\CustomChoices\Storefront\Placement;
use Casoware\CustomChoices\Storefront\ReorderPage;
use Casoware\CustomChoices\Storefront\Reviews;
use Casoware\CustomChoices\Storefront\Shortcode;
use Casoware\CustomChoices\Storefront\ShownCart;
use Closure;
use Throwable;
use WC_Order;
use WC_Order_Item;

/**
 * The one place that creates and connects the objects of the plugin.
 */
final class Plugin {
	public const CAPABILITIES = array( 'cwchoice_manage', 'cwchoice_fulfill' );

	private const ROLES = array( 'administrator', 'shop_manager' );

	public static function boot(): void {
		// An activation request includes the plugin after plugins_loaded has already run.
		if ( did_action( 'plugins_loaded' ) ) {
			self::start();
			return;
		}

		add_action( 'plugins_loaded', array( self::class, 'start' ), 20 );
	}

	public static function start(): void {
		if ( ! Requirements::is_met( Requirements::woocommerce_version() ) ) {
			add_action( 'admin_notices', array( Requirements::class, 'render_notice' ) );
			return;
		}

		add_action( 'before_woocommerce_init', array( self::class, 'declare_compatibility' ) );

		$database = new Database( $GLOBALS['wpdb'] );
		$leases   = new Leases();

		$requests = new Requests( $database );

		$migrator = new Migrator( $database, $leases );
		$repair   = new Repair( $database, $migrator );

		( new Maintenance( $migrator, $requests, $leases, new References( $database ), $repair ) )->register();

		$owners    = new ActiveOwner( $database );
		$conflicts = new OwnerConflicts( $database, $owners );

		$targets = new Targets( $database );
		$quotes  = new QuoteService( $targets, new SnapshotBuilder( $database ), new Evaluator(), $owners, $conflicts );
		$context = new ChildAddContext();
		$guard   = new PurchaseGuard( $context, $quotes );
		$prices  = new RowPrices();
		$stored  = new StoredCart( $leases, $database );
		$writer  = new GroupWriter( $context, $prices );
		$checks  = new Assessor( $quotes, $writer, $prices, $guard );
		$groups  = new GroupCart( $quotes, $requests, $stored, $writer, $checks );

		$guard->register();
		( new RowUnits( $guard ) )->register();
		( new OrderPayment( $guard, static fn( WC_Order_Item $item ): bool => null === ItemMeta::of( $item ) && ! Completeness::lacks_parts( $item ) ) )->register();
		( new PublicQueries( new SalesPolicy( new SalesModes( $database ) ) ) )->register();
		( new PublicPages() )->register();
		( new ClosedProducts() )->register();
		( new OwnedProducts( $conflicts ) )->register();
		( new RestGate( $guard ) )->register();
		( new ModeChange() )->register();
		$prices->register();
		$stored->register();
		$checks->register();
		( new Capacity( $targets, new SnapshotBuilder( $database ) ) )->register();
		( new NativeEdits( $groups, $writer ) )->register();

		$limits     = new RateLimits( $database );
		$limit      = new QuoteLimit( $limits );
		$snapshots  = new SnapshotRepository();
		$reorders   = new Reorders( new ReorderSource( $snapshots ) );
		$operations = new Operations( $groups, $limits, $reorders );
		$reviews    = new Reviews();
		$placement  = new Placement( $quotes );
		$listed     = new ListedProducts();
		$cart_text  = new CartText( $groups, $placement );
		$form       = new FormHandler( $quotes, $limit, $operations, $reviews );
		$renderer   = new FormRenderer( $quotes, $limit, $groups, $reviews, $form, $placement, $reorders );

		$form->register();
		$renderer->register();
		$placement->register();
		( new PausedForms( $quotes, $renderer, $placement ) )->register();
		( new FormPlaces() )->register();
		( new Shortcode( $placement ) )->register();
		( new Block( $placement ) )->register();
		$cart_text->register();
		( new ShownCart( $groups ) )->register();
		( new ChoiceNames( $groups ) )->register();
		( new ClassicCart( $groups, $cart_text, Definitions::were_published( ... ) ) )->register();
		( new AcceptLink( $operations ) )->register();
		( new FormRoute( $quotes, $limit ) )->register();
		( new QuoteRoute( $quotes, $limit ) )->register();
		$listed->register();
		( new ArchiveButtons( $quotes, $listed ) )->register();
		( new KitPrices( $quotes, $listed ) )->register();
		( new CartExtension( $operations, $groups ) )->register();
		( new OrderLinks() )->register();
		( new Integration( Definitions::were_published( ... ) ) )->register();

		self::start_library( $database, $leases, $quotes, $conflicts );

		self::start_operations( $database, $leases, $quotes, $snapshots );

		( new Recorder( $groups, $snapshots ) )->register();
		( new OrderView( $snapshots ) )->register();
		( new ChoiceView( $snapshots, new ShownItems( $snapshots ) ) )->register();
		( new PayMessages( $snapshots, new ShownItems( $snapshots ) ) )->register();
		( new StaffView( $snapshots ) )->register();
		( new Completeness( $snapshots, self::lack_parts( $quotes ) ) )->register();
		( new ShippingPackages( $snapshots ) )->register();

		self::start_picking( $snapshots, $leases );

		self::start_refunds( $snapshots, $leases );
		self::start_reorders( $snapshots, $reorders, new ReorderPage( $reorders, $quotes, $limit, $reviews, $placement ) );
	}

	/** What the workshop gets: on paper, as data, and as an event when there is something new. */
	private static function start_picking( SnapshotRepository $snapshots, Leases $leases ): void {
		require_once __DIR__ . '/Fulfillment/WorkOrderFunction.php';

		$work_orders = new WorkOrders( new PickList( $snapshots, static fn( WC_Order $order ): array => array_column( Attempts::of( $order ), 'group' ) ), $leases );
		$waiting     = new PickOrders( $work_orders );

		( new WorkOrderEvents( $work_orders ) )->register();
		( new PickListPage( $waiting ) )->register();
		( new PickListFile( $waiting ) )->register();
		( new PickListLinks() )->register();
		( new BuildsRoute( new WorkOrder( $waiting ) ) )->register();
	}

	/** What happens with a recorded build after the checkout: others hear of it, and the customer can want it again. */
	private static function start_reorders( SnapshotRepository $snapshots, Reorders $reorders, ReorderPage $page ): void {
		require_once __DIR__ . '/Order/RecordedGroupFunction.php';
		require_once __DIR__ . '/Order/ShownRowsFunction.php';

		RecordedGroupContext::register();
		( new Events( $snapshots ) )->register();
		( new Reorder( $snapshots, $reorders ) )->register();
		$page->register();
	}

	/** What keeps the plugin running, and what ends it. Everything is made when it is needed; the shop needs none of it. */
	private static function start_operations( Database $database, Leases $leases, QuoteService $quotes, SnapshotRepository $snapshots ): void {
		$definitions = static fn(): Definitions => new Definitions( $database, new Revisions( $database ), new References( $database ), new Usage( $database ) );
		$check       = static fn(): PublicationCheck => new PublicationCheck( $database, new SnapshotBuilder( $database ), $quotes, new ActiveOwner( $database ) );
		$health      = static fn(): Health => new Health( new Migrator( $database, $leases ), new References( $database ), $definitions(), new BrokenDefinitions( $database, $definitions(), $check() ), new Lockdown( $database ) );

		Log::register();
		( new Lockdown( $database ) )->register();
		( new PersonalData( $snapshots ) )->register();
		add_action( Maintenance::CLEANUP, static fn() => ( new Retention( $snapshots ) )->run() );

		if ( is_admin() ) {
			( new SettingsPage( $database ) )->register();
			( new SettingsRow( $database ) )->register();
			( new TableNotices( new Repair( $database, new Migrator( $database, $leases ) ), $definitions(), new LibrarySearch( $database ) ) )->register();
		}

		// WordPress also looks once a week in the background.
		if ( is_admin() || wp_doing_cron() ) {
			( new SiteHealth( $health ) )->register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			$publisher = new Publisher( $database, $definitions(), $check() );
			$commands  = new DefinitionCommands( $definitions(), $publisher, $quotes );
			$transfer  = new TransferCommands( $definitions(), new Revisions( $database ), new Importer( $database, $definitions(), $publisher, $leases ), $commands );

			( new Commands( $commands, $transfer, new PolicyCommands( $database ), new IndexCommands( new References( $database ) ), new SupportCommands( $snapshots, $health ) ) )->register();
		}
	}

	/** After the recorder, because the schedule of a refund is made from the snapshot. */
	private static function start_refunds( SnapshotRepository $snapshots, Leases $leases ): void {
		$schedules = new ScheduleRepository( $snapshots );
		$planner   = new RefundPlanner( new Accounts( $snapshots, $schedules ), $leases );

		$schedules->register();
		( new TakenFrom() )->register();
		( new Restocking( $leases ) )->register();
		( new RefundPanel( $planner ) )->register();
		( new OrderLines( $planner ) )->register();
		( new RefundActions( $planner ) )->register();
	}

	/** What staff need to write and publish definitions. */
	private static function start_library( Database $database, Leases $leases, QuoteService $quotes, OwnerConflicts $conflicts ): void {
		$catalog     = new SnapshotBuilder( $database );
		$revisions   = new Revisions( $database );
		$definitions = new Definitions( $database, $revisions, new References( $database ), new Usage( $database ) );
		$check       = new PublicationCheck( $database, $catalog, $quotes, new ActiveOwner( $database ) );
		$publisher   = new Publisher( $database, $definitions, $check );
		$search      = new LibrarySearch( $database );
		$usage       = new ProductUsage( $database );
		$watch       = new ProductWatch( new BrokenDefinitions( $database, $definitions, $check ) );

		( new DefinitionsRoutes( $definitions, $revisions, $search, $publisher, new ImpactReport( $database, $catalog, new Evaluator() ), $quotes ) )->register();
		( new ProductsRoutes( new ProductSearch( $database, $quotes ), $usage, $leases ) )->register();
		( new CasowareMenu() )->register();
		( new LibraryPage() )->register();
		( new ProductTab( new ProductUses( $usage ) ) )->register();
		( new ProductModes() )->register();
		$watch->register();
		add_action( Maintenance::CLEANUP, array( new CheckRecords( $database ), 'delete_expired' ) );
		( new ProductNotices( $watch, $search ) )->register();
		( new OwnerNotices( $conflicts, $search ) )->register();

		$importer = new Importer( $database, $definitions, $publisher, $leases );

		$importer->register();
		( new ImportPage( $importer ) )->register();
	}

	/** Orders in their own tables, and the Cart and Checkout blocks. The tests of the plugin run with and without both. */
	public static function declare_compatibility(): void {
		FeaturesUtil::declare_compatibility( 'custom_order_tables', CWCHOICE_FILE );
		FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', CWCHOICE_FILE );
	}

	public static function activate(): void {
		foreach ( self::ROLES as $role_name ) {
			$role = get_role( $role_name );

			if ( null === $role ) {
				continue;
			}

			foreach ( self::CAPABILITIES as $capability ) {
				$role->add_cap( $capability );
			}
		}

		Maintenance::schedule();

		// A site can have lost the tables, or never got them, whatever its options say.
		if ( Requirements::is_met( Requirements::woocommerce_version() ) ) {
			$database = new Database( $GLOBALS['wpdb'] );
			( new Repair( $database, new Migrator( $database, new Leases() ) ) )->look( true );
		}
	}

	/**
	 * @param bool $network_wide Whether the plugin is switched off for a whole network.
	 */
	public static function deactivate( bool $network_wide = false ): void {
		if ( $network_wide ) {
			Database::on_every_site( Maintenance::unschedule( ... ) );
		} else {
			Maintenance::unschedule();
		}
	}

	/**
	 * Of a definition that nobody can read, the parts are missing, too.
	 *
	 * @return Closure(list<array{int, int|null}>): array<int, bool>
	 */
	private static function lack_parts( QuoteService $quotes ): Closure {
		return static fn( array $hosts ): array => array_map( static fn( bool|Throwable $answer ): bool => true === $answer || ( $answer instanceof UnclearHost && ! $answer->is_owned() ), $quotes->lack_parts( $hosts ) );
	}
}
