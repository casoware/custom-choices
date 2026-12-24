<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit\Support;

use Casoware\CustomChoices\Engine\Catalog\Product;
use Casoware\CustomChoices\Engine\Catalog\StockPool;
use Casoware\CustomChoices\Engine\CatalogSnapshot;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Evaluator;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\Plan;
use Casoware\CustomChoices\Engine\PriceContext;
use Casoware\CustomChoices\Engine\Selection;
use Casoware\CustomChoices\Tests\Support\Vectors;
use DateTimeImmutable;

/**
 * Evaluates a vector with changes, for what the vectors themselves do not cover.
 */
final class Workbench {
	/** A definition that uses every node kind, price mode and unit basis. Its host is product 100 of the builder catalog. */
	public const WORKSHOP = <<<'JSON'
	{"schemaVersion": 1, "id": "workshop", "revision": 4, "preset": "guided", "targets": {"include": [{"productId": 100}], "exclude": []}, "nodes": [
		{"id": "intro", "kind": "display", "type": "heading", "label": "Your cable", "content": "Tell us what you need."},
		{"id": "name", "kind": "field", "type": "text", "label": "Name", "privacy": "private", "constraints": {"maxGraphemes": 12}, "bindings": [
			{"role": "setup", "productId": 602, "units": {"per": "group", "count": 1}, "price": {"mode": "catalog"}, "fulfillment": "virtual"}]},
		{"id": "notes", "kind": "field", "type": "textarea", "label": "Notes"},
		{"id": "cuts", "kind": "field", "type": "number", "label": "Cuts", "constraints": {"min": "0", "max": "9"}, "bindings": [
			{"role": "cut", "productId": 604, "units": {"per": "answer", "count": 2}, "price": {"mode": "percentOff", "bps": 3333}, "fulfillment": "virtual"}]},
		{"id": "tip", "kind": "field", "type": "amount", "label": "Contribution", "bindings": [
			{"role": "contribution", "productId": 605, "units": {"per": "group", "count": 1}, "price": {"mode": "answer"}, "fulfillment": "virtual"}]},
		{"id": "finish", "kind": "field", "type": "radio", "label": "Finish", "required": true, "options": [
			{"id": "plain", "label": "Plain", "outcome": "none"},
			{"id": "factory", "label": "Factory", "outcome": "base", "instruction": "Leave as delivered", "code": "FIN-0"},
			{"id": "polished", "label": "Polished", "outcome": "bindings", "code": "FIN-9", "bindings": [
				{"role": "polish", "productId": 604, "units": {"per": "host", "count": 1}, "price": {"mode": "percentOfHost", "basis": "regular", "bps": 333}, "fulfillment": "virtual"}]}]},
		{"id": "extras", "kind": "field", "type": "checkboxes", "label": "Extras", "constraints": {"maxSelected": 2}, "options": [
			{"id": "engrave", "label": "Engraving", "outcome": "bindings", "bindings": [
				{"role": "engrave", "productId": 603, "units": {"per": "host", "count": 1}, "price": {"mode": "percentPayable", "bps": 3333}, "fulfillment": "virtual"}]},
			{"id": "sleeve", "label": "Sleeve", "outcome": "bindings", "bindings": [
				{"role": "sleeve", "productId": 601, "units": {"per": "host", "count": 1}, "price": {"mode": "amountOff", "amount": 125}, "fulfillment": "installed"}]},
			{"id": "card", "label": "Card", "outcome": "base"}]},
		{"id": "rush", "kind": "field", "type": "toggle", "label": "Rush", "bindings": [
			{"role": "rush", "productId": 605, "units": {"per": "group", "count": 1}, "price": {"mode": "fixed", "amount": 999}, "fulfillment": "virtual"}]},
		{"id": "ends", "kind": "slot", "label": "Ends", "source": {"products": [
				{"productId": 200, "variationId": 201, "attributes": {"pa_end": "left"}}, {"productId": 200, "variationId": 202, "attributes": {"pa_end": "right"}}, {"productId": 203}]},
			"select": {"min": 0, "max": 3}, "units": {"per": "host", "min": 1, "max": 3, "step": 1, "default": 1}, "price": {"mode": "percentPayable", "bps": 6667}, "hostIncentive": {"percentOffBps": 333}, "link": "linked", "fulfillment": "installed",
			"children": [{"id": "mark", "kind": "field", "type": "text", "label": "Mark", "bindings": [
				{"role": "marking", "productId": 603, "units": {"per": "group", "count": 1}, "price": {"mode": "catalog"}, "fulfillment": "virtual"}]}]},
		{"id": "adapter", "kind": "slot", "label": "Adapter", "source": {"products": [{"productId": 300}]}, "select": {"min": 0, "max": 1}, "units": {"per": "group", "min": 1, "max": 5, "step": 2, "default": 1},
			"price": {"mode": "percentPayable", "basis": "regular", "bps": 9500, "saleCap": true}, "hostIncentive": {"amountOff": 150}, "link": "shopper", "fulfillment": "loose"},
		{"id": "box", "kind": "box", "label": "Spare ends", "fill": {"min": 2, "max": 4}, "source": {"products": [
				{"productId": 200, "variationId": 201, "attributes": {"pa_end": "left"}}, {"productId": 200, "variationId": 202, "attributes": {"pa_end": "right"}}]},
			"price": {"mode": "included"}, "fulfillment": "loose"}
	], "rules": [
		{"id": "rush-needs-name", "when": {"eq": [{"field": "rush"}, true]}, "then": [{"require": {"field": "name"}}], "reason": "We call you."},
		{"id": "plain-has-no-tip", "when": {"eq": [{"field": "finish"}, "plain"]}, "then": [{"hide": {"field": "tip"}}]},
		{"id": "many-spares", "when": {"gte": [{"count": "box"}, 3]}, "then": [{"units": {"slot": "ends", "max": 2}}], "reason": "There is no room for more."}
	]}
	JSON;

