<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

/**
 * The menu "Casoware" directly above WooCommerce, which the plugins of Casoware share: whichever loads first creates it.
 * Each of them has one entry below it. Its other screens have none; they are reached by links and keep their addresses,
 * and the entry is marked while one of them is open.
 */
final class CasowareMenu {
	public const SLUG = 'casoware';

	/** Directly above WooCommerce, which is at 55.5. */
	private const POSITION = 55.4;

	/** The symbol of docs/assets/casoware/casoware-symbol.svg in one color, which WordPress replaces with its own. */
	private const ICON = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><g fill="black">'
		. '<path fill-rule="evenodd" d="M18.5 0H81.5A18.5 18.5 0 0 1 100 18.5V81.5A18.5 18.5 0 0 1 81.5 100H18.5A18.5 18.5 0 0 1 0 81.5V18.5A18.5 18.5 0 0 1 18.5 0ZM18.5 9H81.5A9.5 9.5 0 0 1 91 18.5V81.5A9.5 9.5 0 0 1 81.5 91H18.5A9.5 9.5 0 0 1 9 81.5V18.5A9.5 9.5 0 0 1 18.5 9Z"/>'
		. '<rect x="8" y="45" width="15" height="10"/><rect x="45" y="77" width="10" height="15"/>'
		. '<path d="M69.80 30.20A28 28 0 1 0 69.80 69.80L58.49 58.49A12 12 0 1 1 58.49 41.51Z"/>'
		. '</g></svg>';

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add' ), 9 );
		add_action( 'admin_menu', array( $this, 'remove_empty' ), 999 );
	}

	public function add(): void {
		if ( isset( $GLOBALS['admin_page_hooks'][ self::SLUG ] ) ) {
			return;
		}

		$icon = 'data:image/svg+xml;base64,' . base64_encode( self::ICON ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- WordPress takes a drawn menu icon in this form only.

		add_menu_page( 'Casoware', 'Casoware', 'manage_woocommerce', self::SLUG, '', $icon, self::POSITION ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Of WooCommerce.
	}

	/** Once every plugin has added what the user may open. Without any of it the menu would lead nowhere. */
	public function remove_empty(): void {
		if ( empty( $GLOBALS['submenu'][ self::SLUG ] ) ) {
			remove_menu_page( self::SLUG );
		}
	}

	/**
	 * The one entry of this plugin.
	 *
	 * @return string Name of the screen, or nothing for who may not open it.
	 */
	public static function entry( string $title, string $capability, string $slug, callable $render ): string {
		$screen = (string) add_submenu_page( self::SLUG, $title, __( 'Custom Choices', 'casoware-custom-choices' ), $capability, $slug, $render, 3 );

		// WordPress has put the menu itself in front, as an entry that leads nowhere.
		remove_submenu_page( self::SLUG, self::SLUG );

		return $screen;
	}

	/**
	 * A screen without an entry of its own, behind the one of the library.
	 *
	 * @return string Name of the screen, or nothing for who may not open it.
	 */
	public static function hidden( string $title, string $capability, string $slug, callable $render ): string {
		$screen = (string) add_submenu_page( self::SLUG, $title, $title, $capability, $slug, $render );

		if ( '' === $screen ) {
			return '';
		}

		// WordPress has to know the screen until it has let the user in.
		add_action(
			'admin_head',
			static function () use ( $slug ): void {
				remove_submenu_page( self::SLUG, $slug );
			}
		);
		add_filter( 'submenu_file', static fn( mixed $file ): mixed => get_current_screen()?->id === $screen ? LibraryPage::SLUG : $file );

		return $screen;
	}
}
