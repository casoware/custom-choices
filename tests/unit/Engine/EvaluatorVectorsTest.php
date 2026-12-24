<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit\Engine;

use Casoware\CustomChoices\Engine\Catalog\SalesMode;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\Plan;
use Casoware\CustomChoices\Engine\Plan\Answer;
use Casoware\CustomChoices\Engine\Plan\Change;
use Casoware\CustomChoices\Engine\Plan\Line;
use Casoware\CustomChoices\Engine\Plan\Package;
use Casoware\CustomChoices\Engine\Selection;
use Casoware\CustomChoices\Tests\Support\Vector;
use Casoware\CustomChoices\Tests\Support\Vectors;
use Casoware\CustomChoices\Tests\Unit\Support\MemoryCart;
use Casoware\CustomChoices\Tests\Unit\Support\VectorCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * The evaluation steps of the vectors, on plans and without a shop. Which vectors run is in the manifest.
 */
final class EvaluatorVectorsTest extends TestCase {
	/** Steps that happen in a running shop. They change no plan, so the suites with a store run them. */
	private const STEPS_OF_A_STORE = array( 'pay', 'checkDiscovery:601', 'refundConfiguredUnit:1', 'refundRemainingConfiguredUnitsExceptAdapter' );

	/** Results of those steps. Every other key of an expectation is asserted here. */
	private const RESULTS_OF_A_STORE = array( 'refunds', 'untouchedAccessory', 'postCouponSubtotal', 'discount', 'publicProductStatus', 'publicCollectionsContain601', 'authorizedPickerContains601', 'decrement601' );

	private Vector $vector;
	private MemoryCart $cart;

	/** @var list<Selection> */
	private array $selections;

	/** @var list<Issue> Of the last step that had any. */
	private array $issues = array();

	/** @var array<string, array<string, int>> Rows before that step. */
	private array $rows_before = array();

	/** @var array<string, array<string, int>> Rows of each group right after its commit. */
	private array $committed = array();

	private bool $is_checkout_blocked = false;
	private ?Plan $quote              = null;

	/** Last quote of a refused commit. */
	private ?Plan $new_quote = null;

	#[DataProvider( 'vectors' )]
	public function test_a_vector_is_evaluated_as_expected( Vector $vector ): void {
		$this->vector = $vector;
		$this->cart   = $this->new_cart();

		try {
			$this->selections = $vector->selections();
		} catch ( InvalidInput $error ) {
			$this->assert_error( $error->issues );
			return;
		}

		foreach ( array() === $vector->actions ? array( 'commit' ) : $vector->actions as $action ) {
			$this->rows_before = $this->cart->rows();
			$this->issues      = is_string( $action ) ? $this->step( $action ) : $this->change( $action );

			if ( array() !== $this->issues ) {
				break;
			}
		}

		if ( isset( $vector->expect['error'] ) ) {
			$this->assert_error( $this->issues );
			$this->assertSame( $this->rows_before, $this->cart->rows(), 'A refused step leaves the cart as it was' );
		} else {
			$this->assertSame( array(), array_map( static fn( Issue $issue ): array => $issue->to_array(), $this->issues ) );
		}

		foreach ( array_diff_key( $vector->expect, array_flip( array( 'error', 'path', 'owner', 'attribute', 'remaining', 'httpStatus', ...self::RESULTS_OF_A_STORE ) ) ) as $key => $expected ) {
			$this->assert_result( $key, $expected );
		}
	}

	/**
	 * @return array<string, array{Vector}>
	 */
	public static function vectors(): array {
		return Vectors::for_test( 'tests/unit/Engine/EvaluatorVectorsTest.php::test_a_vector_is_evaluated_as_expected' );
	}

	/**
	 * S15: the sleeve goes with its host and comes back with it.
	 */
	public function test_a_removed_group_comes_back_complete(): void {
		$this->vector = Vectors::get( 'S15' );
		$this->cart   = $this->new_cart();
		$this->cart->commit( 'A', $this->vector->selections()[0] );
		$plan = $this->cart->plans()['A']->canonical_json();

		$this->assertSame( array( 'A' => Change::None ), $this->cart->load()['changes'] );
		$this->cart->remove( 'A' );
		$this->assertCount( $this->vector->expect['remainingGroupRows'], $this->cart->rows() );
		$this->assertSame( array(), $this->cart->undo() );
		$this->assertCount( $this->vector->expect['restoredRows'], $this->cart->rows()['A'] );
		$this->assertSame( $plan, $this->cart->plans()['A']->canonical_json() );
	}

