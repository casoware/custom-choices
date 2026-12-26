<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Import\HostState;
use Casoware\CustomChoices\Import\Importer;
use Casoware\CustomChoices\Import\ImportPlan;
use Casoware\CustomChoices\Import\PlannedHost;
use Casoware\CustomChoices\Import\Problem;
use Casoware\CustomChoices\Import\Source;
use Casoware\CustomChoices\Import\SourceGroup;

/**
 * The source of an import, what is known about it, and its products.
 *
 * @phpstan-import-type Said from ImportMany
 */
final readonly class ImportList {
	private const PER_PAGE = 20;

	public function __construct( private Importer $importer ) {}

	public function render( int $page ): void {
		$ids    = $this->importer->ids();
		$pages  = max( 1, (int) ceil( count( $ids ) / self::PER_PAGE ) );
		$page   = min( $page, $pages );
		$some   = array_slice( $ids, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE );
		$states = $this->importer->states( $ids );
		// A plan takes time. Of the products on other pages it is made only while there are few that are not live.
		$others = array_diff( array_keys( array_filter( $states, static fn( HostState $state ): bool => ! $state->is_switched() ) ), $some );
		$plan   = $this->importer->plan( count( $others ) > self::PER_PAGE ? $some : array( ...$some, ...$others ) );
		$hold   = ImportPlan::scope_problems( $plan->scope, $plan->global_count );
		$steps  = array_map( static fn( HostState $state ): ImportSteps => ImportSteps::of( $state, $plan->host( $state->record->host_id ), $hold ), $states );

		printf( '<h1>%s</h1><p class="cwchoice-lead"><a href="%s">%s</a></p>', esc_html__( 'Import dropdowns', 'casoware-custom-choices' ), esc_url( admin_url( 'admin.php?page=' . LibraryPage::SLUG ) ), esc_html__( 'Back to Custom Choices', 'casoware-custom-choices' ) );
		printf( '<p>%s</p>', esc_html__( 'Dropdowns that products keep in the field _product_addons become new options in Custom Choices.', 'casoware-custom-choices' ) );
		ImportForm::message();

		echo '<div class="cwchoice-columns">';
		$this->render_source( $plan );
		$this->render_scope( $plan );
		echo '</div>';

		printf( '<h2 id="cwchoice-products">%s</h2>', esc_html__( 'Products', 'casoware-custom-choices' ) );

		if ( array() === $ids ) {
			printf( '<p class="cwchoice-none">%s</p>', esc_html__( 'No product of this store has such dropdowns. If you have a product file from another day, read it above.', 'casoware-custom-choices' ) );

			return;
		}

		list( $chosen, $said ) = ImportMany::kept();
		ImportMany::forget();
		$shown = array_intersect_key( $steps, array_flip( $some ) );
		self::render_counts( $steps, $shown );
		printf( '<p>%s</p>', esc_html__( 'Do the products one at a time, in any order. Each goes live by itself, and you can take each one back.', 'casoware-custom-choices' ) );
		ImportForm::open( 'many' );
		printf( '<input type="hidden" name="paged" value="%d">', (int) $page );
		$this->render_products( $plan, $shown, $chosen, $said );
		printf(
			'<p class="cwchoice-buttons"><button class="button" name="many" value="approve">%s</button> <button class="button" name="many" value="apply">%s</button> <button class="button" name="many" value="approve_apply">%s</button> <span role="status" data-cwchoice-ticked="%s"></span></p><p class="cwchoice-buttons"><button class="button" name="many" value="activate">%s</button> <button class="button" name="many" value="roll_back">%s</button></p>',
			esc_html__( 'Approve the chosen products', 'casoware-custom-choices' ),
			esc_html__( 'Prepare the new options of the chosen products', 'casoware-custom-choices' ),
			esc_html__( 'Approve and prepare', 'casoware-custom-choices' ),
			/* translators: %d: number of products. */
			esc_attr__( 'Ticked: %d', 'casoware-custom-choices' ),
			esc_html__( 'Go live with the chosen products', 'casoware-custom-choices' ),
			esc_html__( 'Go back to the old dropdowns for the chosen products', 'casoware-custom-choices' )
		);
		ImportForm::close();
		self::render_pages( $page, $pages );

		ImportForm::open( 'download' );
		printf(
			'<p class="cwchoice-buttons">%s <button class="button" name="as" value="csv">%s</button> <button class="button" name="as" value="json">%s</button></p>',
			esc_html__( 'The plan of all products, with every option and price:', 'casoware-custom-choices' ),
			esc_html__( 'Download as a table (CSV)', 'casoware-custom-choices' ),
			esc_html__( 'Download everything (JSON)', 'casoware-custom-choices' )
		);
		ImportForm::close();

		// A file says nothing about what else is in the store.
		if ( Source::STORE === $plan->source_format ) {
			$this->render_end( $plan, $steps );
		}
	}

	/**
	 * How many products stand where, and with the script a way to tick those that the page shows.
	 *
	 * @param array<int, ImportSteps> $steps
	 * @param array<int, ImportSteps> $shown
	 */
	private static function render_counts( array $steps, array $shown ): void {
		$order  = array( ImportSteps::LIVE, ImportSteps::PREPARED, ImportSteps::APPROVED, ImportSteps::READY, ImportSteps::CHANGED, ImportSteps::MISSING, ImportSteps::DECIDING, ImportSteps::FRESH, ImportSteps::LEFT_OUT );
		$counts = array_count_values( array_map( self::counted( ... ), array_filter( $steps, static fn( ImportSteps $step ): bool => ImportSteps::GONE !== $step->status ) ) );
		$here   = array_count_values( array_map( self::counted( ... ), $shown ) );
		$counts = array_replace( array_intersect_key( array_flip( $order ), $counts ), $counts );

		echo '<ul class="cwchoice-counts">';

		foreach ( $counts as $status => $count ) {
			$text = ImportText::count( $status, $count );
			printf( '<li><strong>%s</strong>', esc_html( $text ) );

			if ( isset( $here[ $status ] ) ) {
				$what = ImportText::count( $status, $here[ $status ] );
				printf(
					' <button type="button" class="button-link" data-cwchoice-tick="%s" hidden>%s</button>',
					esc_attr( $status ),
					/* translators: %s: number of products and where they stand, such as "12 prepared". */
					esc_html( sprintf( count( $shown ) < count( $steps ) ? _n( 'Tick %s on this page', 'Tick all %s on this page', $here[ $status ], 'casoware-custom-choices' ) : _n( 'Tick %s', 'Tick all %s', $here[ $status ], 'casoware-custom-choices' ), $what ) )
				);
			}

			echo '</li>';
		}

		echo '</ul>';
	}

	/** Under which word a product is counted. */
	private static function counted( ImportSteps $step ): string {
		return in_array( $step->status, array( ImportSteps::PAUSED, ImportSteps::TWICE, ImportSteps::INTERRUPTED ), true ) ? ImportSteps::MISSING : $step->status;
	}

	/**
	 * Once every product that can be imported is live: what is left before somebody deactivates the old plugin.
	 *
	 * @param array<int, ImportSteps> $steps
	 */
	private function render_end( ImportPlan $plan, array $steps ): void {
		$live = count( array_filter( $steps, static fn( ImportSteps $step ): bool => ImportSteps::LIVE === $step->status ) );
		$left = array_filter( $steps, static fn( ImportSteps $step ): bool => $step->is_left_out() );
		$gone = count( array_filter( $steps, static fn( ImportSteps $step ): bool => ImportSteps::GONE === $step->status ) );

		if ( 0 === $live || count( $steps ) !== $live + count( $left ) + $gone ) {
			return;
		}

		/* translators: %d: number of products. */
		printf( '<section class="cwchoice-end" aria-labelledby="cwchoice-end"><h2 id="cwchoice-end">%s</h2>', esc_html( sprintf( _n( '%d product that can be imported is live.', 'All %d products that can be imported are live.', $live, 'casoware-custom-choices' ), $live ) ) );

		if ( array() !== $left ) {
			printf( '<p>%s</p><ul class="cwchoice-problems">', esc_html__( 'Left out:', 'casoware-custom-choices' ) );

			foreach ( $left as $id => $step ) {
				printf( '<li class="is-note"><strong>%s</strong> %s', esc_html( self::name( $id, $plan->host( $id ) ) ), esc_html( null === $step->cause || 'left_alone' === $step->cause->reason ? ImportText::left_out( $id ) : ImportText::problem( $step->cause ) ) );
				$link = (string) get_edit_post_link( $id );

				if ( '' !== $link ) {
					printf( ' <a href="%s">%s</a>', esc_url( $link ), esc_html__( 'Edit the product', 'casoware-custom-choices' ) );
				}

				echo '</li>';
			}

			echo '</ul>';
		}

		$carts  = $this->importer->old_carts();
		$checks = array(
			/* translators: %d: number of products. */
			array( array() === $left, array() === $left ? __( 'No product uses its dropdowns any more, nor its other fields such as texts, files and dates.', 'casoware-custom-choices' ) : sprintf( _n( '%d product that is left out still uses its dropdowns or other fields, such as texts, files and dates, and would lose them.', '%d products that are left out still use its dropdowns or other fields, such as texts, files and dates, and would lose them.', count( $left ), 'casoware-custom-choices' ), count( $left ) ) ),
			/* translators: %d: number of global add-ons. */
			array( 0 === $plan->global_count, 0 === $plan->global_count ? __( 'There are no global add-ons.', 'casoware-custom-choices' ) : sprintf( _n( '%d global add-on would end as well.', '%d global add-ons would end as well.', $plan->global_count, 'casoware-custom-choices' ), $plan->global_count ) ),
			/* translators: %d: number of carts. */
			array( 0 === $carts, 0 === $carts ? __( 'No open cart has choices of its dropdowns.', 'casoware-custom-choices' ) : sprintf( _n( '%d open cart has choices of its dropdowns. Wait until it is ordered or has expired.', '%d open carts have choices of its dropdowns. Wait until they are ordered or have expired.', $carts, 'casoware-custom-choices' ), $carts ) ),
			array( false, __( 'Order one of the live products as a shopper would, and look at its price and its parts in the order.', 'casoware-custom-choices' ) ),
			array( false, __( 'To go back to old dropdowns later, the old plugin has to be active again.', 'casoware-custom-choices' ) ),
		);

		printf( '<h3>%s</h3><ul class="cwchoice-problems">', esc_html__( 'Before you deactivate the old plugin', 'casoware-custom-choices' ) );

		foreach ( $checks as list( $is_done, $text ) ) {
			printf( '<li class="%s">%s%s</li>', $is_done ? 'is-done' : 'is-note', $is_done ? '<span aria-hidden="true">✓</span> ' : '', esc_html( $text ) );
		}

		printf( '</ul><p>%s</p></section>', esc_html__( 'Custom Choices never deactivates it by itself.', 'casoware-custom-choices' ) );
	}

	private function render_source( ImportPlan $plan ): void {
		$is_file = Source::FILE === $plan->source_format;

		printf( '<section aria-labelledby="cwchoice-source"><h2 id="cwchoice-source">%s</h2>', esc_html__( 'Where the dropdowns are', 'casoware-custom-choices' ) );
		printf(
			'<p>%s <strong>%s</strong></p>',
			esc_html__( 'Now:', 'casoware-custom-choices' ),
			/* translators: %s: name of a file. */
			esc_html( $is_file ? sprintf( __( 'the file %s', 'casoware-custom-choices' ), $plan->source_name ) : __( 'the products of this store', 'casoware-custom-choices' ) )
		);
		ImportForm::open( 'source', has_file: true );
		printf(
			'<p><label for="cwchoice-file">%s</label><br><input type="file" id="cwchoice-file" name="file" accept=".csv,text/csv"> <button class="button" name="from" value="file">%s</button></p>',
			esc_html__( 'Product file of WooCommerce (CSV, with custom metadata)', 'casoware-custom-choices' ),
			esc_html__( 'Read the file', 'casoware-custom-choices' )
		);

		if ( $is_file ) {
			printf( '<p><button class="button" name="from" value="store">%s</button></p>', esc_html__( 'Use the products of this store', 'casoware-custom-choices' ) );
		}

		ImportForm::close();
		echo '</section>';
	}

	private function render_scope( ImportPlan $plan ): void {
		$groups  = $this->importer->global_groups();
		$answers = ImportText::scopes( array() !== $groups );
		$is_open = array() !== ImportPlan::scope_problems( $plan->scope, $plan->global_count );

		printf( '<section aria-labelledby="cwchoice-scope"><h2 id="cwchoice-scope" tabindex="-1">%s</h2>', esc_html__( 'Global add-ons', 'casoware-custom-choices' ) );

		if ( $is_open ) {
			printf( '<p><strong>%s</strong></p>', esc_html__( 'Answer this once before the first product goes live:', 'casoware-custom-choices' ) );
		}

		printf( '<p>%s</p>', esc_html__( 'Under Products → Add-ons, the old plugin can also have add-ons for all products or for whole categories. The import does not take those over.', 'casoware-custom-choices' ) );

		if ( array() === $groups ) {
			printf( '<p>%s</p>', esc_html__( 'This store has none.', 'casoware-custom-choices' ) );
		} else {
			/* translators: %d: number of global add-ons. */
			printf( '<p>%s</p><ul class="cwchoice-dropped">', esc_html( sprintf( _n( 'This store has %d:', 'This store has %d:', count( $groups ), 'casoware-custom-choices' ), count( $groups ) ) ) );

			foreach ( $groups as $id => $categories ) {
				$name = get_the_title( $id );
				printf( '<li>%s: %s</li>', esc_html( '' === $name ? "#$id" : $name ), esc_html( null === $categories ? __( 'all products', 'casoware-custom-choices' ) : implode( ', ', array_map( static fn( int $term ): string => html_entity_decode( (string) get_term_field( 'name', $term, 'product_cat', 'raw' ), ENT_QUOTES, 'UTF-8' ), $categories ) ) ) );
			}

			echo '</ul>';
		}

		if ( ImportPlan::UNKNOWN !== $plan->scope ) {
			ImportForm::problems( ImportPlan::scope_problems( $plan->scope, $plan->global_count ) );
		}

		if ( ! $is_open ) {
			/* translators: %s: what somebody has answered. */
			printf( '<p>%s</p>', esc_html( sprintf( __( 'You have answered: %s', 'casoware-custom-choices' ), ImportText::scopes( ImportPlan::SUPPLIED === $plan->scope )[ $plan->scope ] ) ) );
			$answers = array_intersect_key( $answers, array( ImportPlan::UNKNOWN => true ) );
		}

		ImportForm::open( 'scope' );
		echo '<p class="cwchoice-buttons">';

		foreach ( $answers as $scope => $text ) {
			printf( '<button class="button" name="scope" value="%s">%s</button> ', esc_attr( $scope ), esc_html( $text ) );
		}

		echo '</p>';
		ImportForm::close();
		echo '</section>';
	}

	/**
	 * @param array<int, ImportSteps> $steps
	 * @param list<int>               $chosen Products that are ticked.
	 * @param array<int, Said>        $said   What has just happened to them.
	 */
	private function render_products( ImportPlan $plan, array $steps, array $chosen, array $said ): void {
		$columns = array(
			'product'   => __( 'Product', 'casoware-custom-choices' ),
			'status'    => __( 'Status', 'casoware-custom-choices' ),
			'dropdowns' => __( 'Dropdowns', 'casoware-custom-choices' ),
			'prices'    => __( 'Prices', 'casoware-custom-choices' ),
			'problems'  => __( 'To do', 'casoware-custom-choices' ),
		);

		printf( '<table class="widefat striped cwchoice-table"><caption class="screen-reader-text">%s</caption><thead><tr><td class="check-column"><label><input type="checkbox"> <span class="cwchoice-all">%s</span></label></td>', esc_html__( 'Products with dropdowns', 'casoware-custom-choices' ), esc_html__( 'Tick all products shown', 'casoware-custom-choices' ) );

		foreach ( $columns as $column ) {
			printf( '<th scope="col">%s</th>', esc_html( $column ) );
		}

		echo '</tr></thead><tbody>';

		foreach ( $steps as $id => $step ) {
			self::render_product( $id, $plan->host( $id ), $step, $columns, in_array( $id, $chosen, true ), $said[ $id ] ?? null );
		}

		echo '</tbody></table>';
	}

	/**
	 * @param array<string, string> $columns
	 * @param Said|null             $said    What has just happened to it.
	 */
	private static function render_product( int $id, ?PlannedHost $host, ImportSteps $step, array $columns, bool $is_chosen, ?array $said ): void {
		$name = self::name( $id, $host );
		$sku  = $host->facts->sku ?? '';

		printf(
			'<tr><td class="check-column"><input type="checkbox" name="chosen[]" value="%d" data-status="%s" aria-label="%s"%s><input type="hidden" name="seen[%d]" value="%s">',
			(int) $id,
			esc_attr( self::counted( $step ) ),
			/* translators: %s: name of a product. */
			esc_attr( sprintf( __( 'Select %s', 'casoware-custom-choices' ), $name ) ),
			checked( $is_chosen, true, false ),
			(int) $id,
			esc_attr( $host->digest ?? '' )
		);

		printf( '</td><th scope="row"><a href="%s">%s</a><span class="cwchoice-quiet">%s</span></th>', esc_url( ImportPage::url( $id ) ), esc_html( $name ), esc_html( implode( ' · ', array_filter( array( $sku, "#$id", null === $host ? '' : ImportText::visibility( $host ) ) ) ) ) );
		$url = ImportPage::url( $id ) . "#$step->anchor";
		printf( '<td data-label="%s"><a class="cwchoice-status" href="%s">', esc_attr( $columns['status'] ), esc_url( $url ) );
		ImportForm::badge( ImportText::status( $step, $id ), ImportText::tone( $step ) );
		printf( '</a></td><td data-label="%s">%s</td>', esc_attr( $columns['dropdowns'] ), esc_html( null === $host ? '–' : implode( ', ', array_map( static fn( SourceGroup $group ): string => $group->name . ' (' . count( $group->options ) . ')', $host->source->groups ) ) ) );
		printf( '<td data-label="%s">%s</td>', esc_attr( $columns['prices'] ), esc_html( self::prices( $host ) ) );
		printf( '<td data-label="%s">', esc_attr( $columns['problems'] ) );

		if ( null !== $said ) {
			printf( '<p class="cwchoice-said is-%s">%s', $said['is_done'] ? 'done' : 'refused', esc_html( $said['text'] ) );
			ImportForm::repair( $said['repair'] );
			echo '</p>';
		}

		self::render_to_do( $id, $host, $step, $url, null !== $said );
		echo '</td></tr>';
	}

	public static function name( int $id, ?PlannedHost $host ): string {
		$name = $host->facts->name ?? get_the_title( $id );

		return '' === $name ? "#$id" : $name;
	}

	private static function prices( ?PlannedHost $host ): string {
		if ( null === $host || 0 === $host->prices->cases ) {
			return '–';
		}

		$unknown   = $host->prices->unknown;
		$different = count( $host->prices->differences ) - $unknown;

		return match ( true ) {
			/* translators: %d: number of selections. */
			$different > 0                 => sprintf( _n( '%d differs', '%d differ', $different, 'casoware-custom-choices' ), $different ),
			/* translators: %d: number of selections. */
			$unknown > 0                   => sprintf( _n( '%d cannot be calculated yet', '%d cannot be calculated yet', $unknown, 'casoware-custom-choices' ), $unknown ),
			/* translators: %d: number of selections. */
			$host->prices->changed > 0     => sprintf( _n( '%d changed by you', '%d changed by you', $host->prices->changed, 'casoware-custom-choices' ), $host->prices->changed ),
			$host->prices->is_incomplete() => __( 'The same, as far as compared', 'casoware-custom-choices' ),
			default                        => __( 'All the same', 'casoware-custom-choices' ),
		};
	}

	/** The next step as a link to its place, and what is not as it should be. */
	private static function render_to_do( int $id, ?PlannedHost $host, ImportSteps $step, string $url, bool $has_text ): void {
		$problems = null === $host || in_array( $step->status, array( ImportSteps::LIVE, ImportSteps::PAUSED, ImportSteps::TWICE, ImportSteps::INTERRUPTED ), true ) ? array_filter( array( $step->cause ) ) : $host->problems;
		$problems = array_values( array_filter( $problems, static fn( Problem $problem ): bool => ! in_array( $problem->reason, array( 'undecided', 'paid_without_part' ), true ) ) );
		$text     = match ( $step->status ) {
			ImportSteps::PREPARED                         => __( 'Go live', 'casoware-custom-choices' ),
			ImportSteps::APPROVED                         => __( 'Prepare the new options', 'casoware-custom-choices' ),
			ImportSteps::READY, ImportSteps::CHANGED      => __( 'Look at the prices, and approve', 'casoware-custom-choices' ),
			ImportSteps::INTERRUPTED                      => __( 'Finish or undo it', 'casoware-custom-choices' ),
			/* translators: %d: number of options. */
			default                                       => $step->open > 0 ? sprintf( _n( 'Decide about %d option', 'Decide about %d options', $step->open, 'casoware-custom-choices' ), $step->open ) : '',
		};

		if ( '' !== $text ) {
			printf( '<a href="%s">%s</a> ', esc_url( $url ), esc_html( $text ) );
		}

		if ( ImportSteps::LIVE === $step->status && ! $has_text && ImportText::is_unpublished( $id ) ) {
			esc_html_e( 'Shoppers see it once you publish the product.', 'casoware-custom-choices' );

			return;
		}

		echo esc_html( array() === $problems && '' === $text ? ( $has_text ? '' : '–' ) : implode( ' ', array_unique( array_map( ImportText::problem( ... ), $problems ) ) ) );
	}

	private static function render_pages( int $page, int $pages ): void {
		if ( $pages < 2 ) {
			return;
		}

		printf( '<nav class="cwchoice-buttons" aria-label="%s">', esc_attr__( 'Pages', 'casoware-custom-choices' ) );

		if ( $page > 1 ) {
			printf( '<a class="button" href="%s">%s</a> ', esc_url( ImportPage::url( page: $page - 1 ) ), esc_html__( 'Previous', 'casoware-custom-choices' ) );
		}

		/* translators: 1: number of the page. 2: how many there are. */
		printf( '<span>%s</span>', esc_html( sprintf( __( 'Page %1$d of %2$d', 'casoware-custom-choices' ), $page, $pages ) ) );

		if ( $page < $pages ) {
			printf( ' <a class="button" href="%s">%s</a>', esc_url( ImportPage::url( page: $page + 1 ) ), esc_html__( 'Next', 'casoware-custom-choices' ) );
		}

		echo '</nav>';
	}
}