	/**
	 * @param string                           $id         Vector whose definition, first selection and catalog are used.
	 * @param string                           $definition RFC 6902 operations on the definition.
	 * @param string                           $selection  RFC 6902 operations on the selection.
	 * @param array<int, array<string, mixed>> $catalog    Changed columns of catalog rows.
	 * @param array<int, array<string, mixed>> $products   Changed properties of products in the snapshot.
	 * @param array<int, StockPool>            $pools      Replaced pools.
	 * @param array<int, int>                  $demand     Of other cart rows by stock owner.
	 * @param array<int, int>                  $units      Of other cart rows by product.
	 */
	public static function plan( string $id, string $definition = '[]', string $selection = '[]', array $catalog = array(), array $products = array(), array $pools = array(), array $demand = array(), array $units = array(), ?PriceContext $prices = null, string $now = '2026-12-24 12:00:00' ): Plan {
		$vector   = Vectors::get( $id );
		$input    = Vectors::patch( $vector->inputs[0], json_decode( $selection, false, 32, JSON_THROW_ON_ERROR ) );
		$document = Vectors::patch( $vector->documents[ $vector->inputs[0]->definitionRevision ], json_decode( $definition, false, 32, JSON_THROW_ON_ERROR ) );

		return self::evaluate( array( Definition::from_data( $document ) ), Selection::from_data( $input ), self::snapshot( $vector->catalog, $catalog, $products, $pools, $demand, $units ), $prices, $now );
	}

	/**
	 * @param list<Definition> $definitions
	 */
	public static function evaluate( array $definitions, Selection $selection, CatalogSnapshot $catalog, ?PriceContext $prices = null, string $now = '2026-12-24 12:00:00' ): Plan {
		return ( new Evaluator() )->evaluate( $definitions, $selection, $catalog, $prices ?? new PriceContext( 'USD', 2 ), new DateTimeImmutable( $now ) );
	}

	/**
	 * @param array<int, array<string, mixed>> $rows
	 * @param array<int, array<string, mixed>> $changes
	 * @param array<int, array<string, mixed>> $products
	 * @param array<int, StockPool>            $pools
	 * @param array<int, int>                  $demand
	 * @param array<int, int>                  $units
	 */
	public static function snapshot( array $rows, array $changes = array(), array $products = array(), array $pools = array(), array $demand = array(), array $units = array() ): CatalogSnapshot {
		foreach ( $changes as $id => $change ) {
			$rows[ $id ] = array_replace( $rows[ $id ], $change );
		}

		$snapshot = VectorCatalog::snapshot( $rows );
		$changed  = $snapshot->products;

		foreach ( $products as $id => $change ) {
			$changed[ $id ] = new Product( ...array_replace( get_object_vars( $changed[ $id ] ), $change ) );
		}

		return new CatalogSnapshot( $changed, array_replace( $snapshot->pools, $pools ), $demand, $units );
	}

	/**
	 * @return list<string> Code and path of every issue.
	 */
	public static function codes( Plan $plan ): array {
		return array_map( static fn( Issue $issue ): string => rtrim( "{$issue->error->value} {$issue->path}" ), $plan->issues );
	}

	/**
	 * @return array<string, int> Amounts by path.
	 */
	public static function amounts( Plan $plan ): array {
		return array_column( $plan->lines, 'amount', 'path' );
	}
}
