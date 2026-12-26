<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Fulfillment\Build;
use Casoware\CustomChoices\Fulfillment\OrderSheet;
use Casoware\CustomChoices\Fulfillment\PickLine;
use Casoware\CustomChoices\Fulfillment\PickOrders;
use Casoware\CustomChoices\Fulfillment\Unlisted;

/**
 * The pick list as a CSV file: a row for each line, of all orders that the screen has on its pages. The rows are sent
 * as they are made, so a long file needs no more memory than a short one.
 */
final readonly class PickListFile {
	private const ACTION = 'cwchoice_pick_list';

	/** Rows after which the browser gets what there is. */
	private const CHUNK = 200;

	/** Units in each, codes and instructions of an item that is no part of a build. */
	private const NOTHING = array( '', '', '' );

	/** Spreadsheets take a file without it for one in an old encoding. */
	private const BOM = "\u{FEFF}";

	/**
	 * Where a spreadsheet could read a formula: at the start of a cell, white space or not, and behind characters at
	 * which some split a line again. The last four are the wide forms, which some take for the same.
	 */
	private const FORMULA = '/(?:^|[;\t\r\n])(?=[\s\x00]*[=+\-@\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}])|^(?=[\t\r])/u';

	public function __construct( private PickOrders $orders ) {}

	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'send' ) );
	}

	/** Address of the file with everything that the screen shows. */
	public static function url( PickListRequest $request ): string {
		return wp_nonce_url( add_query_arg( array( 'action' => self::ACTION ) + array_intersect_key( $request->query(), array_flip( array( 'orders', 'status' ) ) ), admin_url( 'admin-post.php' ) ), self::ACTION );
	}

	public function send(): never {
		if ( ! current_user_can( PickListPage::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to see pick lists.', 'casoware-custom-choices' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::ACTION );

		$request = PickListRequest::current();
		$ids     = array() === $request->orders ? $this->orders->waiting( $request->statuses() ) : $request->orders;

		wc_set_time_limit();

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="pick-list-' . wp_date( 'Y-m-d' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );

		foreach ( self::rows( $this->orders->sheets( $ids ) ) as $position => $row ) {
			echo $row; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A CSV file, made safe in cell().

			if ( 0 === ( $position + 1 ) % self::CHUNK ) {
				flush();
			}
		}

		exit;
	}

	/**
	 * Lines of the file. An order without anything to pick, or that cannot be listed, has one with 0 units that says why.
	 *
	 * @param iterable<OrderSheet|Unlisted> $sheets
	 * @return iterable<int, string>
	 */
	public static function rows( iterable $sheets ): iterable {
		yield self::BOM . self::row(
			array(
				__( 'Order', 'casoware-custom-choices' ),
				__( 'Date', 'casoware-custom-choices' ),
				__( 'Units', 'casoware-custom-choices' ),
				__( 'SKU', 'casoware-custom-choices' ),
				__( 'Product', 'casoware-custom-choices' ),
				__( 'Details', 'casoware-custom-choices' ),
				__( 'For', 'casoware-custom-choices' ),
				__( 'Supplied', 'casoware-custom-choices' ),
				__( 'Build ID', 'casoware-custom-choices' ),
				__( 'Notes', 'casoware-custom-choices' ),
				__( 'Order revision', 'casoware-custom-choices' ),
				__( 'Units in each', 'casoware-custom-choices' ),
				__( 'Code', 'casoware-custom-choices' ),
				__( 'Instructions', 'casoware-custom-choices' ),
			)
		);

		foreach ( $sheets as $sheet ) {
			if ( $sheet instanceof Unlisted ) {
				yield self::row( array( $sheet->number, '', 0, '', '', '', '', '', '', $sheet->text(), '', ...self::NOTHING ) );
				continue;
			}

			$date  = $sheet->created?->date( 'Y-m-d' ) ?? '';
			$notes = array( implode( "\n", array( ...PickListText::correction( $sheet ), ...PickListText::open_refunds( $sheet ), ...$sheet->notes ) ), $sheet->revision ?? '' );

			$builds = array_column( $sheet->builds, null, 'id' );

			foreach ( $sheet->lines as $line ) {
				$build = $builds[ $line->build ] ?? null;
				$work  = null === $build ? self::NOTHING : self::work( $build, $line->path, array_column( array_filter( $sheet->lines, static fn( PickLine $other ): bool => $other->build === $build->id ), 'path' ) );

				yield self::row( array( $sheet->number, $date, ...self::cells( $sheet, $line ), ...$notes, ...$work ) );
			}

			if ( array() === $sheet->lines ) {
				yield self::row( array( $sheet->number, $date, 0, '', '', '', '', '', '', ...$notes, ...self::NOTHING ) );
			}
		}
	}

	/**
	 * @return list<string|int|float>
	 */
	private static function cells( OrderSheet $sheet, PickLine $line ): array {
		return array( $line->units, $line->sku, $line->name, implode( "\n", $line->details ), PickListText::purpose( $sheet, $line ), PickListText::supply( $line ), $line->build );
	}

	/**
	 * What the build sheet says about a part: units in each finished product, codes and instructions. What is about a
	 * part that is not on the list, such as a service, is at the first one of the build.
	 *
	 * @param list<string> $listed Paths of the parts of the build that are on the list.
	 * @return list<string|int|float>
	 */
	private static function work( Build $build, string $path, array $listed ): array {
		$codes        = array();
		$instructions = array();

		foreach ( $build->answers as $answer ) {
			$owner = Group::owner_of( $answer->path );

			if ( $owner !== $path && ( $path !== $listed[0] || in_array( $owner, $listed, true ) ) ) {
				continue;
			}

			// The file gets around more easily than a sheet.
			$text = static fn( array $texts ): string => "$answer->label: " . ( $answer->is_private ? __( 'private, see the build sheet', 'casoware-custom-choices' ) : implode( ', ', $texts ) );

			if ( array() !== $answer->codes ) {
				$codes[] = $text( $answer->codes );
			}

			if ( array() !== $answer->instructions ) {
				$instructions[] = $text( $answer->instructions );
			}
		}

		return array( $build->each[ $path ] ?? '', implode( "\n", $codes ), implode( "\n", $instructions ) );
	}

	/**
	 * @param list<string|int|float> $cells
	 */
	private static function row( array $cells ): string {
		return implode( ',', array_map( self::cell( ... ), $cells ) ) . "\r\n";
	}

	/** Numbers stay numbers. Every text is in quotes, and none of it runs. */
	private static function cell( string|int|float $value ): string {
		if ( ! is_string( $value ) ) {
			return (string) $value;
		}

		$text = wp_check_invalid_utf8( $value, true );

		return '"' . str_replace( '"', '""', (string) preg_replace( self::FORMULA, "$0'", $text ) ) . '"';
	}
}
