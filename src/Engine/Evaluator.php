<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine;

use Casoware\CustomChoices\Engine\Definition\FieldNode;
use Casoware\CustomChoices\Engine\Evaluation\Control;
use Casoware\CustomChoices\Engine\Evaluation\Evaluation;
use Casoware\CustomChoices\Engine\Evaluation\PackagePlan;
use Casoware\CustomChoices\Engine\Evaluation\Showcase;
use Casoware\CustomChoices\Engine\Phase\Eligibility;
use Casoware\CustomChoices\Engine\Phase\Host;
use Casoware\CustomChoices\Engine\Phase\Phase;
use Casoware\CustomChoices\Engine\Phase\Price;
use Casoware\CustomChoices\Engine\Phase\Rules;
use Casoware\CustomChoices\Engine\Phase\Slots;
use Casoware\CustomChoices\Engine\Phase\Stock;
use Casoware\CustomChoices\Engine\Phase\Structure;
use Casoware\CustomChoices\Engine\Plan\ControlView;
use Casoware\CustomChoices\Engine\Plan\Line;
use Casoware\CustomChoices\Engine\Validation\NodeKinds;
use DateTimeImmutable;

/**
 * Decides what a selection buys, what it costs and why it cannot be bought. Every channel asks here.
 *
 * It is pure: the same input gives the same plan, byte by byte. All amounts, stock and policies come from the
 * snapshot, never from the selection.
 */
