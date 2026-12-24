<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Casoware\CustomChoices\Clock;
use Casoware\CustomChoices\Engine\Json;

/**
 * What was decided and done about one product, by whom and when. It is kept with the product, so that a removed
 * product takes it along.
 */
final readonly class HostRecord {
	private const FORMAT = 1;

	/** Entries of the history that are kept. */
	private const HISTORY = 100;

	/**
	 * @param array<array-key, array<int, Decision>>            $mapping  By field ID and option index.
	 * @param array{digest: string, lock: int|null}|null     $approval Of the plan of this host. `lock` is the version of its definition then.
	 * @param array{digest: string, document: string}|null   $applied  What the stored draft was made from, and its hash.
	 * @param array{backup: string|null}|null                $active   Since the switch: the digest of the metadata that was put aside, null when there was none.
	 * @param string|null                                    $pending  `activate` or `roll_back` while one is under way.
	 * @param list<array{event: string, by: int, at: string}> $history  Oldest first.
	 */
	public function __construct(
		public int $host_id,
		public array $mapping = array(),
		public ?array $approval = null,
		public ?array $applied = null,
		public ?array $active = null,
		public ?string $pending = null,
		public array $history = array(),
	) {}

	/**
	 * A copy with changes.
	 *
	 * @param string|null          $event   For the history.
	 * @param array<string, mixed> $changes By property.
	 */
	public function with( ?string $event, array $changes ): self {
		if ( null !== $event ) {
			$entry = array(
				'event' => $event,
				'by'    => get_current_user_id(),
				'at'    => Clock::now()->format( 'Y-m-d\TH:i:s\Z' ),
			);

			$changes['history'] = array_slice( array( ...$this->history, $entry ), -self::HISTORY );
		}

		return new self( ...array_replace( get_object_vars( $this ), $changes ) );
	}

	/** Whether the approved plan is the one that the draft was made from. */
	public function is_applied(): bool {
		return null !== $this->applied && ( $this->approval['digest'] ?? null ) === $this->applied['digest'];
	}

	/** The last time that something happened. */
	public function last( string $event ): ?string {
		$found = array_filter( $this->history, static fn( array $entry ): bool => $event === $entry['event'] );

		return end( $found )['at'] ?? null;
	}

	public function to_json(): string {
		return Json::canonical(
			array(
				'format'   => self::FORMAT,
				'host'     => $this->host_id,
				'mapping'  => PlannedHost::plain( $this->mapping ),
				'approval' => $this->approval,
				'applied'  => $this->applied,
				'active'   => $this->active,
				'pending'  => $this->pending,
				'history'  => $this->history,
			)
		);
	}

	/** A record that belongs to another product, such as the one that this is a copy of, counts as none. */
	public static function from_json( int $host_id, ?string $json ): self {
		$data = null === $json ? null : json_decode( $json, true );

		if ( ! is_array( $data ) || array( self::FORMAT, $host_id ) !== array( $data['format'] ?? null, $data['host'] ?? null ) ) {
			return new self( $host_id );
		}

		$mapping = array();

		foreach ( $data['mapping'] as $field_id => $decisions ) {
			$mapping[ (string) $field_id ] = array_filter( array_map( Decision::from_array( ... ), $decisions ) );
		}

		return new self( $host_id, $mapping, $data['approval'], $data['applied'], $data['active'], $data['pending'], $data['history'] );
	}
}