	/**
	 * V34, the half of the new engine: definitions built from the approved mapping charge what the source rows charged
	 * for every visible selection. The importer proves the other half with the prices it reads.
	 */
	public function test_mapped_dropdowns_charge_the_old_amounts(): void {
		$vector = Vectors::get( 'V34' );
		$cases  = array();
		$sum    = 0;

		foreach ( $vector->legacy['groups'] as $group ) {
			$host       = (int) $group['host'];
			$options    = array();
			$expected   = $group['required'] ? array() : array( '' => 0 );
			$variations = array_filter( $vector->catalog, static fn( array $row ): bool => ( $row['parent'] ?? null ) === $host );

			foreach ( $group['options'] as $index => [ $label, $amount, $visible ] ) {
				$cents     = (int) str_replace( '.', '', $amount );
				$options[] = array(
					'id'      => "o$index",
					'label'   => $label,
					'visible' => (bool) $visible,
				) + ( 0 === $cents ? array( 'outcome' => 'base' ) : array(
					'outcome'  => 'bindings',
					'bindings' => array(
						$this->mapped_binding(
							$vector->legacy['approvedMapping'][ $label ] ?? array(
								'role'      => 'old',
								'productId' => 810,
							),
							$cents
						),
					),
				) );

				if ( $visible ) {
					$expected[ "o$index" ] = $cents;
				}
			}

			$definition = Definition::from_data( json_decode( (string) json_encode( $this->imported( $host, (bool) $group['required'], $options ) ) ) );
			$cart       = new MemoryCart( array( $definition->key() => $definition ), $vector->catalog );

			foreach ( array() === $variations ? array( $host => null ) : $variations as $id => $row ) {
				foreach ( null === $row ? array( null ) : $vector->catalog[ $host ]['attributes']['pa_mount'] as $mount ) {
					foreach ( $expected as $option => $cents ) {
						foreach ( array( 1, 2 ) as $quantity ) {
							$plan = $cart->quote(
								Selection::of( $host, null === $row ? null : $id, null === $mount ? array() : array( 'pa_mount' => $mount ), $quantity, $definition->key(), '' === $option ? array() : array( 'mounting' => $option ), array(), array() )
							);

							$this->assertSame( ( $vector->catalog[ $id ]['active'] + $cents ) * $quantity, $plan->subtotal );
							$cases[ $host ] = ( $cases[ $host ] ?? 0 ) + 1;
							$sum           += $plan->subtotal;
						}
					}
				}
			}
		}

		$this->assertSame( $vector->expect['casesByHost'], $cases );
		$this->assertSame( $vector->expect['sumMinorUnits'], $sum );
		$this->assertSame( $vector->expect['cases'], array_sum( $cases ) );
	}

	/**
	 * @param array{role: string, productId: int} $mapping
	 * @return array<string, mixed>
	 */
	private function mapped_binding( array $mapping, int $cents ): array {
		return $mapping + array(
			'units'       => array(
				'per'   => 'host',
				'count' => 1,
			),
			'price'       => array(
				'mode'   => 'fixed',
				'amount' => $cents,
			),
			'fulfillment' => 'loose',
		);
	}

	/**
	 * @param list<array<string, mixed>> $options
	 * @return array<string, mixed>
	 */
	private function imported( int $host, bool $is_required, array $options ): array {
		return array(
			'schemaVersion' => 1,
			'id'            => "import$host",
			'revision'      => 1,
			'preset'        => 'fields',
			'targets'       => array(
				'include' => array( array( 'productId' => $host ) ),
				'exclude' => array(),
			),
			'nodes'         => array(
				array(
					'id'       => 'mounting',
					'kind'     => 'field',
					'type'     => 'select',
					'required' => $is_required,
					'options'  => $options,
				),
			),
			'rules'         => array(),
		);
	}

	private function new_cart(): MemoryCart {
		return new MemoryCart( $this->vector->definitions(), $this->vector->catalog, $this->vector->context['existingRetail'] ?? array(), $this->vector->context['existingDemand'] ?? array() );
	}

