<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Evaluation;

use Casoware\CustomChoices\Engine\Catalog\ProductIdentity;
use Casoware\CustomChoices\Engine\CatalogSnapshot;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Definition\Fulfillment;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\PriceBasis;
use Casoware\CustomChoices\Engine\Definition\PriceMode;
use Casoware\CustomChoices\Engine\Definition\PriceRule;
use Casoware\CustomChoices\Engine\Definition\ProductNode;
use Casoware\CustomChoices\Engine\Definition\Rule;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Overflow;
use Casoware\CustomChoices\Engine\Plan\Adjustment;
use Casoware\CustomChoices\Engine\Plan\Line;
use Casoware\CustomChoices\Engine\Plan\Package;
use Casoware\CustomChoices\Engine\Plan\StockDemand;
use Casoware\CustomChoices\Engine\PriceContext;
use Casoware\CustomChoices\Engine\Selection;
use Casoware\CustomChoices\Engine\Selection\Choice;
use Casoware\CustomChoices\Engine\Validation\NodeKinds;
use Casoware\CustomChoices\Engine\Validation\RuleGraph;
use DateTimeImmutable;

/**
 * The input of one evaluation and what the phases have found out so far. Each phase reads what the ones before
 * it left here.
 */
final class Evaluation {
	public readonly Controls $controls;
	public readonly RuleGraph $rules;

	/** Of the host, from phase 2 on. */
	public ?ProductIdentity $host = null;

	/** @var list<Occurrence> The host first, from phase 4 on. */
	public array $occurrences = array();

	/** @var array<string, int> By occurrence path, from phase 4 on. */
	public array $units = array();

	/** @var array<string, ProductIdentity> By occurrence path, from phase 5 on; only occurrences that can be sold. */
	public array $identities = array();

	/** @var array<string, string> What a shopper may call each product, by occurrence path, from phase 5 on. Empty when it is not published. */
	public array $names = array();

	/** @var list<StockDemand> From phase 6 on. */
	public array $demand = array();

	/** @var list<Line> */
	public array $lines = array();

	/** @var list<Adjustment> */
	public array $adjustments = array();

	/** @var list<Package> */
	public array $packages = array();

	public ?int $subtotal = null;

	/** @var array<string, mixed> */
	public array $trace = array();

	private bool $has_applied_rules = false;

	/**
	 * @param list<Definition> $definitions In resolved order.
	 */
	public function __construct(
		public readonly array $definitions,
		public readonly Selection $selection,
		public readonly CatalogSnapshot $catalog,
		public readonly PriceContext $prices,
		public readonly DateTimeImmutable $now,
		NodeKinds $kinds,
	) {
		$nodes = array_merge( ...array_map( static fn( Definition $definition ): array => $definition->nodes, $definitions ) );
		$rules = array_merge( ...array_map( static fn( Definition $definition ): array => $definition->rules, $definitions ) );

		$this->controls = new Controls( $nodes, $selection, $kinds );
		$this->rules    = RuleGraph::of( $rules, $nodes );
	}

	/**
	 * The revision set that is in force.
	 */
	public function revisions(): string {
		return implode( '+', array_map( static fn( Definition $definition ): string => $definition->key(), $this->definitions ) );
	}

	/**
	 * Lets the rules act on the controls, once.
	 */
	public function apply_rules(): void {
		if ( ! $this->has_applied_rules ) {
			$this->has_applied_rules = true;
			$this->trace['rules']    = ( new RuleRun( $this->controls, $this->selection, $this->prices, $this->now ) )->apply( $this->rules->order );
		}
	}

	/**
	 * What the answers and chosen products buy, without the host.
	 *
	 * @param string $word Only nodes that rules name with this word: `field` or `slot`. Empty for all.
	 * @param list<Issue> $issues Gets an issue for every control whose numbers are too large.
	 * @return list<Occurrence>
	 */
	public function lines_of( string $word, array &$issues ): array {
		$lines = array();

		foreach ( $this->controls->all() as $control ) {
			if ( ! $control->is_active() || ! $control->is_answered() || ( '' !== $word && $control->node->rule_word() !== $word ) ) {
				continue;
			}

			try {
				array_push( $lines, ...$control->type->lines( $control, $this->prices ) );
			} catch ( Overflow ) {
				$issues[] = new Issue( IssueCode::LimitExceeded, $control->path );
			}
		}

		return $lines;
	}

	/**
	 * The host as the first line of the group.
	 */
	public function host_occurrence(): Occurrence {
		return new Occurrence(
			Occurrence::HOST,
			'',
			'',
			'',
			$this->selection->host_id,
			$this->selection->variation_id,
			$this->selection->attributes,
			array(),
			1,
			true,
			new PriceRule( PriceMode::Catalog, null, PriceBasis::Active, null, false ),
			Fulfillment::Loose
		);
	}

	/**
	 * The selection in its one form: sorted, without empty answers, with the attributes that the merchant fixed.
	 * Evaluating it again gives the same plan.
	 */
	public function normalized_selection(): Selection {
		$attributes = $this->selection->attributes;
		$bindings   = array_map( self::sorted( ... ), $this->selection->binding_attributes );
		$choices    = array();

		foreach ( $this->controls->all() as $control ) {
			foreach ( $control->choices as $choice ) {
				$choices[] = new Choice(
					$choice->path,
					$choice->product_id,
					$choice->variation_id,
					$control->node instanceof ProductNode ? $control->node->attributes_of( $choice ) : $choice->attributes,
					$choice->units,
					$control->node instanceof ProductNode ? $control->node->link_choice( $choice ) : $choice->independent,
					$this->answers_in( $choice->path . '/' )
				);
			}
		}

		return Selection::of(
			$this->selection->host_id,
			$this->selection->variation_id,
			self::sorted( $attributes ),
			$this->selection->quantity,
			$this->selection->revisions,
			$this->answers_in( '' ),
			self::sorted( array_filter( $bindings ) ),
			$choices
		);
	}

	/**
	 * Answers by node ID. "Off" is dropped where the control is not there, everything else stays for the form.
	 *
	 * @return array<string, string|bool|list<string>>
	 */
	private function answers_in( string $scope ): array {
		$answers = array();

		foreach ( $this->controls->all() as $control ) {
			if ( $control->scope === $scope && null !== $control->value && ( $control->is_active() || $control->is_answered() ) ) {
				$answers[ $control->node->id ] = $control->value;
			}
		}

		return self::sorted( $answers );
	}

	/**
	 * @template TValue
	 * @param array<string, TValue> $map
	 * @return array<string, TValue>
	 */
	private static function sorted( array $map ): array {
		ksort( $map, SORT_STRING );

		return $map;
	}
}
