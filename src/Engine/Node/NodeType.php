<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Node;

use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Evaluation\Control;
use Casoware\CustomChoices\Engine\Evaluation\Occurrence;
use Casoware\CustomChoices\Engine\Evaluation\Showcase;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\Overflow;
use Casoware\CustomChoices\Engine\PriceContext;
use Casoware\CustomChoices\Engine\Validation\NodeKind;

/**
 * How nodes of one kind behave in an evaluation, besides how they are written.
 *
 * The evaluator does what all kinds have in common: it applies the rules, refuses answers to hidden or disabled
 * controls, asks for required ones, and resolves, counts and prices the lines. A new kind implements this
 * interface and is added with NodeKinds::with(); no other class changes.
 */
interface NodeType extends NodeKind {
	/**
	 * The one form in which an answer is compared, stored and shown. Null when it is no answer, such as an empty
	 * text. An answer that cannot be normalized is returned as it is; validate_answer() then refuses it.
	 * Only called for nodes that rules name as a field.
	 *
	 * @param string|bool|list<string> $given
	 * @return string|bool|list<string>|null
	 */
	public function normalize( Node $node, string|bool|array $given ): string|bool|array|null;

	/**
	 * What is wrong with the answer or the chosen products of an active control that has some, rules included.
	 *
	 * @return list<Issue>
	 */
	public function validate_answer( Control $control, PriceContext $prices ): array;

	/**
	 * The products that the valid answer buys, in the order of their bindings or instances.
	 *
	 * @return list<Occurrence>
	 * @throws Overflow When units or amounts are too large to be exact.
	 */
	public function lines( Control $control, PriceContext $prices ): array;

	/**
	 * What the shopper sees of the control, and what an order keeps of the answer.
	 */
	public function describe( Control $control, Showcase $showcase ): Description;
}
