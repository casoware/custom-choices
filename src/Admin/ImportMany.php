<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Import\HostState;
use Casoware\CustomChoices\Import\Importer;
use Casoware\CustomChoices\Import\ImportRefused;
use Casoware\CustomChoices\Import\NotAllowed;
use Casoware\CustomChoices\Import\Problem;
use Casoware\CustomChoices\Storage\Refused;
use Throwable;

/**
 * One step for several products of the list. Each product takes it by itself, exactly as on its own screen, so that a
 * refusal of one leaves that one as it was and does not stop the others.
 *
 * @phpstan-type Said array{is_done: bool, text: string, repair: int|null}
 */
final readonly class ImportMany {
	public const APPROVE   = 'approve';
	public const PREPARE   = 'apply';
	public const BOTH      = 'approve_apply';
	public const GO_LIVE   = 'activate';
	public const GO_BACK   = 'roll_back';
	public const SWITCHING = array( self::GO_LIVE, self::GO_BACK );

	/** The ticks of a user, and what happened to these products. */
	private const KEPT = 'cwchoice_import_chosen_';

	/** Seconds after which no further product is started. Many servers end a request after 30. */
	private const SECONDS = 10;

	public function __construct( private Importer $importer ) {}

	/**
	 * @param list<int>        $ids  Products that are ticked.
	 * @param array<int, Said> $said By product.
	 */
	public static function keep( array $ids, array $said = array() ): void {
		set_transient( self::KEPT . get_current_user_id(), array( $ids, $said ), HOUR_IN_SECONDS );
	}

	/**
	 * What keep() was told.
	 *
	 * @return array{list<int>, array<int, Said>}
	 */
	public static function kept(): array {
		$kept = get_transient( self::KEPT . get_current_user_id() );

		return is_array( $kept ) ? $kept : array( array(), array() );
	}

	/** The next page starts without ticks. */
	public static function forget(): void {
		delete_transient( self::KEPT . get_current_user_id() );
	}

	/**
	 * @param string             $operation One of the constants.
	 * @param list<int>          $ids       Products that take the step.
	 * @param list<int>          $kept      Products that stay ticked.
	 * @param array<int, string> $seen      Digest of the plan that the user saw, by product.
	 * @param array<int, int>    $carts     Open carts that the user knows of, by product.
	 * @return array{string, list<string>} See ImportForm::say(). What happened to each product is kept for the list.
	 */
	public function run( string $operation, array $ids, array $kept, array $seen = array(), array $carts = array() ): array {
		$end  = microtime( true ) + self::SECONDS;
		$said = array();
		$left = 0;
		self::keep( $kept );

		foreach ( $ids as $id ) {
			if ( microtime( true ) > $end ) {
				++$left;
				$said[ $id ] = self::said( false, __( 'Not done yet, because the time for one request was used up.', 'casoware-custom-choices' ) );
				continue;
			}

			$said[ $id ] = $this->treat( $operation, $id, $seen[ $id ] ?? '', $carts[ $id ] ?? 0 );
			// Whatever ends the request, the next page knows about those that are done.
			self::keep( $kept, $said );
		}

		self::keep( $kept, $said );
		$done  = count( array_filter( array_column( $said, 'is_done' ) ) );
		$stuck = count( $said ) - $done - $left;
		$lines = array( $done > 0 ? self::success( $operation, $done, array() === array_filter( array_keys( array_filter( $said, static fn( array $one ): bool => $one['is_done'] ) ), ImportText::is_unpublished( ... ) ) ) : '' );

		if ( $stuck > 0 ) {
			/* translators: %d: number of products. */
			$lines[] = sprintf( _n( '%d product was refused. Its row says why.', '%d products were refused. Their rows say why.', $stuck, 'casoware-custom-choices' ), $stuck );
		}

		if ( $left > 0 ) {
			/* translators: %d: number of products. */
			$lines[] = sprintf( _n( '%d product is left. It is still ticked: press the button again.', '%d products are left. They are still ticked: press the button again.', $left, 'casoware-custom-choices' ), $left );
		}

		return array( 0 === $stuck + $left ? 'success' : 'warning', array_values( array_filter( $lines ) ) );
	}

	/**
	 * @return Said
	 */
	private function treat( string $operation, int $id, string $seen, int $carts ): array {
		try {
			return self::said(
				true,
				match ( $operation ) {
					self::APPROVE => $this->approve( $id, $seen ),
					self::PREPARE => $this->prepare( $id ),
					self::BOTH    => $this->approve( $id, $seen ) . ' ' . $this->prepare( $id ),
					self::GO_LIVE => $this->go_live( $id, $carts > 0 ),
					default       => $this->go_back( $id, $carts > 0 ),
				}
			);
		} catch ( ImportRefused $refused ) {
			ImportActions::log_faults( $refused->problems, $id );
			$others = array_values( array_filter( $refused->problems, static fn( Problem $problem ): bool => ! in_array( $problem->reason, ImportSteps::UNDECIDED, true ) ) );
			$texts  = array_column( ImportText::lines( $others ), 0 );
			$repair = array_filter( array_map( static fn( Problem $problem ): ?int => in_array( $problem->reason, array( 'part_not_ready', 'product_not_ready' ), true ) ? $problem->number : null, $refused->problems ) );

			if ( $others !== $refused->problems ) {
				$texts[] = __( 'Not every option is decided.', 'casoware-custom-choices' );
			}

			if ( in_array( 'incomplete', array_column( $refused->problems, 'reason' ), true ) ) {
				$texts[] = __( 'Approve it on its own page.', 'casoware-custom-choices' );
			}

			return self::refused( $operation, implode( ' ', array_unique( $texts ) ), array_values( $repair )[0] ?? null );
		} catch ( NotAllowed ) {
			return self::refused( $operation, __( 'You are not allowed to edit this product.', 'casoware-custom-choices' ) );
		} catch ( Refused ) {
			return self::refused( $operation, __( 'Somebody else is working on it. Try it again.', 'casoware-custom-choices' ) );
		} catch ( Throwable $error ) {
			wc_get_logger()->error( "Import of product $id: {$error->getMessage()}", array( 'source' => 'casoware-custom-choices' ) );

			return self::refused( $operation, __( 'That did not work. The log of WooCommerce has the reason.', 'casoware-custom-choices' ) );
		}
	}

	/** Approving a second time would take back that the new options are prepared, so it is left out. */
	private function approve( int $id, string $seen ): string {
		$state = $this->importer->states( array( $id ) )[ $id ];

		if ( ! $state->is_switched() && in_array( ImportSteps::of( $state, $this->importer->plan( array( $id ) )->host( $id ) )->status, array( ImportSteps::APPROVED, ImportSteps::PREPARED ), true ) ) {
			return __( 'Was approved already.', 'casoware-custom-choices' );
		}

		$this->importer->approve( array( $id => $seen ) );

		return __( 'Approved.', 'casoware-custom-choices' );
	}

	private function prepare( int $id ): string {
		if ( $this->importer->states( array( $id ) )[ $id ]->is_switched() ) {
			ImportRefused::because( IssueCode::StaleRevision, (string) $id, 'switched' );
		}

		return array() === $this->importer->apply( array( $id ) ) ? __( 'Was prepared already.', 'casoware-custom-choices' ) : __( 'Prepared.', 'casoware-custom-choices' );
	}

	private function go_live( int $id, bool $knows_carts ): string {
		$text = $this->importer->activate( $id, $knows_carts ) ? __( 'Live.', 'casoware-custom-choices' ) : __( 'Was live already.', 'casoware-custom-choices' );

		return ImportText::is_unpublished( $id ) ? $text . ' ' . __( 'Shoppers see it once you publish the product.', 'casoware-custom-choices' ) : $text;
	}

	private function go_back( int $id, bool $knows_carts ): string {
		return $this->importer->roll_back( $id, $knows_carts ) ? __( 'Has its old dropdowns back.', 'casoware-custom-choices' ) : __( 'Has its old dropdowns already.', 'casoware-custom-choices' );
	}

	/**
	 * @return Said
	 */
	private static function said( bool $is_done, string $text, ?int $repair = null ): array {
		return array(
			'is_done' => $is_done,
			'text'    => $text,
			'repair'  => $repair,
		);
	}

	/**
	 * @param int|null $repair Product that has to be repaired.
	 * @return Said
	 */
	private static function refused( string $operation, string $cause, ?int $repair = null ): array {
		$text = match ( $operation ) {
			/* translators: %s: why. */
			self::APPROVE => __( 'Not approved: %s', 'casoware-custom-choices' ),
			/* translators: %s: why. */
			self::PREPARE, self::BOTH => __( 'Not prepared: %s', 'casoware-custom-choices' ),
			/* translators: %s: why. */
			default       => __( 'Not switched: %s', 'casoware-custom-choices' ),
		};

		return self::said( false, sprintf( $text, $cause ), $repair );
	}

	private static function success( string $operation, int $count, bool $all_seen ): string {
		$text = match ( $operation ) {
			/* translators: %d: number of products. */
			self::APPROVE => _n( '%d product is approved. Shoppers see no change.', '%d products are approved. Shoppers see no change.', $count, 'casoware-custom-choices' ),
			/* translators: %d: number of products. */
			self::PREPARE => _n( 'The new options of %d product are prepared. The old dropdowns stay for now.', 'The new options of %d products are prepared. The old dropdowns stay for now.', $count, 'casoware-custom-choices' ),
			/* translators: %d: number of products. */
			self::BOTH    => _n( '%d product is approved and prepared. The old dropdowns stay for now.', '%d products are approved and prepared. The old dropdowns stay for now.', $count, 'casoware-custom-choices' ),
			/* translators: %d: number of products. */
			self::GO_LIVE => $all_seen
				/* translators: %d: number of products. */
				? _n( '%d product is live. Shoppers see the new options.', '%d products are live. Shoppers see the new options.', $count, 'casoware-custom-choices' )
				/* translators: %d: number of products. */
				: _n( '%d product is live. Shoppers see it once you publish it.', '%d products are live. Shoppers see the unpublished ones once you publish them.', $count, 'casoware-custom-choices' ),
			/* translators: %d: number of products. */
			default       => _n( '%d product has its old dropdowns back, exactly as they were.', '%d products have their old dropdowns back, exactly as they were.', $count, 'casoware-custom-choices' ),
		};

		return sprintf( $text, $count );
	}

	/**
	 * What will happen to each of the ticked products, before it does.
	 *
	 * @param self::GO_LIVE|self::GO_BACK $operation
	 * @param int                         $page      Of the list, to go back to.
	 */
	public function render( string $operation, int $page ): void {
		$is_live = self::GO_LIVE === $operation;
		$ids     = array_values( array_intersect( self::kept()[0], $this->importer->ids() ) );
		$states  = $this->importer->states( $ids );
		$plan    = $is_live ? $this->importer->plan( $ids ) : null;
		$going   = array();
		$lines   = array();

		foreach ( $states as $id => $state ) {
			$host  = $plan?->host( $id );
			$steps = ImportSteps::of( $state, $host, null === $plan || null === $host || HostState::APPLIED !== $state->status() ? array() : $this->importer->holding( $plan, $host ) );
			$cause = null === $steps->cause ? '' : ImportText::problem( $steps->cause );
			$stays = match ( true ) {
				$is_live && ImportSteps::PREPARED === $steps->status => $cause,
				$is_live && ImportSteps::LIVE === $steps->status     => __( 'live already', 'casoware-custom-choices' ),
				$is_live                                             => '' === $cause ? ImportText::status( $steps, $id ) : $cause,
				in_array( $steps->status, array( ImportSteps::LIVE, ImportSteps::PAUSED ), true ) => '',
				$state->is_switched()                                => $cause,
				default                                              => __( 'not live', 'casoware-custom-choices' ),
			};

			$lines[ $id ] = $stays;

			if ( '' === $stays ) {
				$going[ $id ] = $this->importer->open_carts( $id );
			}
		}

		$title = $is_live ? __( 'Go live with the chosen products', 'casoware-custom-choices' ) : __( 'Go back to the old dropdowns for the chosen products', 'casoware-custom-choices' );
		printf( '<h1>%s</h1><p class="cwchoice-lead"><a href="%s">%s</a></p>', esc_html( $title ), esc_url( ImportPage::url( page: $page ) . '#cwchoice-products' ), esc_html__( 'Back to all products', 'casoware-custom-choices' ) );

		if ( array() === $lines ) {
			printf( '<p>%s</p>', esc_html__( 'Tick at least one product in the list first.', 'casoware-custom-choices' ) );

			return;
		}

		echo '<ul class="cwchoice-problems">';

		foreach ( $lines as $id => $stays ) {
			$goes = $is_live ? __( 'goes live', 'casoware-custom-choices' ) : __( 'gets its old dropdowns back', 'casoware-custom-choices' );
			$goes = $is_live && ImportText::is_unpublished( $id ) ? __( 'goes live. Shoppers see it once you publish the product.', 'casoware-custom-choices' ) : $goes;
			printf(
				'<li class="is-%s"><strong>%s</strong> %s</li>',
				'' === $stays ? 'done' : 'note',
				esc_html( self::name( $id ) ),
				/* translators: %s: why nothing happens to a product, such as "live already". */
				esc_html( '' === $stays ? $goes : sprintf( __( 'stays as it is: %s', 'casoware-custom-choices' ), $stays ) )
			);
		}

		echo '</ul>';

		if ( array() === $going ) {
			printf( '<p>%s</p>', esc_html__( 'There is nothing to do for these products.', 'casoware-custom-choices' ) );

			return;
		}

		ImportForm::open( 'switch_many' );
		printf( '<input type="hidden" name="way" value="%s"><input type="hidden" name="paged" value="%d">', esc_attr( $operation ), (int) $page );

		foreach ( $ids as $id ) {
			printf( '<input type="hidden" name="chosen[]" value="%d">', (int) $id );
		}

		foreach ( $going as $id => $carts ) {
			printf( '<input type="hidden" name="going[%d]" value="%d">', (int) $id, (int) $carts );
		}

		$known = array_filter( $going );

		if ( array() !== $known ) {
			printf(
				'<p><label><input type="checkbox" name="carts" value="1" required> %s</label></p>',
				/* translators: %s: names of products, each with a number of carts. */
				esc_html( sprintf( __( 'I know that open carts have these products: %s. Their shoppers may have to choose again.', 'casoware-custom-choices' ), implode( ', ', array_map( static fn( int $id, int $carts ): string => self::name( $id ) . " ($carts)", array_keys( $known ), $known ) ) ) )
			);
		}

		if ( $is_live ) {
			printf( '<p>%s</p>', esc_html__( 'Go live with one product first, look at it in the shop and place an order. Then do the rest together.', 'casoware-custom-choices' ) );
		} else {
			printf( '<p>%s</p>', esc_html__( 'Orders stay as they are. A cart with choices of the new options has to be put together again.', 'casoware-custom-choices' ) );
		}

		$button = $is_live
			/* translators: %d: number of products. */
			? _n( 'Go live with %d product', 'Go live with %d products', count( $going ), 'casoware-custom-choices' )
			/* translators: %d: number of products. */
			: _n( 'Go back to the old dropdowns for %d product', 'Go back to the old dropdowns for %d products', count( $going ), 'casoware-custom-choices' );
		printf( '<p><button class="button button-primary">%s</button></p>', esc_html( sprintf( $button, count( $going ) ) ) );
		ImportForm::close();
	}

	private static function name( int $id ): string {
		return html_entity_decode( ImportList::name( $id, null ), ENT_QUOTES, 'UTF-8' );
	}
}
