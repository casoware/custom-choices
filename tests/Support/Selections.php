<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Support;

/** Submitted selections of the two hosts of the vectors that the cart tests use. */
final class Selections {
	/**
	 * C01 with changes: a long cable with sleeve, label and adapter, 121.20 for two.
	 *
	 * @param array<string, mixed> $answers Added to the answers, or replacing them.
	 */
	public static function cable( int $quantity = 2, array $answers = array(), bool $has_offer = true ): string {
		return (string) wp_json_encode(
			array(
				'hostId'             => 100,
				'variationId'        => 101,
				'attributes'         => array( 'pa_finish' => 'black' ),
				'quantity'           => $quantity,
				'definitionRevision' => 'cable@7',
				'answers'            => $answers + array(
					'length' => 'long',
					'sleeve' => true,
					'label'  => 'BENCH',
				),
				'choices'            => $has_offer ? array(
					array(
						'path'      => 'offer',
						'productId' => 300,
						'units'     => 1,
					),
				) : array(),
			)
		);
	}

	/** A lamp with a fitted clip, 40.00 each. */
	public static function lamp( int $quantity = 1, string $mounting = 'fitted' ): string {
		return (string) wp_json_encode(
			array(
				'hostId'             => 800,
				'variationId'        => 801,
				'attributes'         => array( 'pa_mount' => 'desk' ),
				'quantity'           => $quantity,
				'definitionRevision' => 'lamp@1',
				'answers'            => array( 'mounting' => $mounting ),
				'choices'            => array(),
			)
		);
	}
}
