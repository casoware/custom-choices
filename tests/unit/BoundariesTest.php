<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Runs bin/check-boundaries.php against sample source folders.
 */
final class BoundariesTest extends TestCase {
	private string $source;

	protected function setUp(): void {
		$this->source = sys_get_temp_dir() . '/cwchoice-boundaries-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->source );
	}

	protected function tearDown(): void {
		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $this->source, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $items as $item ) {
			$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}

		rmdir( $this->source );
	}

	public function test_allowed_uses_pass(): void {
		$this->sample(
			'Engine/Plan.php',
			<<<'PHP'
			namespace Casoware\CustomChoices\Engine;

			use DateTimeImmutable;
			use InvalidArgumentException;

			enum Role: string {
				case Loose = 'loose';
			}

			final class Plan {
				public const int LIMIT = PHP_INT_MAX;

				public function at( string $date, Role $role = Role::Loose ): DateTimeImmutable {
					if ( array() === array_filter( array( $role ), static fn( Role $r ): bool => true ) ) {
						throw new InvalidArgumentException( sprintf( '%d', self::LIMIT ) );
					}
					return new DateTimeImmutable( datetime: $date );
				}
			}
			PHP
		);
		$this->sample(
			'Cart/GroupCart.php',
			<<<'PHP'
			namespace Casoware\CustomChoices\Cart;

			use Casoware\CustomChoices\Quote\QuoteService;

			final class GroupCart {
				public function add( QuoteService $quotes ): void {
					wc_get_logger();
				}
			}
			PHP
		);

		$this->assertSame( array( 0, "Boundaries: 2 files, no violations.\n" ), $this->check() );
	}

	public function test_engine_may_not_reach_outside_php(): void {
		$this->sample(
			'Engine/Evaluator.php',
			<<<'PHP'
			namespace Casoware\CustomChoices\Engine;

			use WC_Product;
			use Casoware\CustomChoices\Storage\Definitions;

			final class Evaluator {
				public function run( WC_Product $product ): void {
					get_option( 'cwchoice_settings' );
					\apply_filters( 'cwchoice_plan_issues', ABSPATH );
					global $wpdb;
					echo $_POST['a'], time();
					new \DateTimeImmutable();
				}
			}
			PHP
		);

		$output = $this->failure();

		foreach (
			array(
				'may not mention WC_Product',
				'Engine may not use Storage',
				'may not mention get_option',
				'may not mention apply_filters',
				'may not mention ABSPATH',
				'may not use globals',
				'may not use $_POST',
				'may not call time',
				'may not read the clock',
			) as $expected
		) {
			$this->assertStringContainsString( $expected, $output );
		}
	}

	public function test_a_module_may_use_only_what_the_table_allows(): void {
		$this->sample(
			'Cart/Group.php',
			<<<'PHP'
			namespace Casoware\CustomChoices\Cart;

			use Casoware\CustomChoices\Order\SnapshotRepository;
			use Casoware\CustomChoices\{Admin\Library, Quote\QuoteService};

			final class Group {
				public function run(): void {
					new \Casoware\CustomChoices\Refund\RefundPlanner();
					call_user_func( 'Casoware\CustomChoices\Rest\Routes::register' );
					\Casoware\CustomChoices\Plugin::boot();
				}
			}
			PHP
		);
		$this->sample( 'Updater/Extra.php', "namespace Casoware\\CustomChoices\\Updater;\n\nuse Casoware\\CustomChoices\\Requirements;\n" );
		$this->sample( 'Helpers/Text.php', "namespace Casoware\\CustomChoices\\Helpers;\n" );

		$output = $this->failure();

		foreach (
			array(
				'Cart may not use Order',
				'Cart may not use Admin',
				'Cart may not use Refund',
				'Cart may not use Rest',
				'Cart may not use Casoware\CustomChoices\Plugin',
				'Updater may not use Casoware\CustomChoices\Requirements',
				'Helpers is not a module',
			) as $expected
		) {
			$this->assertStringContainsString( $expected, $output );
		}

		$this->assertStringNotContainsString( 'may not use Quote', $output );
	}

	private function sample( string $file, string $code ): void {
		$path = "{$this->source}/$file";

		if ( ! is_dir( dirname( $path ) ) ) {
			mkdir( dirname( $path ) );
		}

		file_put_contents( $path, "<?php\n$code\n" );
	}

	private function failure(): string {
		[ $status, $output ] = $this->check();

		$this->assertSame( 1, $status, $output );

		return $output;
	}

	/**
	 * @return array{int, string} Exit status and everything printed.
	 */
	private function check(): array {
		$command = array_map( 'escapeshellarg', array( PHP_BINARY, dirname( __DIR__, 2 ) . '/bin/check-boundaries.php', $this->source ) );

		exec( implode( ' ', $command ) . ' 2>&1', $lines, $status ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- The checker is a command line tool.

		return array( $status, implode( "\n", $lines ) . "\n" );
	}
}