	/**
	 * @return list<Issue>
	 */
	private function step( string $action ): array {
		[ $name, $argument ] = array( ...explode( ':', $action ), null );
		$group               = $argument ?? 'A';

		switch ( $name ) {
			case 'commit':
				return $this->commit( $group, $this->selections[ 'B' === $group ? 1 : 0 ] ?? $this->selections[0] );
			case 'quote':
				$this->quote = $this->cart->quote( $this->selections[0] );
				return $this->quote->issues;
			case 'commitOldQuote':
				$this->new_quote = $this->cart->quote( $this->selections[0] );
				return $this->cart->commit( $group, $this->selections[0], $this->quote?->quote_fingerprint );
			case 'openHost':
			case 'refresh':
				$this->quote = $this->cart->quote( $this->selections[0] );
				return array();
			case 'recalculate':
			case 'restore':
				$this->cart->load();
				return array();
			case 'openEdit':
				$this->selections = array( $this->cart->selection( $group ) );
				return array();
			case 'commitNoChanges':
				return $this->cart->replace( $group, $this->selections[0] );
			case 'checkout':
				$loaded                    = $this->cart->load();
				$this->is_checkout_blocked = array() !== array_intersect( array( Change::Blocked->value, Change::Dearer->value ), array_column( $loaded['changes'], 'value' ) );
				return $loaded['issues'];
			case 'reorder':
				$ordered    = array_map( static fn( Plan $plan ): Selection => $plan->selection, $this->cart->plans() );
				$this->cart = $this->new_cart();
				return array_merge( ...array_map( $this->commit( ... ), array_keys( $ordered ), $ordered ) );
			default:
				$this->assertContains( $action, self::STEPS_OF_A_STORE );
				return array();
		}
	}

	/**
	 * @return list<Issue>
	 */
	private function commit( string $group, Selection $selection ): array {
		$issues = $this->cart->commit( $group, $selection );

		$this->committed[ $group ] = $this->cart->rows()[ $group ] ?? array();

		return $issues;
	}

	/**
	 * @return list<Issue>
	 */
	private function change( stdClass $action ): array {
		$issues = array();

		foreach ( get_object_vars( $action ) as $name => $value ) {
			$group = explode( ':', $name )[1] ?? 'A';

			match ( explode( ':', $name )[0] ) {
				'updateCatalog'   => $this->cart->change_catalog( array_map( get_object_vars( ... ), get_object_vars( $value ) ) ),
				'changeActive'    => $this->cart->change_catalog( array_map( static fn( int $active ): array => array( 'active' => $active ), get_object_vars( $value ) ) ),
				'publishRevision' => $this->cart->publish( $this->vector->published( $value ) ),
				'editQuantity'    => $issues = $this->cart->replace( $group, $this->cart->selection( $group )->with_quantity( $value ) ),
				'edit'            => $issues = $this->cart->replace( $group, $this->edited( $this->cart->selection( $group ), $value ) ),
				default           => $this->fail( "No action $name" ),
			};
		}

		return $issues;
	}

	private function edited( Selection $selection, stdClass $answers ): Selection {
		$data = json_decode( $selection->canonical_json(), false, 16, JSON_THROW_ON_ERROR );

		foreach ( get_object_vars( $answers ) as $node => $answer ) {
			$data->answers->{$node} = $answer;
		}

		return Selection::from_data( $data );
	}

	/**
	 * @param list<Issue> $issues
	 */
	private function assert_error( array $issues ): void {
		$this->assertNotSame( array(), $issues, 'An error was expected' );
		$expected = array_intersect_key( $this->vector->expect, array_flip( array( 'error', 'path', 'owner', 'attribute', 'remaining', 'httpStatus' ) ) );
		$actual   = array_intersect_key( $issues[0]->to_array(), $expected );
		ksort( $expected );
		ksort( $actual );

		$this->assertSame( $expected, $actual );
	}

