<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Catalog\BrokenDefinition;
use Casoware\CustomChoices\Catalog\LibrarySearch;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Naming;
use Casoware\CustomChoices\Quote\TargetText;
use stdClass;
use WP_Post;

/**
 * Tells staff which published definitions a changed product has broken: in a notice above the products and the library,
 * and beside the name of the product in the list, where a quick edit shows it at once. Both go away with the repair.
 */
final readonly class ProductNotices {
	/** Products named for one definition. */
	private const MOST_PROBLEMS = 5;

	public function __construct(
		private ProductWatch $watch,
		private LibrarySearch $library,
	) {}

	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_filter( 'display_post_states', array( $this, 'mark' ), 10, 2 );
	}

	public function render(): void {
		$screens = array( 'edit-product', 'product', 'woocommerce_page_' . LibraryPage::SLUG );

		if ( ! in_array( get_current_screen()?->id, $screens, true ) || ! self::is_for_user() ) {
			return;
		}

		$broken = $this->watch->broken();

		if ( array() === $broken ) {
			return;
		}

		$targets  = array_merge( ...array_column( $broken, 'targets' ) );
		$problems = array_merge( ...array_column( $broken, 'problems' ) );
		$names    = $this->library->product_names( array( ...array_column( $problems, 'product_id' ), ...array_column( $targets, 'productId' ), ...array_column( $targets, 'variationId' ) ) );
		$terms    = $this->library->term_names( array( ...array_column( $targets, 'category' ), ...array_column( $targets, 'tag' ) ) );

		printf(
			'<div class="notice notice-warning"><p><strong>%s</strong> %s</p><ul class="ul-disc">',
			esc_html__( 'Published choices need products that no longer fit.', 'casoware-custom-choices' ),
			esc_html__( 'Shoppers cannot choose them. Where such a part is required, the main product cannot be bought.', 'casoware-custom-choices' )
		);

		foreach ( $broken as $definition ) {
			echo '<li>';
			self::render_definition( $definition, $names, $terms );
			echo '</li>';
		}

		echo '</ul></div>';
	}

	/**
	 * @param mixed $states Notes beside the name of a product in the list.
	 */
	public function mark( mixed $states, mixed $post ): mixed {
		if ( ! is_array( $states ) || ! $post instanceof WP_Post || 'product' !== $post->post_type || ! self::is_for_user() ) {
			return $states;
		}

		foreach ( $this->watch->broken() as $definition ) {
			foreach ( $definition->problems as $problem ) {
				if ( in_array( $post->ID, array( $problem->product_id, (int) wp_get_post_parent_id( $problem->product_id ) ), true ) ) {
					$states['cwchoice_broken'] = esc_html__( 'Breaks published choices', 'casoware-custom-choices' );
				}
			}
		}

		return $states;
	}

	/**
	 * @param array<int, string> $names Of products.
	 * @param array<int, string> $terms Of categories and tags.
	 */
	private static function render_definition( BrokenDefinition $definition, array $names, array $terms ): void {
		$title = Naming::definition( $definition->title, $definition->key );
		$hosts = implode( ', ', array_map( static fn( stdClass $target ): string => TargetText::of( $target, $names, $terms ), $definition->targets ) );

		if ( current_user_can( LibraryPage::CAPABILITY ) ) {
			printf( '<a href="%s">%s</a>', esc_url( admin_url( 'admin.php?page=' . LibraryPage::SLUG . '&definition=' . rawurlencode( $definition->key ) ) ), esc_html( $title ) );
		} else {
			echo esc_html( $title );
		}

		/* translators: %s: names of products and categories. */
		echo ' ', esc_html( sprintf( __( '(on: %s)', 'casoware-custom-choices' ), $hosts ) ), '<ul class="ul-disc">';

		foreach ( array_slice( $definition->problems, 0, self::MOST_PROBLEMS ) as $problem ) {
			$id     = $problem->product_id;
			$edited = 'product_variation' === get_post_type( $id ) ? (int) wp_get_post_parent_id( $id ) : $id;
			$link   = (string) get_edit_post_link( $edited );
			$name   = $names[ $id ] ?? TargetText::missing( $id );

			echo '<li>', '' === $link ? esc_html( $name ) : sprintf( '<a href="%s">%s</a>', esc_url( $link ), esc_html( $name ) ), ': ', esc_html( self::reason( $problem->issue->error ) ), '</li>';
		}

		$more = count( $definition->problems ) - self::MOST_PROBLEMS;

		if ( $more > 0 ) {
			/* translators: %d: number of further products in a list. */
			echo '<li>', esc_html( sprintf( _n( 'and %d more', 'and %d more', $more, 'casoware-custom-choices' ), $more ) ), '</li>';
		}

		echo '</ul>';
	}

	/** Why a product does not fit, in the words that come after its name. */
	public static function reason( IssueCode $problem ): string {
		return match ( $problem ) {
			/* translators: Comes after the name of a product and a colon, like the texts below it. */
			IssueCode::NotAComponent       => __( 'it is not approved as a part. Change its sales channels.', 'casoware-custom-choices' ),
			IssueCode::ComponentOnlyDetach => __( 'it is offered as an item of its own, and is not sold on its own.', 'casoware-custom-choices' ),
			IssueCode::MissingPrice        => __( 'it has no price.', 'casoware-custom-choices' ),
			IssueCode::MissingSku          => __( 'it has no SKU, or another product has the same one.', 'casoware-custom-choices' ),
			IssueCode::ProductUnavailable  => __( 'it is gone or not published.', 'casoware-custom-choices' ),
			default                        => __( 'its attributes are not the ones in the definition.', 'casoware-custom-choices' ),
		};
	}

	private static function is_for_user(): bool {
		return current_user_can( LibraryPage::CAPABILITY ) || current_user_can( 'edit_products' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Of WooCommerce.
	}
}
