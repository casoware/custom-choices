<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Cart\Outcome;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use stdClass;

/** The service itself, without a channel. The others have to give what it gives. */
final class ServiceChannel implements Channel {
	/** @var array<string, array{string, string}> Selection and fingerprint by name. */
	private array $offers = array();

	public function quote( string $name, string $selection ): void {
		$this->offers[ $name ] = array( $selection, LiveCart::fingerprint( $selection ) );
	}

	public function commit( string $name ): Answer {
		return self::answer( LiveCart::groups()->add( "request-of-$name", ...$this->offers[ $name ] ) );
	}

	public function edit( string $group_id, stdClass $answers ): Answer {
		$group     = LiveCart::groups()->groups()[ $group_id ];
		$selection = json_decode( $group->selection );

		foreach ( get_object_vars( $answers ) as $node => $answer ) {
			$selection->answers->{$node} = $answer;
		}

		return self::replace( $group, $selection );
	}

	public function choose( string $group_id, stdClass $choice ): Answer {
		$group                = LiveCart::groups()->groups()[ $group_id ];
		$selection            = json_decode( $group->selection );
		$selection->choices[] = $choice;

		return self::replace( $group, $selection );
	}

	private static function replace( Group $group, stdClass $selection ): Answer {
		$json = Json::canonical( $selection );

		return self::answer( LiveCart::groups()->replace( 'request-edit', $group->id, $group->version, $json, LiveCart::fingerprint( $json, $group->id ) ) );
	}

	public function quantity( string $group_id, int $quantity ): Answer {
		return self::answer( LiveCart::groups()->quantity( 'request-quantity', $group_id, LiveCart::groups()->groups()[ $group_id ]->version, $quantity ) );
	}

	public function undo( string $group_id ): Answer {
		return self::answer( LiveCart::groups()->undo( 'request-undo', $group_id ) );
	}

	private static function answer( Outcome $outcome ): Answer {
		return null === $outcome->rejection ? new Answer() : new Answer( $outcome->rejection->messages(), $outcome->rejection->details(), $outcome->rejection->http_status() );
	}
}
