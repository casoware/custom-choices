<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Issue;

/**
 * The parts of a check, in the order of their products. Where nothing was checked yet, or not since something has
 * changed, there is a gap.
 *
 * @phpstan-import-type PartData from CheckedPart
 */
final class CheckedParts {
	/**
	 * @param list<CheckedPart> $parts
	 * @param bool              $is_comparing Whether the parts that are not current are being compared with the store.
	 */
	public function __construct( private array $parts = array(), public bool $is_comparing = false ) {}

	/**
	 * The first gap: the product before it, and the last one in it, null when it has no end. Null when there is no gap.
	 *
	 * @return array{int, int|null}|null
	 */
	public function gap(): ?array {
		$end = 0;

		foreach ( $this->parts as $part ) {
			if ( $part->after > $end ) {
				return array( $end, $part->after );
			}

			if ( null === $part->until ) {
				return null;
			}

			$end = $part->until;
		}

		return array( $end, null );
	}

	/** The last product that was checked, 0 for none, null when all were. A gap before it does not count. */
	public function reached(): ?int {
		return array() === $this->parts ? 0 : end( $this->parts )->until;
	}

	public function add( CheckedPart $part ): void {
		$this->parts[] = $part;
		usort( $this->parts, static fn( CheckedPart $a, CheckedPart $b ): int => $a->after <=> $b->after );
	}

	/** Leave a gap. */
	public function drop( CheckedPart $part ): void {
		$this->parts = array_values( array_filter( $this->parts, static fn( CheckedPart $one ): bool => $one->after !== $part->after ) );
	}

	/** The part is as it was when it was checked. */
	public function confirm( CheckedPart $part ): void {
		$this->parts = array_map( static fn( CheckedPart $one ): CheckedPart => $one->after === $part->after ? $one->marked( true ) : $one, $this->parts );
	}

	/** Time has passed, so that anything can have changed. */
	public function doubt(): void {
		$this->parts        = array_map( static fn( CheckedPart $part ): CheckedPart => $part->marked( false ), $this->parts );
		$this->is_comparing = false;
	}

	/** Somebody can have repaired what was wrong, also in a way that HostFacts does not show. */
	public function forget_problems(): void {
		$this->parts = array_values( array_filter( $this->parts, static fn( CheckedPart $part ): bool => array() === $part->problems && array() === $part->issues ) );
	}

	/**
	 * @return list<CheckedPart> Those to compare with the store.
	 */
	public function doubtful(): array {
		return array_values( array_filter( $this->parts, static fn( CheckedPart $part ): bool => ! $part->is_current ) );
	}

	/**
	 * @return list<Issue>
	 */
	public function issues(): array {
		return array_merge( ...array_column( $this->parts, 'issues' ) );
	}

	/**
	 * @return list<ProductProblem>
	 */
	public function problems(): array {
		return array_merge( ...array_column( $this->parts, 'problems' ) );
	}

	/**
	 * @return array{parts: list<PartData>, comparing: bool}
	 */
	public function to_array(): array {
		return array(
			'parts'     => array_map( static fn( CheckedPart $part ): array => $part->to_array(), $this->parts ),
			'comparing' => $this->is_comparing,
		);
	}

	/**
	 * @param array{parts: list<PartData>, comparing: bool} $data
	 */
	public static function from_array( array $data ): self {
		return new self( array_map( CheckedPart::from_array( ... ), $data['parts'] ), $data['comparing'] );
	}
}
