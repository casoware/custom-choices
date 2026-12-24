<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Order;

use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Engine\Evaluator;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Engine\Plan;
use Casoware\CustomChoices\Engine\Plan\Answer;
use Casoware\CustomChoices\Engine\Plan\Line;
use JsonException;

/**
 * What a customer bought with one group: everything needed to read it when products, prices and definitions have
 * changed or are gone.
 *
 * It holds no IDs of order items, because WooCommerce creates the items of an unpaid order again. Items name their
 * path, and SnapshotRepository::items() finds them. Amounts are integers in minor units.
 *
 * | Key                       | Content                                                                             |
 * |---------------------------|-------------------------------------------------------------------------------------|
 * | schema, engine            | Versions of this format and of the evaluator                                        |
 * | group, groupRevision      | UUID; one more after every edit in the cart                                         |
 * | locale                    | Language of the labels                                                              |
 * | selection                 | Normalized, with `definitionRevision` and the raw answers                           |
 * | contentHashes             | SHA-256 by `id@revision`                                                            |
 * | planFingerprint, quoteFingerprint | Of the accepted plan                                                        |
 * | currency, decimals        |                                                                                     |
 * | taxIncluded, taxRemoved   | Whether the amounts of the plan contain tax, and whether WooCommerce took it out    |
 * | priceList                 | Name of the customer's price list; empty for the ordinary prices                    |
 * | subtotal                  | Of the plan, before coupons and shipping                                            |
 * | answers                   | See Plan\Answer; private ones and those that were not given included                |
 * | lines                     | See Plan\Line, with `role` and `item`                                               |
 * | lines.item                | What WooCommerce charged, always without tax: subtotal, discount and total, their   |
 * |                           | taxes, and `taxes` by rate. Null for a choice that is no item of the group          |
 * | adjustments, packages     | See Plan\Adjustment and Plan\Package                                                |
 * | independent               | Products that the customer chose here and bought as items of their own, when it was |
 * |                           | put into the cart. Missing without any. Such an item is not tied to the group and   |
 * |                           | says nothing about it. See Cart\Group::$apart                                       |
 *
 * A new key does not raise the schema version; a changed or removed one does.
 */
final readonly class Snapshot {
	public const SCHEMA = 1;

	/**
	 * @param array<string, mixed> $data Decoded JSON.
	 */
	private function __construct(
		private string $json,
		public array $data,
	) {}

	/**
	 * @param Group                               $group As it was in the cart.
	 * @param Plan                                $plan  That the rows of the group were charged with.
	 * @param array<string, array<string, mixed>> $items What WooCommerce charged, by path. See Recorder.
	 */
	public static function of( Group $group, Plan $plan, array $items, string $locale ): self {
		$all   = $plan->to_array();
		$basis = $plan->prices->basis();
		$json  = Json::canonical(
			array(
				'schema'        => self::SCHEMA,
				'engine'        => Evaluator::VERSION,
				'group'         => $group->id,
				'groupRevision' => $group->version,
				'locale'        => $locale,
				'lines'         => array_map(
					static fn( Line $line ): array => $line->to_array() + array(
						'role' => $group->role( $line->path ),
						'item' => $items[ $line->path ] ?? null,
					),
					$plan->lines
				),
				'subtotal'      => $plan->subtotal,
				'taxIncluded'   => $basis['taxIncluded'],
				'taxRemoved'    => $basis['taxRemoved'],
			) + ( array() === $group->apart ? array() : array( 'independent' => array_values( $group->apart ) ) ) + array_intersect_key( $all, array_flip( array( 'selection', 'contentHashes', 'planFingerprint', 'quoteFingerprint', 'currency', 'decimals', 'priceList', 'answers', 'adjustments', 'packages' ) ) )
		);

		return new self( $json, json_decode( $json, true, 512, JSON_THROW_ON_ERROR ) );
	}

	/**
	 * @return self|null Null when the text is damaged or from a newer version of the plugin.
	 */
	public static function from_json( string $json ): ?self {
		try {
			$data = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
		} catch ( JsonException ) {
			return null;
		}

		$is_readable = is_array( $data ) && is_int( $data['schema'] ?? null ) && $data['schema'] >= 1 && $data['schema'] <= self::SCHEMA
			&& is_string( $data['group'] ?? null ) && is_int( $data['groupRevision'] ?? null ) && is_array( $data['lines'] ?? null ) && is_array( $data['answers'] ?? null );

		return $is_readable ? new self( $json, $data ) : null;
	}

	/** The same purchase gives the same bytes. */
	public function to_json(): string {
		return $this->json;
	}

	public function group_id(): string {
		return $this->data['group'];
	}

	public function group_revision(): int {
		return $this->data['groupRevision'];
	}

	/**
	 * @return array<string, array<string, mixed>> By path, the host first.
	 */
	public function lines(): array {
		return array_column( $this->data['lines'], null, 'path' );
	}

	/**
	 * Every answer, for staff.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function answers(): array {
		return $this->data['answers'];
	}

	/**
	 * Answers for the customer and for other plugins: without private ones, codes and instructions.
	 *
	 * @return list<array{path: string, label: string, type: string, outcome: string, value: string|bool|list<string>|null, labels: list<string>}>
	 */
	public function public_answers(): array {
		$keys = array_flip( array( 'path', 'label', 'type', 'outcome', 'value', 'labels' ) );

		return array_values(
			array_map(
				static fn( array $answer ): array => array_intersect_key( $answer, $keys ),
				// An answer that does not say so counts as private.
				array_filter( $this->answers(), static fn( array $answer ): bool => false === ( $answer['private'] ?? true ) )
			)
		);
	}

	/**
	 * Those of some answers that belong to a line.
	 *
	 * @param list<array<string, mixed>> $answers Of this snapshot.
	 * @return list<array<string, mixed>>
	 */
	public static function about( string $path, array $answers ): array {
		return array_values( array_filter( $answers, static fn( array $answer ): bool => Group::owner_of( $answer['path'] ) === $path ) );
	}

	/**
	 * The answer in words, for people. Nothing for a question that was not answered.
	 *
	 * @param array<string, mixed> $answer Of this snapshot.
	 */
	public function text( array $answer ): string {
		$value = $answer['value'];

		return match ( true ) {
			Answer::OMITTED === $answer['outcome'] => '',
			array() !== $answer['labels']          => implode( ', ', $answer['labels'] ),
			true === $value                        => __( 'Yes', 'casoware-custom-choices' ),
			false === $value                       => __( 'No', 'casoware-custom-choices' ),
			'amount' === $answer['type']           => $this->money( (string) $value ),
			'number' === $answer['type']           => str_replace( '.', wc_get_price_decimal_separator(), (string) $value ),
			default                                => implode( ', ', (array) $value ),
		};
	}

	/** The way the shop writes prices, with the currency and the decimals of the purchase. */
	private function money( string $amount ): string {
		$format = array( 'currency' => $this->data['currency'] );

		if ( isset( $this->data['decimals'] ) ) {
			$format['decimals'] = $this->data['decimals'];
		}

		return html_entity_decode( wp_strip_all_tags( wc_price( (float) $amount, $format ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Before esc_html(), which takes an entity in the text for one of its own: `&amp;` on an engraving is five
	 * characters, not one.
	 */
	public static function literal( string $text ): string {
		return str_replace( '&', '&amp;', $text );
	}
}
