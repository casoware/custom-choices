<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Cart\AnswerText;
use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Fulfillment\Build;
use Casoware\CustomChoices\Fulfillment\BuildAnswer;
use Casoware\CustomChoices\Fulfillment\OrderSheet;
use Casoware\CustomChoices\Fulfillment\PickLine;
use Casoware\CustomChoices\Fulfillment\Total;
use Casoware\CustomChoices\Fulfillment\Units;
use Casoware\CustomChoices\Naming;
use Casoware\CustomChoices\Order\Completeness;

/**
 * Prints what is on paper afterwards: the total, a pick list for each order and a sheet for each build.
 *
 * Every table repeats its first rows on each sheet of paper. The first of them, which the screen does not show, names
 * the order, because sheets get mixed up on a bench.
 */
final class PickListSheets {
	/**
	 * @param list<OrderSheet> $sheets
	 * @param string           $show   As in PickListRequest.
	 */
	public static function render( array $sheets, string $show ): void {
		$is_total = PickListRequest::TOTALS === $show;

		if ( $is_total || ( count( $sheets ) > 1 && PickListRequest::BUILD !== $show ) ) {
			self::total( $sheets, $is_total );
		}

		if ( $is_total ) {
			return;
		}

		if ( PickListRequest::BUILD === $show ) {
			$without = array_filter( $sheets, static fn( OrderSheet $sheet ): bool => array() === $sheet->builds && array() === self::incomplete( $sheet ) );

			if ( array() !== $without ) {
				/* translators: %s: list of order numbers. */
				printf( '<p>%s</p>', esc_html( sprintf( __( 'Without a configured product: %s', 'casoware-custom-choices' ), self::numbers( $without ) ) ) );
			}
		}

		foreach ( $sheets as $sheet ) {
			if ( PickListRequest::BUILD !== $show ) {
				self::order( $sheet );
			}

			foreach ( PickListRequest::PICK === $show ? array() : $sheet->builds as $build ) {
				self::build( $sheet, $build );
			}

			foreach ( PickListRequest::PICK === $show ? array() : self::incomplete( $sheet ) as $line ) {
				self::unknown_build( $sheet, $line );
			}
		}
	}

	/**
	 * @param list<OrderSheet> $sheets
	 * @param bool             $is_alone Whether the notes of the orders are nowhere else.
	 */
	private static function total( array $sheets, bool $is_alone ): void {
		$noted = array_filter( $sheets, static fn( OrderSheet $sheet ): bool => array() !== $sheet->notes || array() !== PickListText::open_refunds( $sheet ) || PickListText::is_corrected( $sheet ) );
		$title = sprintf(
			/* translators: %d: number of orders. */
			_n( 'Total of %d order', 'Total of %d orders', count( $sheets ), 'casoware-custom-choices' ),
			count( $sheets )
		);

		printf( '<section class="cwchoice-sheet cwchoice-total"><h2>%s</h2>', esc_html( $title ) );

		if ( $is_alone && array() !== $noted ) {
			/* translators: %s: list of order numbers. */
			self::notes( array( sprintf( __( 'Something is to be noted for these orders, see their pick lists: %s', 'casoware-custom-choices' ), self::numbers( $noted ) ) ) );
		}

		self::open_table( $title, array( __( 'Units', 'casoware-custom-choices' ), __( 'SKU', 'casoware-custom-choices' ), __( 'Product', 'casoware-custom-choices' ), __( 'Orders', 'casoware-custom-choices' ) ), 'totals' );

		foreach ( Total::of( $sheets ) as $total ) {
			$orders = array();

			foreach ( $total->orders as $number => $units ) {
				$orders[] = "#$number\u{a0}×\u{a0}" . Units::text( $units );
			}

			self::row( array( self::box( $total->units ), self::sku( $total->line ), self::product( $total->line ), esc_html( implode( ', ', $orders ) ) ) );
		}

		echo '</tbody></table></section>';
	}

