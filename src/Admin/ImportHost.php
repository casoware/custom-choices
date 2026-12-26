<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Catalog\FoundProduct;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Import\Decision;
use Casoware\CustomChoices\Import\HostPrices;
use Casoware\CustomChoices\Import\HostState;
use Casoware\CustomChoices\Import\Importer;
use Casoware\CustomChoices\Import\ImportPlan;
use Casoware\CustomChoices\Import\PlannedHost;
use Casoware\CustomChoices\Import\Problem;
use Casoware\CustomChoices\Import\SourceGroup;
use Casoware\CustomChoices\Import\SourceOption;

/** One product of the import: its options, its prices before and after, and the switch. */
final readonly class ImportHost {
	/** Selections in the comparison. All of them are in the download. */
	private const MOST_PRICES = 60;

	public function __construct( private Importer $importer ) {}

	public function render( int $id ): void {
		$plan  = $this->importer->plan( array( $id ) );
		$host  = $plan->host( $id );
		$state = $this->importer->states( array( $id ) )[ $id ];

		printf( '<h1>%s</h1><p class="cwchoice-lead"><a href="%s">%s</a></p>', esc_html( ImportList::name( $id, $host ) ), esc_url( ImportPage::url() ), esc_html__( 'Back to all products', 'casoware-custom-choices' ) );
		ImportForm::message();

		if ( null === $host && array() === $state->record->history ) {
			printf( '<p>%s</p>', esc_html__( 'This product has no dropdowns to import.', 'casoware-custom-choices' ) );

			return;
		}

		echo '<p class="cwchoice-facts">';
		ImportForm::badge( ImportText::status( $state, $host ), ImportText::tone( $state, $host ) );
		printf( '<span>%s</span>', esc_html( implode( ' · ', array_filter( array( $host->facts->sku ?? '', "#$id", null === $host ? '' : ImportText::visibility( $host ) ) ) ) ) );
		$link = (string) get_edit_post_link( $id );

		if ( '' !== $link ) {
			printf( '<a href="%s">%s</a>', esc_url( $link ), esc_html__( 'Edit the product', 'casoware-custom-choices' ) );
		}

		echo '</p>';

		if ( null !== $host && ! $state->is_switched() ) {
			$this->render_options( $host, ImportActions::refused( $id ) );
			self::render_prices( $host );
		}

		$this->render_switch( $id, $plan, $host, $state );
		self::render_history( $state );
	}

	/**
	 * @param array<string, array{message: string, use: string, part: string, supplied: string, price: string|null, alike: string, new: array<string, string>}> $refused See ImportActions::refused().
	 */
	private function render_options( PlannedHost $host, array $refused ): void {
		$groups = array_column( $host->source->groups, null, 'key' );
		$others = array_values( array_filter( $host->problems, static fn( Problem $problem ): bool => array() === $problem->options ) );

		printf( '<h2>%s</h2>', esc_html__( 'What the options are', 'casoware-custom-choices' ) );
		ImportForm::problems( $others, array_column( $host->source->groups, 'name', 'key' ) );

		if ( array() === $groups || PlannedHost::REPORT_ONLY === $host->state || null === $host->facts ) {
			return;
		}

		printf( '<p>%s</p>', esc_html__( 'When a product is chosen here, the customer pays its price as this option, whatever it costs on its own. That is the amount of the old dropdown until you change it. For a percentage or an amount off the price of the product, change the definition after the switch.', 'casoware-custom-choices' ) );
		ImportForm::open( 'decide', $host->id );
		// The first button of a form is the one that the Enter key presses.
		printf( '<button class="screen-reader-text" tabindex="-1" aria-hidden="true">%s</button>', esc_html__( 'Save the decisions', 'casoware-custom-choices' ) );

		foreach ( $groups as $group ) {
			$this->render_group( $host, $group, $refused );
		}

		printf( '<datalist id="cwchoice-found"></datalist><p><button class="button button-primary">%s</button></p>', esc_html__( 'Save the decisions', 'casoware-custom-choices' ) );
		ImportForm::close();
	}

	/**
	 * @param array<string, array{message: string, use: string, part: string, supplied: string, price: string|null, alike: string, new: array<string, string>}> $refused See ImportActions::refused().
	 */
	private function render_group( PlannedHost $host, SourceGroup $group, array $refused ): void {
		$facts = array(
			$group->is_required ? __( 'required', 'casoware-custom-choices' ) : __( 'optional', 'casoware-custom-choices' ),
			null === $group->default_index
				? __( 'nothing preselected', 'casoware-custom-choices' )
				: sprintf(
					/* translators: %s: label of an option. */
					__( 'preselected: %s', 'casoware-custom-choices' ),
					$group->options[ $group->default_index ]->label
				),
		);

		printf( '<section class="cwchoice-group"><h3>%s <span class="cwchoice-quiet">%s</span></h3>', esc_html( $group->name ), esc_html( implode( ' · ', $facts ) ) );

		if ( array() !== $group->unknown ) {
			/* translators: %s: names of properties. */
			printf( '<p class="cwchoice-quiet">%s</p>', esc_html( sprintf( __( 'Not imported: %s', 'casoware-custom-choices' ), implode( ', ', $group->unknown ) ) ) );
		}

		foreach ( $group->options as $option ) {
			if ( $option->is_visible ) {
				$this->render_option( $host, $group, $option, $refused[ "$group->field_id:$option->index" ] ?? null );
			}
		}

		$hidden = $group->hidden_indexes();

		if ( array() !== $hidden ) {
			/* translators: %s: labels of options. */
			printf( '<p class="cwchoice-quiet">%s</p>', esc_html( sprintf( __( 'Hidden options stay hidden, and nobody can choose them: %s', 'casoware-custom-choices' ), implode( ', ', array_map( static fn( int $index ): string => $group->options[ $index ]->label, $hidden ) ) ) ) );
		}

		echo '</section>';
	}

	/**
	 * @param array{message: string, use: string, part: string, supplied: string, price: string|null, alike: string, new: array<string, string>}|null $typed What was typed when it was refused.
	 */
	private function render_option( PlannedHost $host, SourceGroup $group, SourceOption $option, ?array $typed ): void {
		$decision = $host->decision( $group, $option );
		$name     = "[$group->field_id][$option->index]";
		$id       = "cwchoice-$group->field_id-$option->index";
		$problems = array_values( array_filter( $host->problems, static fn( Problem $problem ): bool => $problem->path === $group->key && in_array( $option->index, $problem->options, true ) ) );

		printf(
			'<fieldset class="cwchoice-option" data-cwchoice-option><legend>%s <span class="cwchoice-price">%s</span></legend><input type="hidden" name="seen%s" value="%s"><div class="cwchoice-fields">',
			esc_html( $option->label ),
			esc_html( $option->is_paid() ? '+ ' . self::amount( $option->price ) : __( 'free', 'casoware-custom-choices' ) ),
			esc_attr( $name ),
			esc_attr( ImportActions::seen( $option ) )
		);

		if ( $option->is_paid() ) {
			printf( '<input type="hidden" name="use%s" value="%s">', esc_attr( $name ), esc_attr( Decision::PART ) );
		} else {
			printf( '<label for="%1$s-use">%2$s<select id="%1$s-use" name="use%3$s" data-cwchoice-use><option value="">%4$s</option>', esc_attr( $id ), esc_html__( 'What it is', 'casoware-custom-choices' ), esc_attr( $name ), esc_html__( '— Choose —', 'casoware-custom-choices' ) );
			self::render_choices( ImportText::uses(), $typed['use'] ?? $decision->use ?? '' );
			echo '</select></label>';
		}

		$saved = null === $decision?->part_id() ? '' : '#' . $decision->part_id();
		$value = $typed['part'] ?? $saved;
		// What is known about the saved product says nothing about another one.
		$part = $saved === $value ? $host->parts[ $decision?->part_id() ?? 0 ] ?? null : null;

		printf( '<label for="%1$s-part" data-cwchoice-part>%2$s<input type="text" id="%1$s-part" name="part%3$s" value="%4$s" list="cwchoice-found" autocomplete="off" maxlength="200"></label>', esc_attr( $id ), esc_html__( 'SKU, or #ID of the product', 'casoware-custom-choices' ), esc_attr( $name ), esc_attr( $value ) );
		printf( '<label for="%1$s-supplied" data-cwchoice-part>%2$s<select id="%1$s-supplied" name="supplied%3$s">', esc_attr( $id ), esc_html__( 'How the customer gets it', 'casoware-custom-choices' ), esc_attr( $name ) );
		self::render_choices( ImportText::fulfillments(), $typed['supplied'] ?? $decision->fulfillment ?? 'loose' );
		echo '</select></label>';
		self::render_price( $host, $group, $option, $part, $typed );
		echo '</div>';

		if ( null !== $part ) {
			self::render_part( $host, $part );
		} elseif ( null === $decision ) {
			self::render_candidates( $host->candidates[ $option->label ] ?? array() );
		}

		if ( null === $typed ) {
			ImportForm::problems( $problems );
		}

		printf( '<p class="cwchoice-alike"><label><input type="checkbox" name="alike%s" value="1"%s> %s</label></p>', esc_attr( $name ), checked( $typed['alike'] ?? '', '1', false ), esc_html__( 'The same for every undecided option with this name and amount, on all products', 'casoware-custom-choices' ) );

		if ( $option->is_paid() && null === $part && current_user_can( get_post_type_object( 'product' )->cap->create_posts ) ) {
			self::render_creation( $id, $name, $group, $option, $typed['new'] ?? array() );
		}

		echo '</fieldset>';
	}

	/**
	 * What the customer pays for the option, beside what the product costs alone.
	 *
	 * @param array{message: string, use: string, part: string, supplied: string, price: string|null, alike: string, new: array<string, string>}|null $typed What was typed when it was refused.
	 */
	private static function render_price( PlannedHost $host, SourceGroup $group, SourceOption $option, ?FoundProduct $part, ?array $typed ): void {
		$id  = "cwchoice-$group->field_id-$option->index";
		$old = $host->old_amount( $option );
		$new = $host->new_amount( $group, $option ) ?? $old;

		printf(
			'<label for="%1$s-price" data-cwchoice-part>%2$s<input type="text" inputmode="decimal" id="%1$s-price" name="price%3$s" value="%4$s" autocomplete="off" maxlength="30" aria-describedby="%1$s-own"></label><span id="%1$s-own" class="cwchoice-own" data-cwchoice-part data-cwchoice-own="%5$s">%6$s</span>',
			esc_attr( $id ),
			esc_html__( 'Price as this option', 'casoware-custom-choices' ),
			esc_attr( "[$group->field_id][$option->index]" ),
			esc_attr( $typed['price'] ?? ImportText::amount( $new ) ),
			/* translators: %s: price. */
			esc_attr__( '%s on its own', 'casoware-custom-choices' ),
			esc_html( null === $part ? '' : ImportText::own_price( $part->product->alone()->active_price ) )
		);

		if ( null !== $typed ) {
			printf( '<ul class="cwchoice-problems"><li class="is-blocking">%s</li></ul>', esc_html( $typed['message'] ) );
		} elseif ( $old !== $new ) {
			/* translators: 1: price of the old option. 2: new price. */
			printf( '<p class="cwchoice-changed" data-cwchoice-part>%s</p>', esc_html( sprintf( __( 'Changed by you: %1$s before, %2$s after.', 'casoware-custom-choices' ), ImportForm::money( $old ), ImportForm::money( $new ) ) ) );
		}
	}

	/**
	 * @param array<string, string> $choices
	 */
	private static function render_choices( array $choices, string $chosen ): void {
		foreach ( $choices as $value => $text ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $value, $chosen, false ), esc_html( $text ) );
		}
	}

	/** What changes for the shop when this product is sold as a part. */
	private static function render_part( PlannedHost $host, FoundProduct $part ): void {
		$product = $part->product;
		$edited  = $product->parent_id ?? $product->id;
		$notes   = array(
			null === $part->pool
				? __( 'Its stock is not counted.', 'casoware-custom-choices' )
				: sprintf(
					/* translators: %d: units in stock. */
					_n( 'Every sale takes one from its stock, which is %d now. The old option took nothing.', 'Every sale takes one from its stock, which is %d now. The old option took nothing.', (int) $part->pool->quantity, 'casoware-custom-choices' ),
					(int) $part->pool->quantity
				),
		);

		if ( null !== $host->facts && $product->tax_class !== $host->facts->product->tax_class ) {
			$notes[] = __( 'It has another tax class than the main product, so the tax can change.', 'casoware-custom-choices' );
		}

		printf( '<p class="cwchoice-part"><a href="%s">%s</a> %s</p><p class="cwchoice-quiet">%s</p>', esc_url( (string) get_edit_post_link( $edited ) ), esc_html( $part->name ), esc_html( implode( ' · ', array_filter( array( $part->sku, "#$product->id" ) ) ) ), esc_html( implode( ' ', $notes ) ) );
	}

	/**
	 * @param list<FoundProduct> $candidates
	 */
	private static function render_candidates( array $candidates ): void {
		if ( array() === $candidates ) {
			return;
		}

		printf( '<p class="cwchoice-quiet">%s</p><ul class="cwchoice-candidates">', esc_html__( 'Products with a similar name. Check that it is the same thing:', 'casoware-custom-choices' ) );

		foreach ( $candidates as $candidate ) {
			$id = $candidate->product->id;
			printf( '<li data-cwchoice-candidate="#%d">%s</li>', (int) $id, esc_html( implode( ' · ', array_filter( array( $candidate->name, $candidate->sku, "#$id" ) ) ) ) );
		}

		echo '</ul>';
	}

	/**
	 * @param array<string, string> $typed What was typed when it was refused.
	 */
	private static function render_creation( string $id, string $name, SourceGroup $group, SourceOption $option, array $typed ): void {
		$fields = array(
			'name'  => array( __( 'Name', 'casoware-custom-choices' ), $option->label ),
			'sku'   => array( __( 'SKU', 'casoware-custom-choices' ), '' ),
			'price' => array( __( 'Price when it is sold on its own', 'casoware-custom-choices' ), $option->price ),
		);

		printf( '<details><summary>%s</summary><div class="cwchoice-fields">', esc_html__( 'There is no such product yet: create it', 'casoware-custom-choices' ) );

		foreach ( $fields as $field => list( $text, $value ) ) {
			printf( '<label for="%1$s-new-%2$s">%3$s<input type="text" id="%1$s-new-%2$s" name="new%4$s[%2$s]" value="%5$s" autocomplete="off"%6$s></label>', esc_attr( $id ), esc_attr( $field ), esc_html( $text ), esc_attr( $name ), esc_attr( $typed[ $field ] ?? $value ), 'price' === $field ? ' aria-describedby="' . esc_attr( $id ) . '-new-hint"' : '' );
		}

		printf(
			'</div><p class="cwchoice-quiet" id="%s-new-hint">%s</p><p><button class="button" name="create" value="%s">%s</button> <span class="cwchoice-quiet">%s</span></p></details>',
			esc_attr( $id ),
			esc_html__( 'The price on its own does not change what the customer pays here. That is the price as this option.', 'casoware-custom-choices' ),
			esc_attr( "$group->field_id:$option->index" ),
			esc_html__( 'Create a draft and choose it', 'casoware-custom-choices' ),
			esc_html__( 'Publish the product before you switch.', 'casoware-custom-choices' )
		);
	}

	private static function render_prices( PlannedHost $host ): void {
		$prices = $host->prices;

		if ( 0 === $prices->cases ) {
			return;
		}

		$different = count( $prices->differences );
		$changed   = $prices->changed;

		printf( '<h2>%s</h2>', esc_html__( 'Prices before and after', 'casoware-custom-choices' ) );
		printf(
			'<p>%s</p>',
			esc_html(
				match ( true ) {
					/* translators: %d: number of selections. */
					$different > 0 && array() !== $host->price_changes() => sprintf( _n( '%d selection would have another price, and your changes do not explain it.', '%d selections would have another price, and your changes do not explain it.', $different, 'casoware-custom-choices' ), $different ),
					/* translators: 1: number of selections with another price. 2: how many were compared. */
					$changed > 0             => sprintf( _n( '%1$d of %2$d selection has another price, only because you changed it.', '%1$d of %2$d selections have another price, only because you changed it.', count( $prices->selections ), 'casoware-custom-choices' ), $changed, count( $prices->selections ) ) . ( $prices->is_incomplete() ? ' ' . __( 'Not every selection was compared, but every option is among them.', 'casoware-custom-choices' ) : '' ),
					/* translators: %d: number of selections. */
					$different > 0           => sprintf( _n( '%d selection would have another price.', '%d selections would have another price.', $different, 'casoware-custom-choices' ), $different ),
					/* translators: 1: number of compared prices. 2: how many there are. */
					$prices->is_incomplete() => sprintf( _n( '%1$d of %2$d prices were compared, and each is the same. Every option is among them.', '%1$d of %2$d prices were compared, and each is the same. Every option is among them.', $prices->possible, 'casoware-custom-choices' ), $prices->cases, $prices->possible ),
					/* translators: %d: number of compared prices. */
					default                  => sprintf( _n( '%d price is the same before and after.', 'All %d prices are the same before and after.', $prices->cases, 'casoware-custom-choices' ), $prices->cases ),
				}
			)
		);
		printf( '<details%s><summary>%s</summary><table class="widefat striped cwchoice-table"><caption class="screen-reader-text">%s</caption><thead><tr>', $different + $changed > 0 ? ' open' : '', esc_html__( 'Show the prices', 'casoware-custom-choices' ), esc_html__( 'Prices before and after', 'casoware-custom-choices' ) );

		$columns = array( __( 'Selection', 'casoware-custom-choices' ), __( 'One, before', 'casoware-custom-choices' ), __( 'One, after', 'casoware-custom-choices' ), __( 'Two, before', 'casoware-custom-choices' ), __( 'Two, after', 'casoware-custom-choices' ) );

		foreach ( $columns as $column ) {
			printf( '<th scope="col">%s</th>', esc_html( $column ) );
		}

		echo '</tr></thead><tbody>';
		$rows = $different > 0 ? $prices->differences : $prices->selections;
		usort( $rows, static fn( array $a, array $b ): int => HostPrices::is_changed( $b ) <=> HostPrices::is_changed( $a ) );

		foreach ( array_slice( $rows, 0, self::MOST_PRICES ) as $selection ) {
			$is_different = $selection['old'] !== $selection['new'];
			$is_explained = HostPrices::is_changed( $selection );
			printf( '<tr%s><th scope="row">%s%s</th>', $is_different ? ' class="is-different"' : '', esc_html( self::selection( $host, $selection ) ), $is_explained ? ' <span class="cwchoice-quiet">' . esc_html__( 'Changed by you', 'casoware-custom-choices' ) . '</span>' : '' );

			foreach ( array_keys( HostPrices::QUANTITIES ) as $at ) {
				list( $old, $expected, $new ) = array( $selection['old'][ $at ], $selection['expected'][ $at ], $selection['new'][ $at ] );
				/* translators: %s: price. */
				$note = in_array( $expected, array( $old, $new ), true ) ? '' : sprintf( __( 'expected: %s', 'casoware-custom-choices' ), ImportForm::money( $expected ) );
				printf( '<td data-label="%s">%s</td>', esc_attr( $columns[ 2 * $at + 1 ] ), esc_html( ImportForm::money( $old ) ) );
				printf( '<td data-label="%s">%s%s</td>', esc_attr( $columns[ 2 * $at + 2 ] ), esc_html( ImportForm::money( $new ) ), '' === $note ? '' : ' <span class="cwchoice-quiet">' . esc_html( $note ) . '</span>' );
			}

			echo '</tr>';
		}

		echo '</tbody></table>';
		$more = count( $rows ) - self::MOST_PRICES;

		if ( $more > 0 ) {
			/* translators: %d: number of selections. */
			printf( '<p>%s</p>', esc_html( sprintf( _n( '%d more is in the download.', '%d more are in the download.', $more, 'casoware-custom-choices' ), $more ) ) );
		}

		echo '</details>';
	}

	/**
	 * @param array{variationId: int|null, attributes: array<string, string>, answers: list<int|null>, old: list<int|null>, expected: list<int|null>, new: list<int|null>} $selection
	 */
	private static function selection( PlannedHost $host, array $selection ): string {
		$words = array();

		foreach ( $selection['attributes'] as $attribute => $value ) {
			$term    = taxonomy_exists( $attribute ) ? get_term_by( 'slug', $value, $attribute ) : false;
			$words[] = wc_attribute_label( $attribute ) . ': ' . ( false === $term ? $value : $term->name );
		}

		foreach ( $host->source->groups as $at => $group ) {
			$index   = $selection['answers'][ $at ] ?? null;
			$words[] = $group->name . ': ' . ( null === $index ? __( 'nothing', 'casoware-custom-choices' ) : $group->options[ $index ]->label );
		}

		return implode( ' · ', $words );
	}

	private function render_switch( int $id, ImportPlan $plan, ?PlannedHost $host, HostState $state ): void {
		$status = $state->status();

		printf( '<h2>%s</h2>', esc_html__( 'From the dropdowns to the definition', 'casoware-custom-choices' ) );

		if ( HostState::UNFINISHED === $status ) {
			self::render_button( 'settle', $id, __( 'A switch was interrupted. The shop has either the old dropdowns or the definition, never both.', 'casoware-custom-choices' ), __( 'Finish or undo it now', 'casoware-custom-choices' ) );

			return;
		}

		if ( $state->is_switched() ) {
			if ( HostState::CONFLICT === $status ) {
				ImportForm::problems( array( new Problem( IssueCode::OwnerConflict, (string) $id, 'dropdowns_again' ) ) );
			}

			printf( '<p>%s ', esc_html__( 'The definition sells the options now. The old dropdowns are put aside, byte by byte. A percentage or an amount off the price of a product can be set in the definition:', 'casoware-custom-choices' ) );
			self::render_definition( $state );
			echo '</p>';
			$this->render_way( 'roll_back', $id, __( 'Going back gives the product its old dropdowns exactly as they were. Orders stay as they are. A cart with choices of the definition has to be put together again.', 'casoware-custom-choices' ), __( 'Go back to the old dropdowns', 'casoware-custom-choices' ) );

			return;
		}

		if ( null === $host || PlannedHost::MAPPED !== $host->state ) {
			printf( '<p>%s</p>', esc_html( null !== $host && PlannedHost::REPORT_ONLY === $host->state ? ImportText::problem( new Problem( IssueCode::ProductUnavailable, '', 'not_published' ) ) : __( 'First decide about every option and save.', 'casoware-custom-choices' ) ) );

			return;
		}

		$change = $state->has_edited_draft() ? 'draft_changed' : ( ImportText::has_changed( $state, $host ) ? 'changed_since_approval' : null );

		if ( null === $state->record->approval || null !== $change ) {
			ImportForm::problems( null === $change ? array() : array( new Problem( IssueCode::SourceChanged, '', $change ) ) );
			ImportForm::open( 'approve', $id );
			printf( '<input type="hidden" name="seen" value="%s"><p>%s</p>', esc_attr( $host->digest ), esc_html__( 'You approve the options, their products and the prices above. Should any of the options, their prices or the products change, the approval ends.', 'casoware-custom-choices' ) );

			if ( $host->prices->is_incomplete() ) {
				printf( '<p><label><input type="checkbox" name="incomplete" value="1" required> %s</label></p>', esc_html__( 'I know that not every price was compared.', 'casoware-custom-choices' ) );
			}

			self::render_changes( $host );
			printf( '<p><button class="button button-primary">%s</button></p>', esc_html__( 'Approve', 'casoware-custom-choices' ) );
			ImportForm::close();
		} elseif ( HostState::APPLIED !== $status ) {
			self::render_button( 'apply', $id, __( 'The definition is stored as a draft for no product. The shop does not change.', 'casoware-custom-choices' ), __( 'Store the draft', 'casoware-custom-choices' ) );
		} else {
			echo '<p>';
			esc_html_e( 'The draft is stored.', 'casoware-custom-choices' );
			echo ' ';
			self::render_definition( $state );
			echo '</p>';
			ImportForm::problems( ImportPlan::scope_problems( $plan->scope, $plan->global_count ) );
			$this->render_way( 'activate', $id, __( 'The definition starts to sell the options, and the old dropdowns are put aside. Both happen in one step.', 'casoware-custom-choices' ), __( 'Switch to the definition', 'casoware-custom-choices' ) );
		}
	}

	/** Every option that costs something else than before, by name, for whoever approves it. */
	private static function render_changes( PlannedHost $host ): void {
		$changes = $host->price_changes();

		if ( array() === $changes ) {
			return;
		}

		printf( '<p><strong>%s</strong></p><ul class="cwchoice-changes">', esc_html__( 'You also approve these changed prices:', 'casoware-custom-choices' ) );

		foreach ( $changes as $change ) {
			printf(
				'<li>%s</li>',
				/* translators: 1: name of a dropdown. 2: label of its option. 3: price of the old option. 4: new price. */
				esc_html( sprintf( __( '%1$s: %2$s, %3$s before, %4$s after', 'casoware-custom-choices' ), $change['group']->name, $change['option']->label, ImportForm::money( $change['old'] ), ImportForm::money( $change['new'] ) ) )
			);
		}

		echo '</ul>';
	}

	private static function render_definition( HostState $state ): void {
		if ( null !== $state->definition ) {
			printf( '<a href="%s">%s</a>', esc_url( admin_url( 'admin.php?page=' . LibraryPage::SLUG . '&definition=' . rawurlencode( $state->definition->key ) ) ), esc_html__( 'Open the definition', 'casoware-custom-choices' ) );
		}
	}

	private static function render_button( string $operation, int $id, string $text, string $button ): void {
		ImportForm::open( $operation, $id );
		printf( '<p>%s</p><p><button class="button button-primary">%s</button></p>', esc_html( $text ), esc_html( $button ) );
		ImportForm::close();
	}

	/** One of the two ways of the switch, with a word about open carts. */
	private function render_way( string $operation, int $id, string $text, string $button ): void {
		$carts = $this->importer->open_carts( $id );

		ImportForm::open( $operation, $id );
		printf( '<p>%s</p>', esc_html( $text ) );

		if ( $carts > 0 ) {
			printf(
				'<p><label><input type="checkbox" name="carts" value="1" required> %s</label></p>',
				/* translators: %d: number of carts. */
				esc_html( sprintf( _n( 'I know that %d open cart has this product. Its shopper may have to choose again.', 'I know that %d open carts have this product. Their shoppers may have to choose again.', $carts, 'casoware-custom-choices' ), $carts ) )
			);
		}

		printf( '<p><button class="button button-primary">%s</button></p>', esc_html( $button ) );
		ImportForm::close();
	}

	private static function render_history( HostState $state ): void {
		if ( array() === $state->record->history ) {
			return;
		}

		printf( '<h2>%s</h2><ul class="cwchoice-history">', esc_html__( 'What was done', 'casoware-custom-choices' ) );

		foreach ( array_reverse( $state->record->history ) as $entry ) {
			$user = 0 === $entry['by'] ? false : get_userdata( $entry['by'] );
			$time = (int) strtotime( $entry['at'] );
			printf(
				'<li><time datetime="%s">%s</time> %s <span class="cwchoice-quiet">%s</span></li>',
				esc_attr( $entry['at'] ),
				esc_html( (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) ),
				esc_html( ImportText::event( $entry['event'] ) ),
				esc_html( false === $user ? __( 'by the store itself', 'casoware-custom-choices' ) : $user->display_name )
			);
		}

		echo '</ul>';
	}

	/** An amount of the source with the sign of the currency. */
	private static function amount( string $price ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( (float) $price ) ), ENT_QUOTES, 'UTF-8' );
	}
}
