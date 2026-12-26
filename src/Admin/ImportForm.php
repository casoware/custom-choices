<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Import\Problem;

/** What both parts of the import screen print: forms, messages and states. */
final class ImportForm {
	/** Address of the handler in admin-post.php, and part of every nonce. */
	public const ACTION = 'cwchoice_import';

	/** Name of the last field. PHP drops the end of a form that has too many fields. */
	public const END = 'cwchoice_end';

	private const MESSAGE = 'cwchoice_import_says_';

	/** Start a form. ImportActions::handle() receives it. */
	public static function open( string $operation, int $host_id = 0, bool $has_file = false ): void {
		printf(
			'<form method="post" action="%s"%s><input type="hidden" name="action" value="%s"><input type="hidden" name="do" value="%s"><input type="hidden" name="host" value="%d">',
			esc_url( admin_url( 'admin-post.php' ) ),
			$has_file ? ' enctype="multipart/form-data"' : '',
			esc_attr( self::ACTION ),
			esc_attr( $operation ),
			(int) $host_id
		);
		wp_nonce_field( self::nonce( $operation, $host_id ), '_wpnonce', false );
	}

	public static function close(): void {
		printf( '<input type="hidden" name="%s" value="1"></form>', esc_attr( self::END ) );
	}

	public static function nonce( string $operation, int $host_id ): string {
		return self::ACTION . "-$operation-$host_id";
	}

	/**
	 * Keep a message for the next page that the user sees.
	 *
	 * @param string       $type  `success`, `warning` or `error`.
	 * @param list<string> $lines Plain text.
	 */
	public static function say( string $type, array $lines ): void {
		set_transient( self::MESSAGE . get_current_user_id(), array( $type, array_values( array_unique( $lines ) ) ), HOUR_IN_SECONDS );
	}

	/** Print what the last operation has to say, once. */
	public static function message(): void {
		$message = get_transient( self::MESSAGE . get_current_user_id() );

		if ( ! is_array( $message ) ) {
			return;
		}

		delete_transient( self::MESSAGE . get_current_user_id() );
		list( $type, $lines ) = $message;

		printf( '<div class="notice notice-%s inline" role="%s">', esc_attr( $type ), 'success' === $type ? 'status' : 'alert' );

		foreach ( $lines as $line ) {
			printf( '<p>%s</p>', esc_html( $line ) );
		}

		echo '</div>';
	}

	/**
	 * @param list<Problem>         $problems
	 * @param array<string, string> $names    What a problem is about, by its path.
	 */
	public static function problems( array $problems, array $names = array() ): void {
		if ( array() === $problems ) {
			return;
		}

		echo '<ul class="cwchoice-problems">';

		foreach ( $problems as $problem ) {
			$name = $names[ $problem->path ] ?? '';

			printf(
				'<li class="is-%s">%s%s</li>',
				$problem->is_blocking ? 'blocking' : 'note',
				'' === $name ? '' : '<strong>' . esc_html( $name ) . '</strong> ',
				esc_html( ImportText::problem( $problem ) )
			);
		}

		echo '</ul>';
	}

	/** Where to repair a product: its form, the one of its variable product, or the trash. */
	public static function repair( ?int $product_id ): void {
		$family  = null !== $product_id && 'product_variation' === get_post_type( $product_id ) ? (int) wp_get_post_parent_id( $product_id ) : (int) $product_id;
		$is_gone = 'trash' === get_post_status( $family );
		$link    = 0 === $family ? '' : ( $is_gone ? admin_url( 'edit.php?post_type=product&post_status=trash' ) : (string) get_edit_post_link( $family ) );

		if ( '' !== $link ) {
			$created = absint( $_GET['created'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification -- Only marks a link.
			printf(
				' <a href="%s" target="_blank"%s>%s<span class="screen-reader-text"> %s</span></a>',
				esc_url( $link ),
				$created === $product_id ? ' data-cwchoice-created' : '',
				$is_gone ? esc_html__( 'Open the trash', 'casoware-custom-choices' ) : esc_html__( 'Edit the product', 'casoware-custom-choices' ),
				esc_html__( '(opens in a new tab)', 'casoware-custom-choices' )
			);
		}
	}

	public static function badge( string $text, string $tone ): void {
		printf( '<span class="cwchoice-badge is-%s">%s</span>', esc_attr( $tone ), esc_html( $text ) );
	}

	/** An amount of the shop in its smallest unit, as text. */
	public static function money( ?int $minor ): string {
		return null === $minor ? '–' : html_entity_decode( wp_strip_all_tags( wc_price( $minor / 10 ** wc_get_price_decimals() ) ), ENT_QUOTES, 'UTF-8' );
	}
}
