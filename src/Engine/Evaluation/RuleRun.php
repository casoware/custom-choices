<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Evaluation;

use Casoware\CustomChoices\Engine\Definition\Effect;
use Casoware\CustomChoices\Engine\Definition\Operand;
use Casoware\CustomChoices\Engine\Definition\OperandSource;
use Casoware\CustomChoices\Engine\Definition\Rule;
use Casoware\CustomChoices\Engine\Definition\Unknown;
use Casoware\CustomChoices\Engine\PriceContext;
use Casoware\CustomChoices\Engine\Selection;
use DateTimeInterface;

/**
 * Applies rules to the controls. The rules have to come in the order of the rule graph.
 *
 * A rule that reads a question about a chosen product is evaluated for each product that was asked, and there it
 * only touches the questions about the same product. A rule cannot compare questions about products of two slots
 * that both take several: such a value is unknown and the rule does not hold.
 */
final readonly class RuleRun {
	public function __construct( private Controls $controls, private Selection $selection, private PriceContext $prices, private DateTimeInterface $now ) {}

	/**
	 * @param list<Rule> $rules
	 * @return list<array{rule: string, scope: string, holds: bool|null}> What happened, for staff.
	 */
	public function apply( array $rules ): array {
		$trace = array();

		foreach ( $rules as $rule ) {
			foreach ( $this->scopes( $rule ) as $scope ) {
				$holds   = $rule->when->evaluate( fn( Operand $operand ): string|int|bool|array|Unknown|null => $this->value( $operand, $scope ), $this->now );
				$trace[] = array(
					'rule'  => $rule->id,
					'scope' => $scope,
					'holds' => $holds,
				);

				foreach ( true === $holds ? $rule->effects : array() as $effect ) {
					$this->apply_effect( $effect, $scope, $rule->reason );
				}
			}
		}

		return $trace;
	}

	/**
	 * @return list<string> The products that the rule is about, as scopes; one empty scope when it is about the whole build.
	 */
	private function scopes( Rule $rule ): array {
		foreach ( $rule->when->operands() as $operand ) {
			$controls = $this->controls->of_node( $operand->node_id() ?? '' );

			if ( count( $controls ) > 1 ) {
				return array_map( static fn( Control $control ): string => $control->scope, $controls );
			}
		}

		return array( '' );
	}

	/**
	 * @return string|int|bool|list<string>|list<int>|Unknown|null
	 */
	private function value( Operand $operand, string $scope ): string|int|bool|array|Unknown|null {
		return match ( $operand->source ) {
			OperandSource::Attribute => $this->selection->attributes[ $operand->name ] ?? null,
			OperandSource::Customer  => array() === $this->prices->roles ? null : $this->prices->roles,
			OperandSource::Host      => match ( $operand->name ) {
				'quantity'    => $this->selection->quantity,
				'productId'   => $this->selection->host_id,
				'variationId' => $this->selection->variation_id,
				default       => Unknown::Value,
			},
			default                  => $this->control_value( $operand, $scope ),
		};
	}

	/**
	 * @return string|int|bool|list<string>|list<int>|Unknown|null
	 */
	private function control_value( Operand $operand, string $scope ): string|int|bool|array|Unknown|null {
		$controls = $this->controls_in( $operand->name, $scope );

		if ( count( $controls ) > 1 ) {
			return Unknown::Value;
		}

		if ( OperandSource::Count === $operand->source ) {
			return array() === $controls ? 0 : $controls[0]->count();
		}

		return array() === $controls ? null : $controls[0]->rule_value();
	}

	private function apply_effect( Effect $effect, string $scope, string $reason ): void {
		foreach ( $this->controls_in( $effect->node, $scope ) as $control ) {
			$control->apply( $effect, $reason );
		}
	}

	/**
	 * The controls of a node that belong to the scope, contain it or are inside it.
	 *
	 * @return list<Control>
	 */
	private function controls_in( string $node, string $scope ): array {
		return array_values( array_filter( $this->controls->of_node( $node ), static fn( Control $control ): bool => str_starts_with( $control->scope, $scope ) || str_starts_with( $scope, $control->scope ) ) );
	}
}
