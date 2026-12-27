<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cart;

use Casoware\CustomChoices\Quote\Presentation;

/**
 * One configured product in the cart: the host and everything that belongs to it.
 */
final readonly class Group {
	/** The path of the host row. */
	public const HOST = 'host';

	/**
	 * @param string                                                                           $id        UUID that stays the same through every edit.
	 * @param int                                                                              $version   One more after every edit.
	 * @param string|null                                                                      $host_key  Cart key; null when the host is missing.
	 * @param array<string, string>                                                            $paths     Path by cart key, in the order of the cart.
	 * @param array<string, int>                                                               $amounts   Minor units by path, before coupons and in the price basis of the shop.
	 * @param array<string, int>                                                               $units     By path.
	 * @param int                                                                              $quantity  Of the host.
	 * @param string                                                                           $selection JSON; empty when the host is missing.
	 * @param array{fingerprint: string|null, basis: string, amounts: array<string, int>}|null $record    What the shopper accepted.
	 * @param array<string, array{int, int}>                                                   $independent Product and units by path of choices that became ordinary rows and that the
	 *                                                                                                    selection still names.
	 * @param array<string, array{path: string, label: string, name: string, productId: int, variationId: int|null, units: int}> $apart Everything that was
	 *                                                                                                    bought with the group as an ordinary row. The
	 *                                                                                                    shopper may have changed those rows since.
	 * @param string                                                                           $request   ID of the request that wrote this version.
	 * @param list<string>                                                                     $broken    Paths that are missing, there twice, or not as the host says.
	 * @param list<string>                                                                     $items     Paths of the parts that have a row of their own although an answer
	 *                                                                                                    adds them.
	 * @param Assessment|null                                                                  $assessment Null when the group was not evaluated in this request.
	 */
	public function __construct(
		public string $id,
		public int $version,
		public ?string $host_key,
		public array $paths,
		public array $amounts,
		public array $units,
		public int $quantity,
		public string $selection,
		public ?array $record,
		public array $independent,
		public array $apart,
		public string $request,
		public array $broken,
		public array $items,
		public ?Assessment $assessment = null,
	) {}

	public function is_complete(): bool {
		return array() === $this->broken;
	}

	/** Minor units of all rows. */
	public function subtotal(): int {
		return array_sum( $this->amounts );
	}

	public function state(): GroupState {
		return $this->assessment->state ?? ( $this->is_complete() ? GroupState::Ok : GroupState::Blocked );
	}

	/**
	 * What a row is in the build: `host`, the role of a bound product, or the ID of the slot that it was chosen in.
	 */
	public function role( string $path ): string {
		$scope = '';

		foreach ( $this->paths as $other ) {
			if ( str_starts_with( $path, "$other/" ) && strlen( $other ) >= strlen( $scope ) ) {
				$scope = "$other/";
			}
		}

		return (string) strtok( substr( $path, strlen( $scope ) ), '/' );
	}

	/**
	 * The row that shows a part as one of its choices. What is stored with the group says it, so it does not change
	 * when the group cannot be evaluated.
	 *
	 * @return string|null Path; null for a part with a row of its own, and for every part when the host is missing.
	 */
	public function shown_in( string $path ): ?string {
		$choices = null === $this->host_key ? null : json_decode( $this->selection, true )['choices'] ?? array();

		return is_array( $choices ) ? Presentation::shown_in( $path, array_column( $choices, 'path' ), $this->items ) : null;
	}

	/**
	 * The row that an answer is about: a question about a chosen product belongs to that product, any other to the
	 * host.
	 *
	 * @param string $question Path of the answer.
	 */
	public static function owner_of( string $question ): string {
		return str_contains( $question, '/' ) ? substr( $question, 0, (int) strrpos( $question, '/' ) ) : self::HOST;
	}

	/**
	 * What the shopper can do with the group now, as named by Operations.
	 *
	 * @return list<string>
	 */
	public function operations(): array {
		// Without a form there is nothing to choose again.
		$replace = false === $this->assessment?->has_form ? array() : array( 'replace' );

		return match ( true ) {
			null === $this->host_key                                         => array( 'remove' ),
			GroupState::Changed === $this->state()                           => array( ...$replace, 'remove', 'accept' ),
			array() === $replace && GroupState::Blocked === $this->state()   => array( 'remove' ),
			// Another quantity can help when the stock is short.
			$this->is_complete()                                             => array( ...$replace, 'quantity', 'remove' ),
			default                                                          => array( ...$replace, 'remove' ),
		};
	}

	/**
	 * Whether the shopper may take a row out by itself: the main product with everything, or a product that the build
	 * does not need. What is left of a group without its main product can go piece by piece.
	 */
	public function can_remove( string $path ): bool {
		return null === $this->host_key || self::HOST === $path
			|| ( in_array( 'quantity', $this->operations(), true ) && true === $this->assessment?->offer?->plan?->line( $path )?->removable );
	}

	/** Whether a row has a number that the shopper can change. The units of every part follow from the build. */
	public function can_count( string $path ): bool {
		return self::HOST === $path && in_array( 'quantity', $this->operations(), true );
	}

	/**
	 * The answers that belong to a row, without private ones.
	 *
	 * @return list<array{path: string, label: string, type: string, outcome: string, value: string|bool|list<string>|null, labels: list<string>}>
	 */
	public function answers( string $path ): array {
		return array_values(
			array_filter(
				$this->assessment?->offer?->plan?->public_answers() ?? array(),
				static fn( array $answer ): bool => self::owner_of( $answer['path'] ) === $path
			)
		);
	}

	public function with( Assessment $assessment ): self {
		return new self( ...array( 'assessment' => $assessment ) + get_object_vars( $this ) );
	}
}
