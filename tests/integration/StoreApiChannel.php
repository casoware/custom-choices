<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Closure;
use RuntimeException;
use stdClass;

/** Requests to `cart/extensions`, as the script of the form and headless shops send them. */
final class StoreApiChannel implements Channel {
	/** @var array<string, array{selection: string, quoteFingerprint: string}> By name. */
	private array $offers = array();

	/**
	 * @param Closure $rest Of the test case.
	 */
	public function __construct( private readonly Closure $rest ) {}

	public function quote( string $name, string $selection ): void {
		$this->offers[ $name ] = $this->offer( $selection );
	}

	public function commit( string $name ): Answer {
		return $this->operate(
			array(
				'op'        => 'add',
				'requestId' => "request-of-$name",
			) + $this->offers[ $name ]
		);
	}

	public function edit( string $group_id, stdClass $answers ): Answer {
		$selection = json_decode( LiveCart::groups()->groups()[ $group_id ]->selection );

		foreach ( get_object_vars( $answers ) as $node => $answer ) {
			$selection->answers->{$node} = $answer;
		}

		return $this->operate( $this->change( 'replace', $group_id ) + $this->offer( Json::canonical( $selection ), $group_id ) );
	}

	public function choose( string $group_id, stdClass $choice ): Answer {
		$selection            = json_decode( LiveCart::groups()->groups()[ $group_id ]->selection );
		$selection->choices[] = $choice;

		return $this->operate( $this->change( 'replace', $group_id ) + $this->offer( Json::canonical( $selection ), $group_id ) );
	}

	public function quantity( string $group_id, int $quantity ): Answer {
		return $this->operate( $this->change( 'quantity', $group_id ) + array( 'quantity' => $quantity ) );
	}

	public function undo( string $group_id ): Answer {
		return $this->operate(
			array(
				'op'        => 'undo',
				'requestId' => 'request-undo',
				'groupId'   => $group_id,
			)
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function change( string $operation, string $group_id ): array {
		foreach ( ( $this->rest )( 'GET', '/wc/store/v1/cart' )->get_data()['extensions']->{'casoware-custom-choices'}['groups'] as $group ) {
			if ( $group_id === $group['id'] ) {
				return array(
					'op'           => $operation,
					'requestId'    => "request-$operation",
					'groupId'      => $group_id,
					'groupVersion' => $group['version'],
				);
			}
		}

		throw new RuntimeException( "The cart does not list $group_id" );
	}

	/**
	 * @return array{selection: string, quoteFingerprint: string}
	 */
	private function offer( string $selection, ?string $group_id = null ): array {
		$quote = ( $this->rest )(
			'POST',
			'/casoware-custom-choices/v1/quote',
			array(
				'sequence'  => 1,
				'selection' => json_decode( $selection ),
			) + ( null === $group_id ? array() : array( 'groupId' => $group_id ) )
		)->get_data();

		return array(
			'selection'        => $selection,
			'quoteFingerprint' => (string) ( $quote['quoteFingerprint'] ?? '' ),
		);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function operate( array $data ): Answer {
		$response = ( $this->rest )(
			'POST',
			'/wc/store/v1/cart/extensions',
			array(
				'namespace' => 'casoware-custom-choices',
				'data'      => $data,
			)
		);

		if ( 200 === $response->get_status() ) {
			return new Answer();
		}

		$error = $response->get_data();

		return new Answer( array( $error['message'] ), $error['data']['issues'], $response->get_status() );
	}
}
