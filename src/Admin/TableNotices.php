<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Catalog\LibrarySearch;
use Casoware\CustomChoices\Engine\Definition\Scope;
use Casoware\CustomChoices\Engine\Definition\Target;
use Casoware\CustomChoices\Quote\TargetText;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\Definitions;
use Casoware\CustomChoices\Storage\DefinitionStatus;
use Casoware\CustomChoices\Storage\Repair;
use Casoware\CustomChoices\Storage\Schema;

/**
 * Tells staff on every screen that tables or definitions are missing, which products are not sold because of it, and
 * what to do. It looks again each time, so it goes away when a backup is back. The way out without a backup is here.
 */
final readonly class TableNotices {
	private const ACTION = 'cwchoice_give_up';

	/** Parameter of the page that is shown afterwards. */
	private const DONE = 'cwchoice_given_up';

	/** Targets in the list. */
	private const MOST = 50;

	public function __construct(
		private Repair $repair,
		private Definitions $definitions,
		private LibrarySearch $library,
	) {}

	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_filter( 'removable_query_args', static fn( mixed $names ): array => array( ...(array) $names, self::DONE ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'give_up' ) );
	}

	public function render(): void {
		if ( ! current_user_can( LibraryPage::CAPABILITY ) ) {
			return;
		}

		if ( ! Repair::is_needed() ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only says what was done.
			if ( isset( $_GET[ self::DONE ] ) ) {
				printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html__( 'The lost definitions were given up. Their products are sold without choices from now on.', 'casoware-custom-choices' ) );
			}

			return;
		}

		$this->repair->look();
		$broken = Repair::broken_tables();
		$lost   = $this->repair->lost();

		if ( array() === $broken && array() === $lost ) {
			return;
		}

		echo '<div class="notice notice-error cwchoice-tables">';

		if ( array() !== $broken ) {
			printf(
				'<p><strong>%s</strong> <code>%s</code></p><p>%s</p>',
				esc_html__( 'Tables of Casoware Custom Choices are missing or cannot be read:', 'casoware-custom-choices' ),
				implode( '</code>, <code>', array_map( esc_html( ... ), $broken ) ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped one by one.
				esc_html__( 'Usually the database user of the store is not allowed to create tables, or a table is damaged; whoever runs the database can change that. The plugin tries again every ten minutes, and at once when you deactivate and activate it. Until then, no definition can be written or published.', 'casoware-custom-choices' )
			);
		}

		if ( array() === $lost ) {
			printf( '<p>%s</p></div>', esc_html__( 'No product is off sale because of it.', 'casoware-custom-choices' ) );
			return;
		}

		printf(
			'<p><strong>%s</strong> %s</p><p>%s</p><p>%s</p><ul class="ul-disc"><li>%s <code>%s</code></li><li>%s</li><li>%s',
			esc_html__( 'Definitions of choices are missing in the database, so these products are off sale:', 'casoware-custom-choices' ),
			esc_html( $this->hosts( $lost ) ),
			esc_html__( 'Without their definitions nobody would be asked for the choices of these products. All other products are sold as usual.', 'casoware-custom-choices' ),
			esc_html__( 'What you can do:', 'casoware-custom-choices' ),
			esc_html__( 'Restore these tables from a backup of the database. The products are then sold again, and this notice goes away.', 'casoware-custom-choices' ),
			implode( '</code>, <code>', array_map( static fn( string $table ): string => esc_html( Database::table( $table ) ), Schema::CONTENT ) ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped one by one.
			esc_html__( 'Or publish the same definitions again, from the library or from an exported file.', 'casoware-custom-choices' ),
			esc_html__( 'Or, when the definitions are lost for good:', 'casoware-custom-choices' )
		);
		printf( '<form method="post" action="%s"><input type="hidden" name="action" value="%s">', esc_url( admin_url( 'admin-post.php' ) ), esc_attr( self::ACTION ) );
		wp_nonce_field( self::ACTION );
		printf(
			'<label><input type="checkbox" name="lost" value="1" required> %s</label> <button class="button">%s</button></form></li></ul></div>',
			esc_html__( 'The definitions are lost. Sell these products without choices.', 'casoware-custom-choices' ),
			esc_html__( 'Give them up', 'casoware-custom-choices' )
		);
	}

	public function give_up(): void {
		check_admin_referer( self::ACTION );

		if ( ! current_user_can( LibraryPage::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'casoware-custom-choices' ), 403 );
		}

		if ( isset( $_POST['lost'] ) ) {
			$this->repair->give_up(
				function ( string $key ): void {
					$stored = $this->definitions->find( $key );

					if ( DefinitionStatus::Published === $stored?->status ) {
						$this->definitions->pause( $key, $stored->lock_version );
					}
				}
			);
		}

		$back = wp_get_referer();
		$back = false === $back ? admin_url() : $back;
		wp_safe_redirect( isset( $_POST['lost'] ) ? add_query_arg( self::DONE, '1', $back ) : $back );
		exit;
	}

	/**
	 * For which products the definitions were, in words.
	 *
	 * @param array<string, Scope> $lost
	 */
	private function hosts( array $lost ): string {
		$targets  = array_merge( ...array_map( static fn( Scope $scope ): array => array( ...$scope->include, ...$scope->exclude ), array_values( $lost ) ) );
		$products = $this->library->product_names( array( ...array_column( $targets, 'product_id' ), ...array_column( $targets, 'variation_id' ) ) );
		$terms    = $this->library->term_names( array( ...array_column( $targets, 'category' ), ...array_column( $targets, 'tag' ) ) );
		$name     = static fn( Target $target ): string => TargetText::of( (object) get_object_vars( $target->to_data() ), $products, $terms );
		$texts    = array();

		foreach ( $lost as $scope ) {
			$included = array_map( $name, $scope->include );

			if ( array() !== $included && array() !== $scope->exclude ) {
				/* translators: 1: products, 2: products that are left out. */
				$included = array( sprintf( __( '%1$s (except %2$s)', 'casoware-custom-choices' ), implode( ', ', $included ), implode( ', ', array_map( $name, $scope->exclude ) ) ) );
			}

			array_push( $texts, ...$included );
		}

		$texts = array_values( array_unique( $texts ) );
		$shown = implode( ', ', array_slice( $texts, 0, self::MOST ) );
		$left  = count( $texts ) - self::MOST;

		/* translators: 1: names, 2: number of further ones. */
		return $left > 0 ? sprintf( __( '%1$s and %2$s more', 'casoware-custom-choices' ), $shown, number_format_i18n( $left ) ) : $shown;
	}
}
