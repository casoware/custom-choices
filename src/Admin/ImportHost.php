<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Catalog\FoundProduct;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Import\Decision;
use Casoware\CustomChoices\Import\Family;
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
		$hold  = null === $host || HostState::APPLIED !== $state->status() ? array() : array( ...ImportPlan::scope_problems( $plan->scope, $plan->global_count ), ...array_filter( $host->problems, static fn( Problem $problem ): bool => in_array( $problem->reason, array( 'part_not_ready', 'global_group' ), true ) ), ...$this->importer->missing( $host ) );
		$steps = ImportSteps::of( $state, $host, $hold );
		ImportActions::log_faults( $host->problems ?? array(), $id );

		printf( '<h1>%s</h1><p class="cwchoice-lead"><a href="%s">%s</a></p>', esc_html( ImportList::name( $id, $host ) ), esc_url( ImportPage::url() ), esc_html__( 'Back to all products', 'casoware-custom-choices' ) );
		ImportForm::message();

		if ( null === $host && array() === $state->record->history ) {
			printf( '<p>%s</p>', esc_html__( 'This product has no dropdowns to import.', 'casoware-custom-choices' ) );

			return;
		}

		echo '<p class="cwchoice-facts">';
		ImportForm::badge( ImportText::status( $steps, $id ), ImportText::tone( $steps ) );
		printf( '<span>%s</span>', esc_html( implode( ' · ', array_filter( array( $host->facts->sku ?? '', "#$id", null === $host ? '' : ImportText::visibility( $host ) ) ) ) ) );
		$link = (string) get_edit_post_link( $id );

		if ( '' !== $link ) {
			printf( '<a href="%s">%s</a>', esc_url( $link ), esc_html__( 'Edit the product', 'casoware-custom-choices' ) );
		}

		echo '</p>';
		self::render_steps( $id, $steps );

		if ( null !== $host && PlannedHost::REPORT_ONLY !== $host->state && ! $state->is_switched() ) {
			$this->render_options( $host, ImportActions::refused( $id ) );
			self::render_prices( $host );
		}

		$this->render_switch( $id, $plan, $host, $state );
		self::render_history( $state );
	}

	/** The five steps, those that are done with a tick, and below them the one thing to do now. */
	private static function render_steps( int $id, ImportSteps $steps ): void {
		if ( ImportSteps::GONE !== $steps->status && ! $steps->is_left_out() ) {
			printf( '<ol class="cwchoice-steps" aria-label="%s">', esc_attr__( 'Steps of the import', 'casoware-custom-choices' ) );

			foreach ( ImportText::steps() as $at => $name ) {
				$is_done = $at < $steps->done;
				printf(
					'<li class="%s"%s><span class="cwchoice-mark" aria-hidden="true">%s</span> %s%s</li>',
					$is_done ? 'is-done' : ( $at === $steps->done ? 'is-now' : 'is-later' ),
					$at === $steps->done ? ' aria-current="step"' : '',
					$is_done ? '✓' : (int) ( $at + 1 ),
					esc_html( $name ),
					$is_done ? '<span class="screen-reader-text">, ' . esc_html__( 'done', 'casoware-custom-choices' ) . '</span>' : ''
				);
			}

			echo '</ol>';
		}

		if ( ImportSteps::LIVE === $steps->status ) {
			printf( '<p class="cwchoice-next">%s</p>', esc_html__( 'Live. Shoppers see the new options. Go back at any time.', 'casoware-custom-choices' ) );
		} elseif ( null !== $steps->cause ) {
			printf( '<p class="cwchoice-next"><strong>%s</strong> %s', $steps->is_left_out() ? esc_html__( 'Left out:', 'casoware-custom-choices' ) : esc_html__( 'Waiting for:', 'casoware-custom-choices' ), esc_html( ImportText::problem( $steps->cause ) ) );
			self::render_way_out( $id, $steps );
			echo '</p>';
		} elseif ( '' !== $steps->next ) {
			printf( '<p class="cwchoice-next"><strong>%s</strong> <a href="#%s">%s</a></p>', esc_html__( 'Next:', 'casoware-custom-choices' ), esc_attr( $steps->anchor ), esc_html( $steps->next ) );
		}
	}

	/** The link to where a cause can be repaired. */
	private static function render_way_out( int $id, ImportSteps $steps ): void {
		$cause = $steps->cause;

		if ( null !== $cause && in_array( $cause->reason, array( 'scope_unknown', 'scope_contradicted' ), true ) ) {
			printf( ' <a href="%s#cwchoice-scope">%s</a>', esc_url( ImportPage::url() ), esc_html__( 'Answer it now', 'casoware-custom-choices' ) );
		} elseif ( null !== $cause?->number && in_array( $cause->reason, array( 'part_not_ready', 'product_not_ready' ), true ) ) {
			self::render_repair( $cause->number );
		} elseif ( $steps->is_left_out() || 'global_group' === $cause?->reason ) {
			self::render_repair( $id );
		} else {
			printf( ' <a href="#%s">%s</a>', esc_attr( $steps->anchor ), esc_html__( 'Show me', 'casoware-custom-choices' ) );
		}
	}

	/** A heading to which a link can go, with the keyboard as well. */
	private static function render_heading( string $id, string $text ): void {
		printf( '<h2 id="%s" tabindex="-1">%s</h2>', esc_attr( $id ), esc_html( $text ) );
	}

	/**
	 * @param array<string, array{message: string, use: string, part: string, supplied: string, price: string|null, alike: string, variations: list<int>|null, new: array<string, string>}> $refused See ImportActions::refused().
	 */
	private function render_options( PlannedHost $host, array $refused ): void {
		$groups = array_column( $host->source->groups, null, 'key' );
		$others = array_values( array_filter( $host->problems, static fn( Problem $problem ): bool => array() === $problem->options ) );

		self::render_heading( ImportSteps::OPTIONS, __( 'What the options are', 'casoware-custom-choices' ) );
		ImportForm::problems( $others, array_column( $host->source->groups, 'name', 'key' ) );

		if ( array() === $groups || null === $host->facts ) {
			return;
		}

		printf( '<p>%s</p>', esc_html__( 'When a product is chosen here, the customer pays its price as this option, whatever it costs on its own. That is the amount of the old dropdown until you change it. For a percentage or an amount off the price of the product, change the new options in the editor once they are prepared.', 'casoware-custom-choices' ) );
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
	 * @param array<string, array{message: string, use: string, part: string, supplied: string, price: string|null, alike: string, variations: list<int>|null, new: array<string, string>}> $refused See ImportActions::refused().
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

		printf( '<section class="cwchoice-group"><h3>%s <span class="cwchoice-quiet">%s</span></h3>', esc_html( '' === trim( $group->name ) ? __( '(no name)', 'casoware-custom-choices' ) : $group->name ), esc_html( implode( ' · ', $facts ) ) );

		if ( array() !== $group->dropped ) {
			printf( '<div class="cwchoice-quiet">%s<ul class="cwchoice-dropped">', esc_html__( 'Settings of the old plugin that are not taken over:', 'casoware-custom-choices' ) );

			foreach ( $group->dropped as $name => $value ) {
				printf( '<li>%s</li>', esc_html( ImportText::dropped( $name, $value ) ) );
			}

			echo '</ul></div>';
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
	 * @param array{message: string, use: string, part: string, supplied: string, price: string|null, alike: string, variations: list<int>|null, new: array<string, string>}|null $typed What was typed when it was refused.
	 */
	private function render_option( PlannedHost $host, SourceGroup $group, SourceOption $option, ?array $typed ): void {
		$decision = $host->decision( $group, $option );
		$name     = "[$group->field_id][$option->index]";
		$id       = "cwchoice-$group->field_id-$option->index";
		$problems = array_values( array_filter( $host->problems, static fn( Problem $problem ): bool => $problem->path === $group->key && in_array( $option->index, $problem->options, true ) ) );

		printf(
			'<fieldset id="%s" class="cwchoice-option" data-cwchoice-option><legend>%s <span class="cwchoice-price">%s</span></legend><input type="hidden" name="seen%s" value="%s"><div class="cwchoice-fields">',
			esc_attr( $id ),
			esc_html( '' === trim( $option->label ) ? __( '(no text)', 'casoware-custom-choices' ) : $option->label ),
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

		$family = $saved === $value ? $host->families[ $decision?->part_id() ?? 0 ] ?? null : null;

		if ( null !== $family ) {
			self::render_family( $host, $family, "$id-variation", $name, $typed['variations'] ?? ( array() === $decision->variations ? $family->fitting() : $decision->variations ) );
		} elseif ( null !== $part ) {
			self::render_part( $host, $part );
		} elseif ( null === $decision ) {
			self::render_candidates( $host->candidates[ $option->label ] ?? array() );
		}

		if ( null === $typed ) {
			self::render_problems( $problems );
		}

		printf( '<p class="cwchoice-alike"><label><input type="checkbox" name="alike%s" value="1"%s> %s</label></p>', esc_attr( $name ), checked( $typed['alike'] ?? '', '1', false ), esc_html__( 'The same for every undecided option with this name and amount, on all products', 'casoware-custom-choices' ) );

		if ( $option->is_paid() && null === $part && null === $family && current_user_can( get_post_type_object( 'product' )->cap->create_posts ) ) {
			self::render_creation( $id, $name, $group, $option, $typed['new'] ?? array() );
		}

		echo '</fieldset>';
	}

	/**
	 * What the customer pays for the option, beside what the product costs alone.
	 *
	 * @param array{message: string, use: string, part: string, supplied: string, price: string|null, alike: string, variations: list<int>|null, new: array<string, string>}|null $typed What was typed when it was refused.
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

	/**
	 * The variations of a product, of which the shopper chooses one. The form says for which product they were shown, so
	 * that another one starts with all of its own.
	 *
	 * @param list<int> $ticked
	 */
	private static function render_family( PlannedHost $host, Family $family, string $id, string $name, array $ticked ): void {
		$product = $family->product;

		self::render_name( $product );
		printf(
			'<fieldset class="cwchoice-family" data-cwchoice-family><legend>%s</legend><input type="hidden" name="family%s" value="%d">',
			esc_html__( 'The shopper chooses one of these below the option. The price is the same for each.', 'casoware-custom-choices' ),
			esc_attr( $name ),
			(int) $product->product->id
		);

		foreach ( $family->variations as $variation ) {
			$variation_id = $variation->product->id;
			$is_ticked    = in_array( $variation_id, $ticked, true );
			$is_fit       = array() === $variation->problems;
			// A box that cannot be ticked is not sent, so one that somebody ticked before stays open.
			printf(
				'<div><label for="%1$s-%2$d"><input type="checkbox" id="%1$s-%2$d" name="variations%3$s[]" value="%2$d"%4$s%5$s> <strong>%6$s</strong></label> <span class="cwchoice-quiet">%7$s</span>',
				esc_attr( $id ),
				(int) $variation_id,
				esc_attr( $name ),
				checked( $is_ticked, true, false ),
				disabled( ! $is_ticked && ! $is_fit, true, false ),
				esc_html( Family::answer( $variation ) ),
				esc_html( implode( ' · ', array_filter( array( $variation->sku, "#$variation_id", ImportText::own_price( $variation->product->alone()->active_price ), ImportText::units( $variation ) ) ) ) )
			);

			if ( $is_ticked ) {
				self::render_open( $variation );
				self::render_tax( $host, $variation );
			} elseif ( ! $is_fit ) {
				self::render_problems( array( new Problem( $variation->problems[0], '', 'part_not_ready', is_blocking: false, number: $variation_id ) ) );
			}

			echo '</div>';
		}

		echo '</fieldset>';
	}

	private static function render_name( FoundProduct $product ): void {
		printf( '<p class="cwchoice-part"><a href="%s">%s</a> %s</p>', esc_url( (string) get_edit_post_link( $product->product->parent_id ?? $product->product->id ) ), esc_html( $product->name ), esc_html( implode( ' · ', array_filter( array( $product->sku, "#{$product->product->id}" ) ) ) ) );
	}

	/** What the shopper chooses about a part. */
	private static function render_open( FoundProduct $part ): void {
		foreach ( $part->attributes as $attribute ) {
			if ( $attribute->is_open ) {
				printf( '<p>%s</p>', esc_html( ImportText::open( $attribute ) ) );
			}
		}
	}

	private static function render_tax( PlannedHost $host, FoundProduct $part ): void {
		if ( null !== $host->facts && $part->product->tax_class !== $host->facts->product->tax_class ) {
			printf( '<p class="cwchoice-quiet">%s</p>', esc_html__( 'It has another tax class than the main product, so the tax can change.', 'casoware-custom-choices' ) );
		}
	}

	/** What changes for the shop when this product is sold as a part. */
	private static function render_part( PlannedHost $host, FoundProduct $part ): void {

		self::render_name( $part );
		printf( '<p class="cwchoice-quiet">%s</p>', esc_html( ImportText::stock( $part ) ) );
		self::render_tax( $host, $part );
		self::render_open( $part );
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
			esc_html__( 'It opens in a new tab, where you finish it. The option waits until you publish it.', 'casoware-custom-choices' )
		);
	}

	/**
	 * Problems of one option, with a link to the product that has to be repaired.
	 *
	 * @param list<Problem> $problems
	 */
	private static function render_problems( array $problems ): void {
		if ( array() === $problems ) {
			return;
		}

		echo '<ul class="cwchoice-problems">';

		foreach ( $problems as $problem ) {
			printf( '<li class="is-%s">%s', $problem->is_blocking ? 'blocking' : 'note', esc_html( ImportText::problem( $problem ) ) );
			self::render_repair( $problem->number );
			echo '</li>';
		}

		echo '</ul>';
	}

	/** Where to repair a product: its form, the one of its variable product, or the trash. */
	private static function render_repair( ?int $product_id ): void {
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

	/**
	 * What products lack, with the option for which each of them is.
	 *
	 * @param list<Problem> $problems Of parts.
	 */
	private static function render_causes( PlannedHost $host, array $problems, bool $is_blocking ): void {
		$groups = array_column( $host->source->groups, null, 'key' );

		foreach ( $problems as $problem ) {
			$group = $groups[ $problem->path ];
			printf( '<li class="is-%s"><strong>%s</strong> %s', $is_blocking ? 'blocking' : 'note', esc_html( "$group->name: {$group->options[ $problem->options[0] ]->label}" ), esc_html( ImportText::problem( $problem ) ) );
			self::render_repair( $problem->number );
			echo '</li>';
		}
	}

	/**
	 * What keeps the switch from happening until somebody has finished it: parts, and with them everything else that the
	 * check of the switch finds, such as variations without a SKU. It stops no approval.
	 *
	 * @param bool $is_blocking Whether the button below is the one of the switch.
	 */
	private function render_waiting( PlannedHost $host, bool $is_blocking ): void {
		$waiting = array_values( array_filter( $host->problems, static fn( Problem $problem ): bool => 'part_not_ready' === $problem->reason ) );
		// The plan names everything that a part lacks, the switch only what it meets first.
		$known  = array_filter( array_column( $waiting, 'number' ) );
		$others = array_values( array_filter( $this->importer->missing( $host ), static fn( Problem $problem ): bool => ! in_array( $problem->number, $known, true ) ) );

		if ( array() !== $waiting || array() !== $others ) {
			$text = match ( true ) {
				$is_blocking => __( 'The product cannot go live until this is done:', 'casoware-custom-choices' ),
				// It is part of what was approved.
				in_array( IssueCode::MissingSku, array_column( array( ...$waiting, ...$others ), 'error' ), true ) => __( 'You can approve now, but a new SKU can end the approval. It is better to do this first. It has to be done before the product goes live:', 'casoware-custom-choices' ),
				default      => __( 'You can approve now. Before the product goes live, this has to be done:', 'casoware-custom-choices' ),
			};
			printf( '<p>%s</p><ul class="cwchoice-problems">', esc_html( $text ) );
			self::render_causes( $host, $waiting, $is_blocking );

			foreach ( ImportText::lines( $others ) as list( $line, $problem ) ) {
				printf( '<li class="is-%s">%s', $is_blocking ? 'blocking' : 'note', esc_html( $line ) );
				self::render_repair( $problem->number );
				echo '</li>';
			}

			echo '</ul>';
		}
	}

	/**
	 * Why prices cannot be calculated: the options that are in such a selection, with what their products lack.
	 */
	private static function render_unknown( PlannedHost $host ): void {
		$unknown = array_filter( $host->prices->differences, HostPrices::is_unknown( ... ) );
		$causes  = array();

		foreach ( $host->source->groups as $at => $group ) {
			$chosen = array_filter( array_unique( array_map( static fn( array $selection ): ?int => $selection['answers'][ $at ] ?? null, $unknown ) ), is_int( ... ) );

			foreach ( $host->problems as $problem ) {
				// The comparison calculates as if every part was published, approved and had a SKU.
				if ( $group->key === $problem->path && 'part_not_ready' === $problem->reason && array() !== array_intersect( $problem->options, $chosen ) && ! in_array( $problem->error, array( IssueCode::ProductUnavailable, IssueCode::NotAComponent, IssueCode::MissingSku, IssueCode::RequiredChoices ), true ) ) {
					$causes[] = $problem;
				}
			}
		}

		/* translators: %d: number of selections. */
		printf( '<p>%s</p><ul class="cwchoice-problems">', esc_html( sprintf( _n( 'The price of %d selection cannot be calculated yet:', 'The prices of %d selections cannot be calculated yet:', count( $unknown ), 'casoware-custom-choices' ), count( $unknown ) ) ) );

		self::render_causes( $host, $causes, true );

		if ( array() === $causes ) {
			printf( '<li class="is-blocking">%s</li>', esc_html__( 'The price of the product itself or of an option has too many decimals, or a part cannot be sold with this product.', 'casoware-custom-choices' ) );
		}

		echo '</ul>';
	}

	private static function render_prices( PlannedHost $host ): void {
		$prices = $host->prices;

		if ( 0 === $prices->cases ) {
			return;
		}

		$unknown   = $prices->unknown;
		$different = count( $prices->differences ) - $unknown;
		$changed   = $prices->changed;

		self::render_heading( ImportSteps::PRICES, __( 'Prices before and after', 'casoware-custom-choices' ) );

		if ( $unknown > 0 ) {
			self::render_unknown( $host );
		}

		printf(
			'<p>%s</p>',
			esc_html(
				match ( true ) {
					/* translators: %d: number of selections. */
					$different > 0 && array() !== $host->price_changes() => sprintf( _n( '%d selection would have another price, and your changes do not explain it.', '%d selections would have another price, and your changes do not explain it.', $different, 'casoware-custom-choices' ), $different ),
					$unknown > 0             => __( 'Every price that can be calculated is as it should be.', 'casoware-custom-choices' ),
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
		printf( '<details%s><summary>%s</summary><table class="widefat striped cwchoice-table"><caption class="screen-reader-text">%s</caption><thead><tr>', $different + $unknown + $changed > 0 ? ' open' : '', esc_html__( 'Show the prices', 'casoware-custom-choices' ), esc_html__( 'Prices before and after', 'casoware-custom-choices' ) );

		$columns = array( __( 'Selection', 'casoware-custom-choices' ), __( 'One, before', 'casoware-custom-choices' ), __( 'One, after', 'casoware-custom-choices' ), __( 'Two, before', 'casoware-custom-choices' ), __( 'Two, after', 'casoware-custom-choices' ) );

		foreach ( $columns as $column ) {
			printf( '<th scope="col">%s</th>', esc_html( $column ) );
		}

		echo '</tr></thead><tbody>';
		$rows = array() !== $prices->differences ? $prices->differences : $prices->selections;
		usort( $rows, static fn( array $a, array $b ): int => HostPrices::is_changed( $b ) <=> HostPrices::is_changed( $a ) );

		foreach ( array_slice( $rows, 0, self::MOST_PRICES ) as $selection ) {
			$is_different = $selection['old'] !== $selection['new'];
			$is_explained = HostPrices::is_changed( $selection );
			printf( '<tr%s><th scope="row">%s%s</th>', $is_different ? ' class="is-different"' : '', esc_html( self::selection( $host, $selection ) ), $is_explained ? ' <span class="cwchoice-quiet">' . esc_html__( 'Changed by you', 'casoware-custom-choices' ) . '</span>' : '' );

			foreach ( array_keys( HostPrices::QUANTITIES ) as $at ) {
				list( $old, $expected, $new ) = array( $selection['old'][ $at ], $selection['expected'][ $at ], $selection['new'][ $at ] );

				$note = null === $expected || null === $new || $expected === $new ? '' : self::difference( $new - $expected, $expected === $old );
				printf( '<td data-label="%s">%s</td>', esc_attr( $columns[ 2 * $at + 1 ] ), esc_html( null === $old ? __( 'not known', 'casoware-custom-choices' ) : ImportForm::money( $old ) ) );
				printf( '<td data-label="%s">%s%s</td>', esc_attr( $columns[ 2 * $at + 2 ] ), esc_html( null === $new ? __( 'not known yet', 'casoware-custom-choices' ) : ImportForm::money( $new ) ), '' === $note ? '' : ' <span class="cwchoice-quiet">' . esc_html( $note ) . '</span>' );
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

	/** How far a price is from the right one, which is the one of today unless somebody has changed it. */
	private static function difference( int $minor, bool $is_from_today ): string {
		$amount = ImportForm::money( abs( $minor ) );

		return match ( true ) {
			/* translators: %s: amount. */
			$is_from_today && $minor > 0 => sprintf( __( '%s more', 'casoware-custom-choices' ), $amount ),
			/* translators: %s: amount. */
			$is_from_today               => sprintf( __( '%s less', 'casoware-custom-choices' ), $amount ),
			/* translators: %s: amount. */
			$minor > 0                   => sprintf( __( '%s more than you decided', 'casoware-custom-choices' ), $amount ),
			/* translators: %s: amount. */
			default                      => sprintf( __( '%s less than you decided', 'casoware-custom-choices' ), $amount ),
		};
	}

	/**
	 * @param array{variationId: int|null, attributes: array<string, string>, answers: list<int|null>, variations: array<int, int>, open: array<int, array<string, string>>, old: list<int|null>, expected: list<int|null>, new: list<int|null>} $selection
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
			$chosen  = $selection['variations'][ $at ] ?? null;
			$part    = $host->parts[ $chosen ?? ( null === $index ? 0 : $host->decision( $group, $group->options[ $index ] )?->part_id() ?? 0 ) ] ?? null;

			foreach ( $part->attributes ?? array() as $attribute ) {
				$value = $selection['open'][ $at ][ $attribute->axis ] ?? ( null === $chosen ? null : $attribute->value );

				if ( null !== $value ) {
					$words[] = $attribute->name . ': ' . ( $attribute->values[ $value ] ?? $value );
				}
			}
		}

		return implode( ' · ', $words );
	}

	private function render_switch( int $id, ImportPlan $plan, ?PlannedHost $host, HostState $state ): void {
		$status = $state->status();

		self::render_heading( ImportSteps::GO, __( 'From the old dropdowns to the new options', 'casoware-custom-choices' ) );

		if ( HostState::UNFINISHED === $status ) {
			self::render_button( 'settle', $id, __( 'Going live or going back was interrupted. Shoppers see either the old dropdowns or the new options, never both.', 'casoware-custom-choices' ), __( 'Finish or undo it now', 'casoware-custom-choices' ) );

			return;
		}

		if ( $state->is_switched() ) {
			if ( HostState::CONFLICT === $status ) {
				ImportForm::problems( array( new Problem( IssueCode::OwnerConflict, (string) $id, 'dropdowns_again' ) ) );
			}

			printf( '<p>%s ', esc_html__( 'The old dropdowns are kept aside, exactly as they were. To change the new options, for example to a percentage or an amount off the price of a product:', 'casoware-custom-choices' ) );
			self::render_definition( $state );
			echo '</p>';
			$this->render_way( 'roll_back', $id, __( 'Going back gives the product its old dropdowns exactly as they were. Orders stay as they are. A cart with choices of the new options has to be put together again.', 'casoware-custom-choices' ), __( 'Go back to the old dropdowns', 'casoware-custom-choices' ) );

			return;
		}

		if ( null === $host || PlannedHost::MAPPED !== $host->state ) {
			$is_open = null === $host || ImportSteps::of( $state, $host )->open > 0;
			$text    = match ( true ) {
				PlannedHost::REPORT_ONLY === $host?->state => ImportText::problem( new Problem( IssueCode::ProductUnavailable, '', 'not_published' ) ),
				$is_open                                   => __( 'First decide about every option and save.', 'casoware-custom-choices' ),
				default                                    => __( 'First repair what is marked in red above.', 'casoware-custom-choices' ),
			};
			printf( '<p>%s</p>', esc_html( $text ) );

			return;
		}

		$change = $state->has_edited_draft() ? 'draft_changed' : ( ImportSteps::has_changed( $state, $host ) ? 'changed_since_approval' : null );

		if ( null === $state->record->approval || null !== $change ) {
			ImportForm::problems( null === $change ? array() : array( new Problem( IssueCode::SourceChanged, '', $change ) ) );
			ImportForm::open( 'approve', $id );
			printf( '<input type="hidden" name="seen" value="%s">', esc_attr( $host->digest ) );

			if ( $host->prices->is_incomplete() ) {
				printf( '<p><label><input type="checkbox" name="incomplete" value="1" required> %s</label></p>', esc_html__( 'I know that not every price was compared.', 'casoware-custom-choices' ) );
			}

			self::render_changes( $host );
			$this->render_waiting( $host, false );
			self::render_submit( __( 'Approve', 'casoware-custom-choices' ), __( 'You confirm the options, their products and the prices. Shoppers see no change. Should any of this change later, the approval ends.', 'casoware-custom-choices' ) );
			ImportForm::close();
		} elseif ( HostState::APPLIED !== $status ) {
			self::render_button( 'apply', $id, __( 'This gets the new options for this product ready. It makes no new product, and shoppers see no change yet.', 'casoware-custom-choices' ), __( 'Prepare the new options', 'casoware-custom-choices' ) );
		} else {
			echo '<p>';
			esc_html_e( 'The new options are prepared. Shoppers still see the old dropdowns.', 'casoware-custom-choices' );
			echo ' ';
			self::render_definition( $state );
			echo '</p>';
			ImportForm::problems( ImportPlan::scope_problems( $plan->scope, $plan->global_count ) );
			$this->render_waiting( $host, true );
			$this->render_way( 'activate', $id, __( 'Shoppers see the new options in place of the old dropdowns from now on. You can go back at any time.', 'casoware-custom-choices' ), __( 'Go live with this product', 'casoware-custom-choices' ) );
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
			printf( '<a href="%s">%s</a>', esc_url( admin_url( 'admin.php?page=' . LibraryPage::SLUG . '&definition=' . rawurlencode( $state->definition->key ) ) ), esc_html__( 'Open the new options in the editor', 'casoware-custom-choices' ) );
		}
	}

	private static function render_button( string $operation, int $id, string $text, string $button ): void {
		ImportForm::open( $operation, $id );
		self::render_submit( $button, $text );
		ImportForm::close();
	}

	/** The button of a step, and what it does. */
	private static function render_submit( string $button, string $text ): void {
		printf( '<p><button class="button button-primary" aria-describedby="cwchoice-does">%s</button></p><p id="cwchoice-does">%s</p>', esc_html( $button ), esc_html( $text ) );
	}

	/** One of the two ways of the switch, with a word about open carts. */
	private function render_way( string $operation, int $id, string $text, string $button ): void {
		$carts = $this->importer->open_carts( $id );

		ImportForm::open( $operation, $id );

		if ( $carts > 0 ) {
			printf(
				'<p><label><input type="checkbox" name="carts" value="1" required> %s</label></p>',
				/* translators: %d: number of carts. */
				esc_html( sprintf( _n( 'I know that %d open cart has this product. Its shopper may have to choose again.', 'I know that %d open carts have this product. Their shoppers may have to choose again.', $carts, 'casoware-custom-choices' ), $carts ) )
			);
		}

		self::render_submit( $button, $text );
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
