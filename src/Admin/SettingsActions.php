<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Catalog\Lockdown;
use Casoware\CustomChoices\Fulfillment\OrderStatuses;
use Casoware\CustomChoices\Settings;

/** Carries out what the forms of the settings screen ask for, and goes back to it. */
final readonly class SettingsActions {
	private const ACTION = 'cwchoice_settings';

	private const OPERATIONS = array( 'save', 'lock', 'restore' );

	/** Seconds for products, after which the user presses the button again. */
	private const SECONDS = 10;

	/** In the address of the screen: what was done, to how many, how many are left and how many kept their status. */
	private const DONE = array( 'done', 'changed', 'left', 'kept' );

	public function __construct( private Lockdown $lockdown ) {}

	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_filter( 'removable_query_args', static fn( mixed $names ): array => array( ...(array) $names, ...self::DONE ) );
	}

	/** Start a form. handle() receives it. */
	public static function open( string $operation ): void {
		printf( '<form method="post" action="%s"><input type="hidden" name="action" value="%s"><input type="hidden" name="do" value="%s">', esc_url( admin_url( 'admin-post.php' ) ), esc_attr( self::ACTION ), esc_attr( $operation ) );
		wp_nonce_field( self::ACTION . "-$operation" );
	}

	public function handle(): void {
		$operation = self::text( 'do' );
		check_admin_referer( self::ACTION . "-$operation" );

		if ( ! in_array( $operation, self::OPERATIONS, true ) || ! ( 'save' === $operation ? current_user_can( LibraryPage::CAPABILITY ) : Lockdown::is_allowed() ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'casoware-custom-choices' ), 403 );
		}

		$done = 'save' === $operation ? $this->save() : $this->change( $operation );

		wp_safe_redirect( add_query_arg( array( 'done' => $operation ) + $done, SettingsPage::url() ) . ( 'save' === $operation ? '' : '#' . SettingsPage::SHUTDOWN ) );
		exit;
	}

	/** Print what the last operation did. */
	public static function message(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- Only shows it.
		$done                          = sanitize_key( wp_unslash( $_GET['done'] ?? '' ) );
		list( $changed, $left, $kept ) = array_map( static fn( string $name ): int => absint( $_GET[ $name ] ?? 0 ), array( 'changed', 'left', 'kept' ) );
		// phpcs:enable

		$lines = match ( $done ) {
			'save'    => array( __( 'The settings were saved.', 'casoware-custom-choices' ) ),
			/* translators: %s: number of products and variations. */
			'lock'    => array( sprintf( _n( '%s product was taken off sale.', '%s products were taken off sale.', $changed, 'casoware-custom-choices' ), number_format_i18n( $changed ) ) ),
			/* translators: %s: number of products and variations. */
			'restore' => array( sprintf( _n( '%s product has the status again that it had.', '%s products have the status again that they had.', $changed, 'casoware-custom-choices' ), number_format_i18n( $changed ) ) ),
			default   => array(),
		};

		if ( array() === $lines ) {
			return;
		}

		if ( $kept > 0 ) {
			/* translators: %s: number of products and variations. */
			$lines[] = sprintf( _n( '%s product was changed by somebody since and stays as it is.', '%s products were changed by somebody since and stay as they are.', $kept, 'casoware-custom-choices' ), number_format_i18n( $kept ) );
		}

		if ( $left > 0 ) {
			/* translators: %s: number of products and variations. */
			$lines[] = sprintf( _n( '%s product is left. Press the button again.', '%s products are left. Press the button again.', $left, 'casoware-custom-choices' ), number_format_i18n( $left ) );
		}

		printf( '<div class="notice notice-%s"><p>%s</p></div>', $left > 0 ? 'warning' : 'success', implode( '<br>', array_map( esc_html( ... ), $lines ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped line by line.
	}

	/**
	 * @return array{}
	 */
	private function save(): array {
		$statuses = Settings::texts( wp_unslash( $_POST['statuses'] ?? array() ) ); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- handle() checked the nonce; only known statuses are kept.

		( new Settings(
			'1' === self::text( 'paused' ),
			Settings::level( self::text( 'log' ) ),
			Settings::days( self::text( 'days' ) ),
			'1' === self::text( 'delete' ),
			array_values( array_intersect( array_keys( OrderStatuses::all() ), $statuses ) )
		) )->save();

		return array();
	}

	/**
	 * @return array<string, int>
	 */
	private function change( string $operation ): array {
		$start = hrtime( true );
		$done  = null;

		do {
			$step = 'lock' === $operation ? $this->lockdown->lock() : $this->lockdown->restore();
			$done = $done?->and( $step ) ?? $step;
		} while ( $step->left > 0 && $step->has_progress() && hrtime( true ) - $start < self::SECONDS * 1e9 );

		return array(
			'changed' => $done->changed,
			'left'    => $done->left,
			'kept'    => count( $done->kept ),
		);
	}

	private static function text( string $name ): string {
		$value = $_POST[ $name ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- handle() checks the nonce; sanitized below.

		return is_string( $value ) ? sanitize_text_field( wp_unslash( $value ) ) : '';
	}
}
