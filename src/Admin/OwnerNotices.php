<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Catalog\LibrarySearch;
use Casoware\CustomChoices\Catalog\OwnerConflicts;
use Casoware\CustomChoices\Quote\TargetText;
use WP_Post;
use WP_Query;

/**
 * Tells staff which products nobody can buy, because they have choices and another plugin charges for options as well:
 * in a notice above the products and the library, and beside the name of the product in the list. Both go away when one
 * of the two is gone.
 */
final class OwnerNotices {
	/** @var list<int>|null */
	private ?array $open = null;

	public function __construct(
		private readonly OwnerConflicts $conflicts,
		private readonly LibrarySearch $library,
	) {}

	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_filter( 'display_post_states', array( $this, 'mark' ), 10, 2 );
	}

	public function render(): void {
		$open = $this->open();

		if ( array() === $open ) {
			return;
		}

		$names = $this->library->product_names( $open );
		$links = array_map(
			static function ( int $id ) use ( $names ): string {
				$link = (string) get_edit_post_link( $id );
				$name = $names[ $id ] ?? TargetText::missing( $id );

				return '' === $link ? esc_html( $name ) : sprintf( '<a href="%s">%s</a>', esc_url( $link ), esc_html( $name ) );
			},
			array_slice( $open, 0, OwnerConflicts::MOST )
		);

		printf(
			'<div class="notice notice-error cwchoice-owned"><p><strong>%s</strong> %s</p><p>%s</p><p>%s</p></div>',
			esc_html__( 'Nobody can buy these products.', 'casoware-custom-choices' ),
			esc_html__( 'They have choices, and another plugin charges for options of them as well. Carts with them cannot be paid for.', 'casoware-custom-choices' ),
			implode( ', ', $links ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			sprintf(
				/* translators: 1: opening tag of a link to the import, 2: closing tag. */
				esc_html__( '%1$sImport the dropdowns%2$s, remove them in the other plugin, or exclude the product from the definition. After that the products are sold again, and the carts can be paid for.', 'casoware-custom-choices' ),
				current_user_can( LibraryPage::CAPABILITY ) ? '<a href="' . esc_url( ImportPage::url() ) . '">' : '',
				current_user_can( LibraryPage::CAPABILITY ) ? '</a>' : ''
			)
		);
	}

	/**
	 * @param mixed $states Notes beside the name of a product in the list.
	 */
	public function mark( mixed $states, mixed $post ): mixed {
		if ( is_array( $states ) && $post instanceof WP_Post && 'product' === $post->post_type && in_array( $post->ID, $this->open(), true ) ) {
			$states['cwchoice_owned'] = esc_html__( 'Has the options of two plugins', 'casoware-custom-choices' );
		}

		return $states;
	}

	/**
	 * The products that shoppers were refused, and those on the screen.
	 *
	 * @return list<int>
	 */
	private function open(): array {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen()?->id : null;

		if ( ! in_array( $screen, array( 'edit-product', 'product', 'woocommerce_page_' . LibraryPage::SLUG ), true ) || ! ( current_user_can( LibraryPage::CAPABILITY ) || current_user_can( 'edit_products' ) ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Of WooCommerce.
			return array();
		}

		return $this->open ??= $this->conflicts->open( self::shown( $screen ) );
	}

	/**
	 * @return list<int>
	 */
	private static function shown( string $screen ): array {
		$query = $GLOBALS['wp_query'] ?? null;
		$posts = match ( $screen ) {
			'edit-product' => $query instanceof WP_Query ? $query->posts : array(),
			'product'      => array( get_post() ),
			default        => array(),
		};

		return array_values( array_unique( array_map( static fn( WP_Post $post ): int => $post->ID, array_filter( $posts ?? array(), static fn( mixed $post ): bool => $post instanceof WP_Post && 'product' === $post->post_type ) ) ) );
	}
}