final readonly class Evaluator {
	/** Orders remember it. One more whenever the same input can give another plan. */
	public const VERSION = 1;

	private NodeKinds $kinds;

	public function __construct( ?NodeKinds $kinds = null ) {
		$this->kinds = $kinds ?? NodeKinds::built_in();
	}

	/**
	 * @param list<Definition>  $definitions The published definitions of the host, in resolved order.
	 * @param CatalogSnapshot   $catalog     Read for this evaluation, without the demand of the group itself.
	 * @param DateTimeImmutable $now         In the time zone of the shop.
	 */
	public function evaluate( array $definitions, Selection $selection, CatalogSnapshot $catalog, PriceContext $prices, DateTimeImmutable $now ): Plan {
		$evaluation = new Evaluation( $definitions, $selection, $catalog, $prices, $now, $this->kinds );
		$issues     = array();

		foreach ( self::phases() as $together ) {
			foreach ( $together as $phase ) {
				array_push( $issues, ...$phase->run( $evaluation ) );
			}

			if ( array() !== $issues ) {
				break;
			}
		}

		return $this->plan( $evaluation, $issues );
	}

	/**
	 * In order. Phases in one group report together.
	 *
	 * @return list<non-empty-list<Phase>>
	 */
	private static function phases(): array {
		return array(
			array( new Structure() ),
			array( new Host() ),
			array( new Rules() ),
			array( new Slots() ),
			array( new Eligibility(), new Stock() ),
			array( new Price() ),
		);
	}

	/**
	 * @param list<Issue> $issues
	 */
	private function plan( Evaluation $evaluation, array $issues ): Plan {
		// The form shows its controls whatever is wrong.
		$evaluation->apply_rules();

		$is_valid  = array() === $issues;
		$host      = null === $evaluation->host ? null : $evaluation->catalog->product( $evaluation->host->concrete_id() );
		$showcase  = new Showcase( $evaluation->catalog, $host );
		$details   = array();
		$answers   = array();
		$fits      = array() === $evaluation->controls->unknown() && array() === $evaluation->selection->structure_issues();
		$selection = $fits ? $evaluation->normalized_selection() : $evaluation->selection;

		foreach ( $evaluation->controls->all() as $control ) {
			$description               = $control->type->describe( $control, $showcase );
			$details[ $control->path ] = $description->details;

			if ( null !== $description->answer && ! $control->is_hidden() ) {
				$answers[] = $description->answer;
			}
		}

		$details = FollowUps::attach( $evaluation->definitions, $details );

		return new Plan(
			$selection,
			$evaluation->revisions(),
			array_combine(
				array_map( static fn( Definition $definition ): string => $definition->key(), $evaluation->definitions ),
				array_map( static fn( Definition $definition ): string => $definition->content_hash(), $evaluation->definitions )
			),
			$evaluation->prices,
			$issues,
			array_map( static fn( Control $control ): ControlView => self::view( $control, $details[ $control->path ], $showcase, $selection->quantity ), $evaluation->controls->all() ),
			$answers,
			$is_valid ? $evaluation->lines : array(),
			$is_valid ? $evaluation->adjustments : array(),
			$evaluation->demand,
			$is_valid ? $evaluation->packages : array(),
			$is_valid ? $evaluation->subtotal : null,
			$is_valid ? self::fingerprint( $evaluation, $selection ) : null,
			$is_valid ? self::quote_fingerprint( $evaluation, $selection ) : null,
			$evaluation->trace,
			PackagePlan::rule( $evaluation->definitions ),
			$evaluation->names
		);
	}

	/**
	 * @param array<string, mixed> $details
	 */
	private static function view( Control $control, array $details, Showcase $showcase, int $quantity ): ControlView {
		$node       = $control->node;
		$is_visible = ! $control->is_hidden();

		return new ControlView(
			$control->path,
			$node->id,
			$node->kind,
			$node->type,
			$node->label,
			$node->help,
			$is_visible,
			$control->is_active(),
			$control->is_required(),
			$control->reason(),
			$is_visible ? $details : array(),
			$control->hidden_options(),
			$node instanceof FieldNode && self::is_as_preset( $control, $node, $details ),
			$is_visible && $node instanceof FieldNode && isset( $details['relativeTo'] ) ? $showcase->amounts( $node->reference()->bindings ?? array(), $quantity ) : null
		);
	}

	/**
	 * See ControlView. A product with attributes that the shopper chose is more than the default.
	 *
	 * @param array<string, mixed> $details
	 */
	private static function is_as_preset( Control $control, FieldNode $node, array $details ): bool {
		$is_number = in_array( $node->type, array( 'number', 'amount' ), true );
		$given     = array_map(
			static function ( mixed $value ) use ( $is_number ): mixed {
				is_array( $value ) && sort( $value );

				// 1.50 and 1.5 are the same number.
				return $is_number && is_numeric( $value ) ? (float) $value : $value;
			},
			array( $control->value, $node->default )
		);

		if ( null === $control->value || $given[0] !== $given[1] ) {
			return false;
		}

		$products = $details['products'] ?? array();

		foreach ( $details['options'] ?? array() as $option ) {
			if ( in_array( $option['id'], (array) $control->value, true ) ) {
				array_push( $products, ...$option['products'] );
			}
		}

		// Zero units of a product are none.
		return 0.0 === $given[0] || array() === array_filter( $products, static fn( array $product ): bool => 0 !== $product['unitAmount'] || array() !== get_object_vars( $product['ask'] ) );
	}

	private static function fingerprint( Evaluation $evaluation, Selection $selection ): string {
		return Json::hash(
			array(
				'selection' => Json::decode( $selection->with_revisions( '' )->canonical_json(), null, 16 ),
				'lines'     => array_map( static fn( Line $line ): array => $line->meaning(), $evaluation->lines ),
			)
		);
	}

	private static function quote_fingerprint( Evaluation $evaluation, Selection $selection ): string {
		return Json::hash(
			array(
				'revisions' => $evaluation->revisions(),
				'selection' => Json::decode( $selection->canonical_json(), null, 16 ),
				'lines'     => array_map( static fn( Line $line ): array => $line->meaning() + array( 'amount' => $line->amount ), $evaluation->lines ),
				'basis'     => $evaluation->prices->basis(),
			)
		);
	}
}