	private static function order( OrderSheet $sheet ): void {
		$title = PickListText::order( $sheet );

		echo '<section class="cwchoice-sheet cwchoice-order">';
		printf( '<header><h2>%s</h2><p>%s</p></header>', esc_html( $title ), esc_html( self::facts( $sheet ) ) );
		self::correction( PickListText::correction( $sheet ) );
		self::notes( array( ...PickListText::open_refunds( $sheet ), ...$sheet->notes ) );

		if ( array() !== $sheet->lines ) {
			self::open_table( self::heading( $sheet, $title ), array( __( 'Units', 'casoware-custom-choices' ), __( 'SKU', 'casoware-custom-choices' ), __( 'Product', 'casoware-custom-choices' ), __( 'For', 'casoware-custom-choices' ) ) );

			foreach ( $sheet->lines as $line ) {
				self::row( array( self::box( $line->units ), self::sku( $line ), self::product( $line ), self::lines( array( PickListText::purpose( $sheet, $line ), PickListText::supply( $line ) ) ) ) );
			}

			echo '</tbody></table>';
		}

		echo '</section>';
	}

	private static function build( OrderSheet $sheet, Build $build ): void {
		$position = PickListText::build( $sheet, $build->id );
		$order    = PickListText::order( $sheet );
		$title    = self::heading( $sheet, implode( ', ', array_filter( array( $order, $position, $build->name ) ) ) );
		$facts    = array(
			__( 'Units to build', 'casoware-custom-choices' ) => Units::text( $build->quantity ),
			__( 'Order', 'casoware-custom-choices' )    => implode( ', ', array_filter( array( "#$sheet->number", self::date( $sheet ), $position ) ) ),
			__( 'Order revision', 'casoware-custom-choices' ) => (string) $sheet->revision,
			__( 'Build ID', 'casoware-custom-choices' ) => $build->id,
			__( 'Choices', 'casoware-custom-choices' )  => Naming::revisions( $build->definition ),
			// Labels are in the language of the customer, which is not always the one of the workshop.
			__( 'Language', 'casoware-custom-choices' ) => get_locale() === $build->locale ? '' : $build->locale,
		);

		printf( '<section class="cwchoice-sheet cwchoice-build"><header><h2>%s</h2></header><dl>', esc_html( sprintf( /* translators: %s: name of a product. */ __( 'Build sheet: %s', 'casoware-custom-choices' ), $build->name ) ) );

		foreach ( array_filter( $facts, static fn( string $fact ): bool => '' !== $fact ) as $name => $fact ) {
			printf( '<div><dt>%s</dt><dd>%s</dd></div>', esc_html( $name ), esc_html( $fact ) );
		}

		echo '</dl>';
		self::correction( PickListText::correction( $sheet, $build->id ) );
		$is_idle = self::is_idle( $build );
		self::notes(
			array(
				...( $is_idle ? array( __( 'Nothing is to be built: the main product was refunded or taken out of the order. What the customer still gets of its parts is on the pick list.', 'casoware-custom-choices' ) ) : array() ),
				...PickListText::open_refunds( $sheet, $build->id ),
				...$build->notes,
			)
		);

		if ( ! $is_idle ) {
			self::parts( $title, $build );
		}

		if ( array() !== $build->answers ) {
			self::answers( $title, $build->answers );
		}

		echo '</section>';
	}

	/** Whether parts are left without a main product. When nothing at all is left, the notes of the build say so. */
	private static function is_idle( Build $build ): bool {
		return $build->is_known && 0 === $build->quantity && array() !== array_filter( $build->parts, static fn( PickLine $part ): bool => $part->units > 0 );
	}

	/**
	 * Products that came into the order without the parts that they need.
	 *
	 * @return list<PickLine>
	 */
	private static function incomplete( OrderSheet $sheet ): array {
		return array_values( array_filter( $sheet->lines, static fn( PickLine $line ): bool => $line->lacks_parts ) );
	}

