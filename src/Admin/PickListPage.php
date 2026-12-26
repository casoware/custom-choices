<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Fulfillment\OrderSheet;
use Casoware\CustomChoices\Fulfillment\OrderStatuses;
use Casoware\CustomChoices\Fulfillment\PickOrders;
use Casoware\CustomChoices\Fulfillment\Unlisted;

/**
 * The screen "Pick lists", which is also what is printed. Who packs is often not allowed to change definitions: for
 * them it is what the entry of the plugin opens. Others reach it from the library.
 *
 * It only shows, so a link to it needs no nonce. WordPress sends every page of the admin with `no-store`.
 */
final class PickListPage {
	public const SLUG = 'casoware-custom-choices-pick-list';

	/** To see what has to be picked and built, private answers of customers included. */
	public const CAPABILITY = 'cwchoice_fulfill';

	private const HANDLE = 'cwchoice-pick-list';

	/** Name of the screen once it is in the menu. */
	private string $screen = '';

	public function __construct( private readonly PickOrders $orders ) {}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public function add(): void {
		$title        = __( 'Pick lists', 'casoware-custom-choices' );
		$render       = array( $this, 'render' );
		$this->screen = current_user_can( LibraryPage::CAPABILITY )
			? CasowareMenu::hidden( $title, self::CAPABILITY, self::SLUG, $render )
			: CasowareMenu::entry( $title, self::CAPABILITY, self::SLUG, $render );
	}

	/**
	 * @param array<string, string|int> $query As in PickListRequest.
	 */
	public static function url( array $query = array() ): string {
		return add_query_arg( array( 'page' => self::SLUG ) + $query, admin_url( 'admin.php' ) );
	}

	public function render(): void {
		$request = PickListRequest::current();
		$found   = array() === $request->orders
			? $this->orders->page( $request->statuses(), $request->page )
			: array(
				'ids'   => array_slice( $request->orders, ( $request->page - 1 ) * PickOrders::PAGE, PickOrders::PAGE ),
				'total' => count( $request->orders ),
			);
		$sheets  = array();
		$missing = array();

		foreach ( $this->orders->sheets( $found['ids'] ) as $sheet ) {
			if ( $sheet instanceof OrderSheet ) {
				$sheets[] = $sheet;
			} else {
				$missing[] = $sheet;
			}
		}

		printf( '<div class="wrap cwchoice-pick-list%s"><h1>%s</h1>', $request->is_split ? ' cwchoice-split' : '', esc_html__( 'Pick lists', 'casoware-custom-choices' ) );
		self::form( $request, array() !== $sheets );
		self::range( $request, $found['total'], count( $found['ids'] ) );
		self::missing( $missing );

		if ( array() !== $sheets ) {
			PickListSheets::render( $sheets, $request->show );
		} elseif ( array() === $missing ) {
			printf( '<p>%s</p>', esc_html__( 'No order waits here.', 'casoware-custom-choices' ) );
		}

		echo '</div>';
	}

	public function enqueue(): void {
		if ( '' === $this->screen || get_current_screen()?->id !== $this->screen ) {
			return;
		}

		$asset = require dirname( CWCHOICE_FILE ) . '/build/pick-list.asset.php';

		wp_enqueue_script( self::HANDLE, plugins_url( 'build/pick-list.js', CWCHOICE_FILE ), $asset['dependencies'], $asset['version'], true );
		wp_enqueue_style( self::HANDLE, plugins_url( 'build/style-pick-list.css', CWCHOICE_FILE ), array(), $asset['version'] );
		wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
	}

