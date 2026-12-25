<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Evaluation;

use Casoware\CustomChoices\Engine\Definition\BoxNode;
use Casoware\CustomChoices\Engine\Definition\Effect;
use Casoware\CustomChoices\Engine\Definition\EffectType;
use Casoware\CustomChoices\Engine\Definition\FieldNode;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\ProductNode;
use Casoware\CustomChoices\Engine\Definition\Range;
use Casoware\CustomChoices\Engine\Definition\SlotNode;
use Casoware\CustomChoices\Engine\Node\NodeType;
use Casoware\CustomChoices\Engine\Selection\Choice;

/**
 * A node as it stands in one evaluation: what was submitted for it and what the rules did to it. A question about
 * a chosen product exists once per chosen product.
 *
 * Effects only ever take something away or ask for more, so their order does not matter.
 */
final class Control {
	private ?string $hidden   = null;
	private bool $required    = false;
	private ?string $disabled = null;
	private ?int $min_units   = null;
	private ?int $max_units   = null;

	/** @var array<string, string> Reason by option ID. */
	private array $hidden_options = array();

	/** @var array<string, string> Reason by option ID. */
	private array $refused_options = array();

	/** @var array<int, string> Reason by concrete product ID. */
	private array $refused_products = array();

	/**
	 * @param string                        $path    Occurrence path.
	 * @param string                        $scope   Path of the product that the question is about with a slash; empty for a question about the host.
	 * @param self|null                     $parent  The slot of that product.
	 * @param string|bool|list<string>|null $value   Normalized answer.
	 * @param list<Choice>                  $choices Chosen products, sorted by instance ID.
	 */
	public function __construct(
		public readonly Node $node,
		public readonly NodeType $type,
		public readonly string $path,
		public readonly string $scope,
		private readonly ?self $parent,
		public readonly string|bool|array|null $value,
		public readonly array $choices,
	) {}

	/**
	 * Path of the line that the lines of this control belong to.
	 */
	public function parent_path(): string {
		return '' === $this->scope ? Occurrence::HOST : substr( $this->scope, 0, -1 );
	}

	public function apply( Effect $effect, string $reason ): void {
		if ( null !== $effect->option ) {
			if ( EffectType::Hide === $effect->type ) {
				$this->hidden_options[ $effect->option ] ??= $reason;
			}

			$this->refused_options[ $effect->option ] ??= $reason;
			return;
		}

		match ( $effect->type ) {
			EffectType::Hide      => $this->hidden   ??= $reason,
			EffectType::Disable   => $this->disabled ??= $reason,
			EffectType::Require   => $this->required   = true,
			EffectType::AllowOnly => $this->refuse_products( array_diff( $this->candidate_ids(), $effect->products ), $reason ),
			EffectType::Exclude   => $this->refuse_products( $effect->products, $reason ),
			EffectType::Units     => $this->limit_units( $effect->min, $effect->max ),
		};
	}

	/**
	 * Withdrawn by the merchant, hidden by a rule, or a question about a product that cannot be chosen.
	 */
	public function is_hidden(): bool {
		return ! $this->node->visible || null !== $this->hidden || ( null !== $this->parent && ! $this->parent->is_active() );
	}

	/**
	 * Whether the control takes part: only then it can require, bill, ship or be read by a rule.
	 */
	public function is_active(): bool {
		return ! $this->is_hidden() && null === $this->disabled;
	}

	public function is_required(): bool {
		return ! $this->is_hidden() && ( $this->node->required || $this->required );
	}

	/**
	 * Why a rule hides or disables the control; empty when none does and for a control that the merchant has withdrawn.
	 */
	public function reason(): string {
		return $this->node->visible ? $this->hidden ?? $this->disabled ?? '' : '';
	}

	/**
	 * Options that the merchant offers and a rule hides.
	 *
	 * @return array<string, string> Reason by option ID.
	 */
	public function hidden_options(): array {
		$offered = $this->node instanceof FieldNode ? array_column( $this->node->visible_options(), null, 'id' ) : array();

		return array_intersect_key( $this->hidden_options, $offered );
	}