	/** In place of a build sheet that nobody can write, so that the workshop asks and does not wait. */
	private static function unknown_build( OrderSheet $sheet, PickLine $line ): void {
		/* translators: %s: name of a product. */
		printf( '<section class="cwchoice-sheet cwchoice-build"><header><h2>%s</h2></header><dl>', esc_html( sprintf( __( 'Build sheet: %s', 'casoware-custom-choices' ), $line->name ) ) );

		foreach ( array(
			__( 'Units to build', 'casoware-custom-choices' ) => Units::text( $line->units ),
			__( 'Order', 'casoware-custom-choices' ) => implode( ', ', array_filter( array( "#$sheet->number", self::date( $sheet ) ) ) ),
		) as $name => $fact ) {
			printf( '<div><dt>%s</dt><dd>%s</dd></div>', esc_html( $name ), esc_html( $fact ) );
		}

		echo '</dl>';
		self::notes( array( Completeness::text(), __( 'Do not build this before somebody has asked the customer.', 'casoware-custom-choices' ) ) );
		echo '</section>';
	}

	private static function parts( string $title, Build $build ): void {
		self::open_table( $title, array( __( 'Units', 'casoware-custom-choices' ), __( 'SKU', 'casoware-custom-choices' ), __( 'Part', 'casoware-custom-choices' ), __( 'Role', 'casoware-custom-choices' ) ) );

		foreach ( $build->parts as $part ) {
			$is_host = Group::HOST === $part->path;
			$each    = $build->each[ $part->path ] ?? null;
			$share   = match ( true ) {
				// With a single product there is nothing to divide.
				$is_host || ! $build->is_known || ( 1 === $build->quantity && ( null === $each || $each === $part->units ) ) => '',
				/* translators: %s: number of units in every finished product. */
				null !== $each => sprintf( __( '%s each', 'casoware-custom-choices' ), Units::text( $each ) ),
				/* translators: below a number of units: they do not grow with the number of finished products. */
				default        => __( 'once', 'casoware-custom-choices' ),
			};
			/* translators: %s: length, width and height of a product, with their unit. */
			$size = '' === $part->size ? '' : sprintf( __( 'Size in the shop: %s', 'casoware-custom-choices' ), $part->size );

			self::row(
				array(
					self::box( $part->units ) . ( '' === $share ? '' : '<br><small>' . esc_html( $share ) . '</small>' ),
					self::sku( $part ),
					self::product( $part, $size ),
					self::lines( array( $is_host ? __( 'Main product', 'casoware-custom-choices' ) : PickListText::place( $part ), PickListText::supply( $part ) ) ),
				)
			);
		}

		echo '</tbody></table>';
	}

	/**
	 * Columns that would be empty are left out.
	 *
	 * @param list<BuildAnswer> $answers
	 */
	private static function answers( string $title, array $answers ): void {
		$extras = array_filter(
			array(
				__( 'Code', 'casoware-custom-choices' ) => array_column( $answers, 'codes' ),
				__( 'Instructions', 'casoware-custom-choices' ) => array_column( $answers, 'instructions' ),
			),
			static fn( array $texts ): bool => array() !== array_filter( $texts )
		);

		self::open_table( $title, array( __( 'Question', 'casoware-custom-choices' ), __( 'Answer', 'casoware-custom-choices' ), ...array_keys( $extras ) ), 'answers' );

		foreach ( $answers as $index => $answer ) {
			$notes = array_filter( array( $answer->about, $answer->is_private ? __( 'private', 'casoware-custom-choices' ) : '' ) );

			self::row(
				array(
					esc_html( $answer->label ) . ( array() === $notes ? '' : ' <small>(' . esc_html( implode( ', ', $notes ) ) . ')</small>' ),
					$answer->is_answered ? '<strong>' . nl2br( esc_html( AnswerText::literal( $answer->text ) ) ) . '</strong>' : '<em>' . ( $answer->is_erased ? esc_html__( 'removed', 'casoware-custom-choices' ) : esc_html__( 'not answered', 'casoware-custom-choices' ) ) . '</em>',
					...array_values( array_map( static fn( array $texts ): string => self::lines( $texts[ $index ] ), $extras ) ),
				)
			);
		}

		echo '</tbody></table>';
	}