	private static function form( PickListRequest $request, bool $has_sheets ): void {
		printf( '<form class="cwchoice-tools" method="get" action="%s"><input type="hidden" name="page" value="%s">', esc_url( admin_url( 'admin.php' ) ), esc_attr( self::SLUG ) );

		if ( array() === $request->orders ) {
			$names = OrderStatuses::names();
			self::select( 'status', __( 'Orders', 'casoware-custom-choices' ), $names + ( count( $names ) > 1 ? array( PickListRequest::ANY => implode( ', ', $names ) ) : array() ), $request->status );
		} else {
			printf(
				'<input type="hidden" name="orders" value="%s"><span>%s <a href="%s">%s</a></span>',
				esc_attr( implode( ',', $request->orders ) ),
				/* translators: %d: number of orders. */
				esc_html( sprintf( _n( '%d chosen order.', '%d chosen orders.', count( $request->orders ), 'casoware-custom-choices' ), count( $request->orders ) ) ),
				esc_url( self::url() ),
				esc_html__( 'Show orders by status', 'casoware-custom-choices' )
			);
		}

		self::select(
			'show',
			__( 'Show', 'casoware-custom-choices' ),
			array(
				PickListRequest::ALL    => __( 'Pick lists and build sheets', 'casoware-custom-choices' ),
				PickListRequest::PICK   => __( 'Pick lists', 'casoware-custom-choices' ),
				PickListRequest::BUILD  => __( 'Build sheets', 'casoware-custom-choices' ),
				PickListRequest::TOTALS => __( 'Total only', 'casoware-custom-choices' ),
			),
			$request->show
		);

		printf(
			'<label><input type="checkbox" name="split" value="1"%s> %s</label><span class="cwchoice-buttons"><button class="button">%s</button>',
			checked( $request->is_split, true, false ),
			esc_html__( 'Print each order and build on its own page', 'casoware-custom-choices' ),
			esc_html__( 'Apply', 'casoware-custom-choices' )
		);

		if ( $has_sheets ) {
			printf( '<button type="button" class="button button-primary" data-cwchoice-print>%s</button>', esc_html__( 'Print', 'casoware-custom-choices' ) );
			printf( '<a class="button" href="%s">%s</a>', esc_url( PickListFile::url( $request ) ), esc_html__( 'Download CSV', 'casoware-custom-choices' ) );
		}

		echo '</span></form>';
	}

	/**
	 * @param array<string, string> $choices Names by value.
	 */
	private static function select( string $name, string $label, array $choices, string $chosen ): void {
		printf( '<label>%s <select name="%s">', esc_html( $label ), esc_attr( $name ) );

		foreach ( $choices as $value => $text ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $chosen, $value, false ), esc_html( $text ) );
		}

		echo '</select></label>';
	}

	/** Which orders these are when there are more. It is printed, too. */
	private static function range( PickListRequest $request, int $total, int $shown ): void {
		if ( $total <= PickOrders::PAGE ) {
			return;
		}

		$links = paginate_links(
			array(
				'base'      => add_query_arg( 'paged', '%#%', self::url( $request->query() ) ),
				'format'    => '',
				'current'   => $request->page,
				'total'     => (int) ceil( $total / PickOrders::PAGE ),
				'prev_text' => __( 'Previous', 'casoware-custom-choices' ),
				'next_text' => __( 'Next', 'casoware-custom-choices' ),
			)
		);

		if ( $shown > 0 ) {
			$first = ( $request->page - 1 ) * PickOrders::PAGE + 1;
			/* translators: 1: position of the first order, 2: position of the last one, 3: number of all orders. */
			printf( '<p class="cwchoice-range">%s</p>', esc_html( sprintf( __( 'Orders %1$d to %2$d of %3$d, the oldest first', 'casoware-custom-choices' ), $first, $first + $shown - 1, $total ) ) );
		}

		printf( '<nav class="cwchoice-pages" aria-label="%s">%s</nav>', esc_attr__( 'Pages of orders', 'casoware-custom-choices' ), wp_kses_post( (string) $links ) );
	}

	/**
	 * @param list<Unlisted> $orders
	 */
	private static function missing( array $orders ): void {
		if ( array() === $orders ) {
			return;
		}

		echo '<div class="cwchoice-missing" role="status">';

		foreach ( $orders as $order ) {
			printf( '<p>%s</p>', esc_html( $order->text() ) );
		}

		echo '</div>';
	}
}
