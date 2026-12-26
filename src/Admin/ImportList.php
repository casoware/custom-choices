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

/** The source of an import, what is known about it, and its products. */
final readonly class ImportList {
	private const PER_PAGE = 20;

	public function __construct( private Importer $importer ) {}

	public function render( int $page ): void {
		$ids    = $this->importer->ids();
		$pages  = max( 1, (int) ceil( count( $ids ) / self::PER_PAGE ) );
		$page   = min( $page, $pages );
		$some   = array_slice( $ids, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE );
		$plan   = $this->importer->plan( $some );
		$states = $this->importer->states( $some );

		printf( '<h1>%s</h1><p class="cwchoice-lead"><a href="%s">%s</a></p>', esc_html__( 'Import dropdowns', 'casoware-custom-choices' ), esc_url( admin_url( 'admin.php?page=' . LibraryPage::SLUG ) ), esc_html__( 'Back to Custom Choices', 'casoware-custom-choices' ) );
		printf( '<p>%s</p>', esc_html__( 'Dropdowns that products keep in the field _product_addons become definitions. Nothing changes in the shop until you switch a product, and every switch can be taken back.', 'casoware-custom-choices' ) );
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

		ImportForm::open( 'many' );
		$this->render_products( $plan, $states );
		printf(
			'<p class="cwchoice-buttons"><button class="button" name="many" value="approve">%s</button> <button class="button" name="many" value="apply">%s</button></p>',
			esc_html__( 'Approve the chosen products', 'casoware-custom-choices' ),
			esc_html__( 'Store drafts of the chosen products', 'casoware-custom-choices' )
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
		printf( '<section aria-labelledby="cwchoice-scope"><h2 id="cwchoice-scope">%s</h2>', esc_html__( 'Groups for many products', 'casoware-custom-choices' ) );
		ImportForm::open( 'scope' );
		printf( '<fieldset><legend>%s</legend>', esc_html__( 'Does the other plugin also have groups that apply to all products or to categories? They would go on charging beside the definition.', 'casoware-custom-choices' ) );

		foreach ( ImportText::scopes() as $scope => $text ) {
			printf( '<label><input type="radio" name="scope" value="%s"%s> %s</label>', esc_attr( $scope ), checked( $scope, $plan->scope, false ), esc_html( $text ) );
		}

		echo '</fieldset>';
		$count = 0 === $plan->global_count
			? __( 'This store has none stored.', 'casoware-custom-choices' )
			: sprintf(
				/* translators: %d: number of groups that apply to all products or to categories. */
				_n( 'This store has %d such group.', 'This store has %d such groups.', $plan->global_count, 'casoware-custom-choices' ),
				$plan->global_count
			);
		printf( '<p>%s</p>', esc_html( $count ) );
		ImportForm::problems( ImportPlan::scope_problems( $plan->scope, $plan->global_count ) );
		printf( '<p><button class="button">%s</button></p>', esc_html__( 'Save the answer', 'casoware-custom-choices' ) );
		ImportForm::close();
		echo '</section>';
	}

	/**
	 * @param array<int, HostState> $states
	 */
	private function render_products( ImportPlan $plan, array $states ): void {
		$columns = array(
			'product'   => __( 'Product', 'casoware-custom-choices' ),
			'status'    => __( 'Status', 'casoware-custom-choices' ),
			'dropdowns' => __( 'Dropdowns', 'casoware-custom-choices' ),
			'prices'    => __( 'Prices', 'casoware-custom-choices' ),
			'problems'  => __( 'To do', 'casoware-custom-choices' ),
		);

		printf( '<table class="widefat striped cwchoice-table"><caption class="screen-reader-text">%s</caption><thead><tr><td class="cwchoice-check"><span class="screen-reader-text">%s</span></td>', esc_html__( 'Products with dropdowns', 'casoware-custom-choices' ), esc_html__( 'Choose', 'casoware-custom-choices' ) );

		foreach ( $columns as $column ) {
			printf( '<th scope="col">%s</th>', esc_html( $column ) );
		}

		echo '</tr></thead><tbody>';

		foreach ( $states as $id => $state ) {
			$this->render_product( $id, $plan->host( $id ), $state, $columns );
		}

		echo '</tbody></table>';
	}

	/**
	 * @param array<string, string> $columns
	 */
	private function render_product( int $id, ?PlannedHost $host, HostState $state, array $columns ): void {
		$name = self::name( $id, $host );
		$sku  = $host->facts->sku ?? '';

		echo '<tr><td class="cwchoice-check">';

		if ( null !== $host && PlannedHost::MAPPED === $host->state && ! $state->is_switched() ) {
			printf(
				'<input type="checkbox" name="seen[%d]" value="%s" aria-label="%s">',
				(int) $id,
				esc_attr( $host->digest ),
				/* translators: %s: name of a product. */
				esc_attr( sprintf( __( 'Select %s', 'casoware-custom-choices' ), $name ) )
			);
		}

		printf( '</td><th scope="row"><a href="%s">%s</a><span class="cwchoice-quiet">%s</span></th>', esc_url( ImportPage::url( $id ) ), esc_html( $name ), esc_html( implode( ' · ', array_filter( array( $sku, "#$id", null === $host ? '' : ImportText::visibility( $host ) ) ) ) ) );
		printf( '<td data-label="%s">', esc_attr( $columns['status'] ) );
		ImportForm::badge( ImportText::status( $state, $host ), ImportText::tone( $state, $host ) );
		printf( '</td><td data-label="%s">%s</td>', esc_attr( $columns['dropdowns'] ), esc_html( null === $host ? '–' : implode( ', ', array_map( static fn( SourceGroup $group ): string => $group->name . ' (' . count( $group->options ) . ')', $host->source->groups ) ) ) );
		printf( '<td data-label="%s">%s</td>', esc_attr( $columns['prices'] ), esc_html( self::prices( $host ) ) );
		printf( '<td data-label="%s">%s</td></tr>', esc_attr( $columns['problems'] ), esc_html( null === $host ? '–' : self::to_do( $host, $state ) ) );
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

	private static function to_do( PlannedHost $host, HostState $state ): string {
		if ( $state->is_switched() ) {
			return '–';
		}

		$options  = array_sum( array_map( static fn( Problem $problem ): int => count( $problem->options ), array_filter( $host->blocking(), static fn( Problem $problem ): bool => in_array( $problem->reason, array( 'undecided', 'paid_without_part' ), true ) ) ) );
		$problems = array_values( array_filter( $host->problems, static fn( Problem $problem ): bool => ! in_array( $problem->reason, array( 'undecided', 'paid_without_part' ), true ) ) );
		$texts    = array_unique( array_map( ImportText::problem( ... ), $problems ) );

		if ( $options > 0 ) {
			/* translators: %d: number of options. */
			array_unshift( $texts, sprintf( _n( 'Decide about %d option.', 'Decide about %d options.', $options, 'casoware-custom-choices' ), $options ) );
		}

		return array() === $texts ? '–' : implode( ' ', $texts );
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