	private function assert_result( string $key, mixed $expected ): void {
		$plans  = $this->cart->plans();
		$first  = $plans['A'] ?? null;
		$actual = match ( $key ) {
			'addedRows'            => count( $this->cart->rows() ) - count( $this->rows_before ),
			'unchanged'            => $this->rows_before === $this->cart->rows(),
			'checkoutBlocked'      => $this->is_checkout_blocked,
			'remainingGroupRows'   => count( $this->cart->rows()['A'] ),
			'newSubtotal'          => $this->new_quote?->subtotal,
			'groups'               => count( $plans ),
			'preCouponSubtotal'    => self::subtotal( $plans ),
			'groupSubtotals'       => array_map( static fn( Plan $plan ): ?int => $plan->subtotal, $plans ),
			'retailLineAmount'     => $this->cart->retail_amount(),
			'cartSubtotal'         => self::subtotal( $plans ) + $this->cart->retail_amount(),
			'cartDemand'           => $this->cart->total_demand(),
			'demand'               => self::demand( $plans ),
			'lines', 'linesPerGroup' => array_column( $first->lines ?? array(), 'amount', 'path' ),
			'rows'                 => array_values( array_unique( array_map( self::rows( ... ), $plans ), SORT_REGULAR ) ),
			'answers'              => $first?->selection->answers,
			'restoredChildAnswers' => array_filter( array_column( $first->selection->choices ?? array(), 'answers', 'path' ) ),
			'attributeValues'      => array_values( array_map( static fn( Plan $plan ): string => (string) current( $plan->selection->attributes ), $plans ) ),
			'definitionRevision'   => $this->cart->selection( 'A' )->revisions,
			'unchangedGroups'      => array_keys( array_filter( $plans, fn( Plan $plan, string $name ): bool => array( $this->committed[ $name ], $this->selections[1]->answers ) === array( self::amounts( $plan ), $plan->selection->answers ), ARRAY_FILTER_USE_BOTH ) ),
			'fulfillment'          => array_filter( array_map( static fn( Line $line ): ?string => $line->fulfillment?->value, array_column( $first->lines ?? array(), null, 'path' ) ) ),
			'independentPaths'     => self::paths( $first, true ),
			'linkedPaths'          => self::paths( $first, false ),
			'identity'             => array_map( static fn( Line $line ): array => (array) $line->product->to_array(), array_column( $first->lines ?? array(), null, 'path' ) ),
			'recordedAnswers'      => array_map( static fn( Answer $answer ): array => $answer->to_array(), array_column( $first->answers ?? array(), null, 'path' ) ),
			'selectableOnHost'     => $this->is_selectable( 'sleeve' ),
			'assembledTotalGrams'  => $this->grams( $first, Package::ASSEMBLY ),
			'assembledUnitGrams'   => intdiv( $this->grams( $first, Package::ASSEMBLY ), $first->packages[0]->containers ?? 1 ),
			'separateTotalGrams'   => $this->grams( $first, Package::SEPARATE ),
			'totalGrams'           => $this->grams( $first, Package::ASSEMBLY ) + $this->grams( $first, Package::SEPARATE ),
			default                => $this->fail( "Nothing compares $key" ),
		};

		if ( 'rows' === $key ) {
			$expected = array( $expected );
		}

		if ( in_array( $key, array( 'identity', 'recordedAnswers' ), true ) ) {
			foreach ( $expected as $path => $facts ) {
				foreach ( $facts as $name => $fact ) {
					$this->assertSame( $fact, is_object( $actual[ $path ][ $name ] ) ? (array) $actual[ $path ][ $name ] : $actual[ $path ][ $name ], "$key $path $name" );
				}
			}
			return;
		}

		if ( is_array( $expected ) && ! array_is_list( $expected ) ) {
			ksort( $expected );
			ksort( $actual );
		}

		$this->assertSame( $expected, $actual, $key );
	}

	/**
	 * @param array<string, Plan> $plans
	 */
	private static function subtotal( array $plans ): int {
		return array_sum( array_map( static fn( Plan $plan ): int => $plan->subtotal ?? 0, $plans ) );
	}

	/**
	 * @param array<string, Plan> $plans
	 * @return array<int, int>
	 */
	private static function demand( array $plans ): array {
		$sum = array();

		foreach ( $plans as $plan ) {
			foreach ( $plan->demand as $demand ) {
				$sum[ $demand->owner_id ] = ( $sum[ $demand->owner_id ] ?? 0 ) + $demand->units;
			}
		}

		return $sum;
	}

	/**
	 * @return list<array{string, int, int, int}>
	 */
	private static function rows( Plan $plan ): array {
		return array_map( static fn( Line $line ): array => array( $line->path, $line->product->concrete_id(), $line->units, $line->amount ), $plan->lines );
	}

	/**
	 * @return array<string, int>
	 */
	private static function amounts( Plan $plan ): array {
		return array_column( $plan->lines, 'amount', 'path' );
	}

	/**
	 * @return list<string>
	 */
	private static function paths( ?Plan $plan, bool $independent ): array {
		return array_column( array_filter( $plan->lines ?? array(), static fn( Line $line ): bool => 'host' !== $line->path && $independent === $line->independent ), 'path' );
	}

	private function is_selectable( string $path ): bool {
		$this->assertSame( SalesMode::ComponentOnly, VectorCatalog::snapshot( $this->vector->catalog )->products[601]->sales_mode );

		foreach ( $this->quote->controls ?? array() as $control ) {
			if ( $control->path === $path ) {
				return $control->visible && $control->enabled && true === $control->details['products'][0]['available'];
			}
		}

		return false;
	}

	private function grams( ?Plan $plan, string $package ): int {
		return array_column( $plan->packages ?? array(), 'grams', 'id' )[ $package ] ?? 0;
	}
}
