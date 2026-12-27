<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Order;

use Casoware\CustomChoices\Cart\AnswerText;
use Casoware\CustomChoices\Cart\ChosenAttributes;
use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Engine\Evaluator;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Engine\Plan;
use Casoware\CustomChoices\Engine\Plan\Answer;
use Casoware\CustomChoices\Engine\Plan\Line;
use Casoware\CustomChoices\Engine\Plan\Package;
use JsonException;
use stdClass;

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
 * | planFingerprint, quoteFingerprint | Of the accepted plan. Null after private answers were removed               |
 * | currency, decimals        |                                                                                     |
 * | taxIncluded, taxRemoved   | Whether the amounts of the plan contain tax, and whether WooCommerce took it out    |
 * | priceList                 | Name of the customer's price list; empty for the ordinary prices                    |
 * | subtotal                  | Of the plan, before coupons and shipping                                            |
 * | answers                   | See Plan\Answer; private ones and those that were not given included. `erased` is   |
 * |                           | true when a private answer was removed later                                        |
 * | lines                     | See Plan\Line, with `role` and `item`                                               |
 * | lines.item                | What WooCommerce charged, always without tax: subtotal, discount and total, their   |
 * |                           | taxes, and `taxes` by rate. Null for a choice that is no item of the group          |
 * | lines.item.paid           | What the item has in the total of the order: `net`, `taxes` by rate, and `gross`,   |
 * |                           | the sum of both. The amounts above are rounded one by one; these add up over the    |
 * |                           | whole order. Null when WooCommerce has an amount that is not a number               |
 * | lines.shownIn             | Path of the line that shows this one as a choice, so that customers do not see an   |
 * |                           | item of its own. Missing for an item, and for everything in an older order          |
 * | lines.chosen              | Of such a line, `label` and `text` of each attribute that the customer chose.       |
 * |                           | Missing without any                                                                 |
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
					) + self::choice( $group, $line ),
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
	 * What a line needs that is a choice for the customer.
	 *
	 * @return array{shownIn?: string, chosen?: list<array{label: string, text: string}>}
	 */
	private static function choice( Group $group, Line $line ): array {
		$place  = $group->shown_in( $line->path );
		$chosen = null === $place ? array() : ChosenAttributes::of( $group->selection, $line->path, $line->product->product_id );

		return ( null === $place ? array() : array( 'shownIn' => $place ) ) + ( array() === $chosen ? array() : array( 'chosen' => $chosen ) );
	}

	/**
	 * @return self|null Null when the text is damaged or from a newer version of the plugin. Whoever reads a snapshot can
	 *                   rely on its lines and answers: a damaged one must not stop a page that shows the order.
	 */
	public static function from_json( string $json ): ?self {
		try {
			$data = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
		} catch ( JsonException ) {
			return null;
		}

		$is_readable = is_array( $data ) && is_int( $data['schema'] ?? null ) && $data['schema'] >= 1 && $data['schema'] <= self::SCHEMA
			&& is_string( $data['group'] ?? null ) && is_int( $data['groupRevision'] ?? null ) && is_string( $data['currency'] ?? null ) && is_int( $data['decimals'] ?? null )
			&& self::all( $data['lines'] ?? null, self::is_line( ... ) ) && self::all( $data['answers'] ?? null, self::is_answer( ... ) );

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
	 * Whether it was made of this version of a group with this plan, prices included. Nobody knows after a private answer
	 * was removed.
	 */
	public function is_of( Group $group, Plan $plan ): bool {
		return $this->group_id() === $group->id && $this->group_revision() === $group->version
			&& null !== $plan->quote_fingerprint && ( $this->data['quoteFingerprint'] ?? null ) === $plan->quote_fingerprint;
	}

	/**
	 * @return array<string, array<string, mixed>> By path, the host first.
	 */
	public function lines(): array {
		return array_column( $this->data['lines'], null, 'path' );
	}

	/**
	 * Which parcel a line was in, as named by Plan\Package.
	 *
	 * @return string|null Empty for what is not shipped. Null when the parcels cannot be read.
	 */
	public function package( string $path ): ?string {
		$packages = $this->data['packages'] ?? null;

		if ( ! is_array( $packages ) ) {
			return null;
		}

		foreach ( $packages as $package ) {
			if ( ! is_string( $package['id'] ?? null ) || ! is_array( $package['contents'] ?? null ) ) {
				return null;
			}

			if ( isset( $package['contents'][ $path ] ) ) {
				return $package['id'];
			}
		}

		return '';
	}

	/**
	 * How a line is supplied: `installed`, `loose` or `virtual`. A part that can be installed travels loose when the
	 * purchase said that all parts do.
	 *
	 * @return string|null Null for the host.
	 */
	public function supply( string $path ): ?string {
		$supply = $this->lines()[ $path ]['fulfillment'] ?? null;

		return 'installed' === $supply && Package::SEPARATE === $this->package( $path ) ? 'loose' : $supply;
	}

	/** What was chosen, as JSON. In the decoded data an empty object is an empty list, which means something else. */
	public function selection(): string {
		return Json::canonical( json_decode( $this->json, false, 512, JSON_THROW_ON_ERROR )->selection );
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

	public function has_private(): bool {
		return array() !== array_filter( $this->answers(), self::is_private( ... ) );
	}

	/** The same purchase without private answers. What was sold, and for how much, stays. */
	public function without_private(): self {
		if ( ! $this->has_private() ) {
			return $this;
		}

		// With objects as they are, because an empty one is not an empty list.
		$data = json_decode( $this->json, false, 512, JSON_THROW_ON_ERROR );

		foreach ( $data->answers as $answer ) {
			if ( ! self::is_private( (array) $answer ) ) {
				continue;
			}

			self::forget( $data->selection ?? null, (string) $answer->path );

			$answer->outcome      = Answer::OMITTED;
			$answer->value        = null;
			$answer->labels       = array();
			$answer->codes        = array();
			$answer->instructions = array();
			$answer->erased       = true;
		}

		// Whoever guesses an answer could check it with them.
		$data->planFingerprint  = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- Key of the format.
		$data->quoteFingerprint = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- Key of the format.

		$json = Json::canonical( $data );

		return new self( $json, json_decode( $json, true, 512, JSON_THROW_ON_ERROR ) );
	}

	/**
	 * Whether it is private and there is something to remove. An answer that does not say so counts as private.
	 *
	 * @param array<string, mixed> $answer
	 */
	private static function is_private( array $answer ): bool {
		return false !== ( $answer['private'] ?? true ) && Answer::OMITTED !== ( $answer['outcome'] ?? null );
	}

	/** Take a raw answer out of the selection: a question about the host, or one about a chosen product. */
	private static function forget( mixed $selection, string $path ): void {
		$owner = Group::owner_of( $path );

		if ( ! $selection instanceof stdClass ) {
			return;
		}

		if ( Group::HOST === $owner ) {
			unset( $selection->answers->{$path} );
			return;
		}

		foreach ( $selection->choices ?? array() as $choice ) {
			if ( ( $choice->path ?? null ) === $owner ) {
				unset( $choice->answers->{substr( $path, strlen( $owner ) + 1 )} );
			}
		}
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
		return AnswerText::of( $answer, $this->data['currency'], $this->data['decimals'] );
	}

	/**
	 * @param mixed                   $values
	 * @param callable( mixed ): bool $is
	 */
	private static function all( mixed $values, callable $is ): bool {
		return is_array( $values ) && array_is_list( $values ) && count( $values ) === count( array_filter( $values, $is ) );
	}

	private static function is_line( mixed $line ): bool {
		if ( ! is_array( $line ) || ! self::has_texts( $line, array( 'path', 'role', 'label', 'name' ) ) || ! is_int( $line['units'] ?? null ) || ! is_bool( $line['independent'] ?? null ) || ! is_bool( $line['perHost'] ?? false )
			|| ! is_string( $line['shownIn'] ?? '' ) || ! self::all( $line['chosen'] ?? array(), static fn( mixed $chosen ): bool => is_array( $chosen ) && self::has_texts( $chosen, array( 'label', 'text' ) ) ) ) {
			return false;
		}

		$product     = $line['product'] ?? null;
		$fulfillment = $line['fulfillment'] ?? null;

		return ( null === $fulfillment || is_string( $fulfillment ) ) && is_array( $product ) && self::has_texts( $product, array( 'effectiveSku' ) ) && is_int( $product['productId'] ?? null ) && is_int( $product['variationId'] ?? 0 ) && self::is_charge( $line['item'] ?? null );
	}

	/** What the item of a line cost, or nothing for a choice without an item. */
	private static function is_charge( mixed $item ): bool {
		$has_total = static fn( mixed $amounts ): bool => is_array( $amounts ) && is_int( $amounts['total'] ?? null );

		return null === $item || ( $has_total( $item ) && is_array( $item['taxes'] ?? null ) && self::all( array_values( $item['taxes'] ), $has_total ) );
	}

	private static function is_answer( mixed $answer ): bool {
		if ( ! is_array( $answer ) || ! self::has_texts( $answer, array( 'path', 'label', 'type', 'outcome' ) ) || ! array_key_exists( 'value', $answer ) ) {
			return false;
		}

		foreach ( array( 'labels', 'codes', 'instructions' ) as $list ) {
			if ( ! is_array( $answer[ $list ] ?? null ) || ! self::all( $answer[ $list ], is_string( ... ) ) ) {
				return false;
			}
		}

		$value = $answer['value'];

		return null === $value || is_string( $value ) || is_bool( $value ) || ( is_array( $value ) && self::all( $value, is_string( ... ) ) );
	}

	/**
	 * @param array<mixed> $values
	 * @param list<string> $keys
	 */
	private static function has_texts( array $values, array $keys ): bool {
		foreach ( $keys as $key ) {
			if ( ! is_string( $values[ $key ] ?? null ) ) {
				return false;
			}
		}

		return true;
	}
}