	/**
	 * @param string       $title For the row that only paper has.
	 * @param list<string> $names Of the columns.
	 * @param string       $kind  `goods`, `totals` or `answers`.
	 */
	private static function open_table( string $title, array $names, string $kind = 'goods' ): void {
		printf( '<table class="cwchoice-%s"><colgroup>', esc_attr( $kind ) );

		// Their widths count: on paper the first row has a single cell.
		foreach ( $names as $name ) {
			echo '<col>';
		}

		printf( '</colgroup><thead><tr class="cwchoice-again" aria-hidden="true"><td colspan="%d">%s</td></tr><tr>', count( $names ), esc_html( $title ) );

		foreach ( $names as $name ) {
			printf( '<th scope="col">%s</th>', esc_html( $name ) );
		}

		echo '</tr></thead><tbody>';
	}

	/**
	 * @param list<string> $cells Escaped.
	 */
	private static function row( array $cells ): void {
		echo '<tr><td>' . implode( '</td><td>', $cells ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped where it was made.
	}

	/** Units, with a box to tick off by hand. */
	private static function box( int|float $units ): string {
		return '<span class="cwchoice-units"><span class="cwchoice-box" aria-hidden="true"></span><strong>' . esc_html( Units::text( $units ) ) . '</strong></span>';
	}

	private static function sku( PickLine $line ): string {
		return '' === $line->sku ? '<em>' . esc_html__( 'none', 'casoware-custom-choices' ) . '</em>' : esc_html( $line->sku );
	}

	private static function product( PickLine $line, string $more = '' ): string {
		$details = array_filter( array( ...$line->details, $more ) );

		return esc_html( $line->name ) . ( array() === $details ? '' : '<br><small>' . self::lines( $details ) . '</small>' );
	}

	/**
	 * @param array<string> $texts
	 */
	private static function lines( array $texts ): string {
		return implode( '<br>', array_map( esc_html( ... ), array_filter( $texts, static fn( string $text ): bool => '' !== $text ) ) );
	}

	/**
	 * @param list<string> $notes
	 */
	private static function notes( array $notes ): void {
		if ( array() === $notes ) {
			return;
		}

		printf( '<ul class="cwchoice-notes" aria-label="%s">', esc_attr__( 'Notes', 'casoware-custom-choices' ) );

		foreach ( $notes as $note ) {
			printf( '<li>%s</li>', esc_html( $note ) );
		}

		echo '</ul>';
	}

	/**
	 * @param list<string> $texts The first one is the heading.
	 */
	private static function correction( array $texts ): void {
		if ( array() === $texts ) {
			return;
		}

		printf( '<div class="cwchoice-notes cwchoice-correction"><p><strong>%s</strong></p>', esc_html( $texts[0] ) );

		foreach ( array_slice( $texts, 1 ) as $text ) {
			printf( '<p>%s</p>', esc_html( $text ) );
		}

		echo '</div>';
	}

	/** What each sheet of paper repeats. */
	private static function heading( OrderSheet $sheet, string $title ): string {
		return implode( ', ', array_filter( array( $title, PickListText::revision( $sheet ) ) ) );
	}

	private static function facts( OrderSheet $sheet ): string {
		return implode( ', ', array_filter( array( self::date( $sheet ), wc_get_order_status_name( $sheet->status ), PickListText::revision( $sheet ) ) ) );
	}

	private static function date( OrderSheet $sheet ): string {
		return null === $sheet->created ? '' : wc_format_datetime( $sheet->created );
	}

	/**
	 * @param array<OrderSheet> $sheets
	 */
	private static function numbers( array $sheets ): string {
		return '#' . implode( ', #', array_column( $sheets, 'number' ) );
	}
}