	/**
	 * Whether there is something that a rule would have to refuse. "No" is not.
	 */
	public function is_answered(): bool {
		return ( null !== $this->value && false !== $this->value ) || array() !== $this->choices;
	}

	/**
	 * Whether anything can be chosen, as far as the merchant and the rules decide.
	 */
	public function has_valid_choice(): bool {
		if ( ! $this->is_active() ) {
			return false;
		}

		if ( $this->node instanceof FieldNode && $this->node->is_choice() ) {
			$open = array_filter( $this->node->visible_options(), fn( $option ): bool => ! $this->is_option_refused( $option->id ) );

			return count( $open ) >= $this->node->least_answers();
		}

		if ( $this->node instanceof ProductNode ) {
			$units = $this->units();

			return array() !== array_diff( $this->candidate_ids(), array_keys( $this->refused_products ) ) && ( null === $units || $units->min <= $units->max );
		}

		return true;
	}

	public function is_option_hidden( string $id ): bool {
		return isset( $this->hidden_options[ $id ] );
	}

	public function is_option_refused( string $id ): bool {
		return isset( $this->refused_options[ $id ] );
	}

	public function option_reason( string $id ): string {
		return $this->refused_options[ $id ] ?? '';
	}

	public function is_product_refused( int $concrete_id ): bool {
		return isset( $this->refused_products[ $concrete_id ] );
	}

	public function product_reason( int $concrete_id ): string {
		return $this->refused_products[ $concrete_id ] ?? '';
	}

	/**
	 * Units of each chosen product that the merchant and the rules allow together; the range can be empty.
	 * Null for a kind without such a limit.
	 */
	public function units(): ?Range {
		$range = match ( true ) {
			$this->node instanceof SlotNode => $this->node->units->range,
			$this->node instanceof BoxNode  => new Range( 1, $this->node->fill->max ),
			default                         => null,
		};

		if ( null === $range ) {
			return null;
		}

		return new Range( max( $range->min, $this->min_units ?? $range->min ), min( $range->max, $this->max_units ?? $range->max ) );
	}

	/**
	 * What a rule reads: the answer, the chosen product, or all chosen products where there can be several.
	 *
	 * @return string|int|bool|list<string>|list<int>|null
	 */
	public function rule_value(): string|int|bool|array|null {
		if ( ! $this->is_active() ) {
			return null;
		}

		if ( ! $this->node instanceof ProductNode ) {
			return $this->value;
		}

		$ids = array_map( static fn( Choice $choice ): int => $choice->concrete_id(), $this->choices );

		return $this->node->is_multiple() && array() !== $ids ? $ids : $ids[0] ?? null;
	}

	/**
	 * How many products were chosen; for a box, how many units are in it.
	 */
	public function count(): int {
		if ( ! $this->is_active() ) {
			return 0;
		}

		return $this->node instanceof BoxNode ? $this->filled() : count( $this->choices );
	}

	/**
	 * Units of all chosen products together. At most 100 products with exact units fit an integer.
	 */
	public function filled(): int {
		return array_sum( array_map( static fn( Choice $choice ): int => $choice->units, $this->choices ) );
	}

	/**
	 * @return list<int>
	 */
	private function candidate_ids(): array {
		return array_map( static fn( $product ): int => $product->concrete_id(), $this->node->candidates() );
	}

	/**
	 * @param array<int, int> $ids
	 */
	private function refuse_products( array $ids, string $reason ): void {
		$this->refused_products += array_fill_keys( $ids, $reason );
	}

	private function limit_units( ?int $min, ?int $max ): void {
		$this->min_units = max( $this->min_units ?? 0, $min ?? 0 );
		$this->max_units = min( $this->max_units ?? PHP_INT_MAX, $max ?? PHP_INT_MAX );
	}
}
