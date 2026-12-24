<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Catalog\BrokenDefinition;
use Casoware\CustomChoices\Catalog\BrokenDefinitions;
use Casoware\CustomChoices\Catalog\SalesModes;
use Casoware\CustomChoices\Policy\SalesPolicy;
use Throwable;
use WP_Post;

/**
 * Notices when a product changes in a way that can break a published definition, whoever changes it: a person, an
 * import, or a program with the REST API. It stops nothing. At the end of the request it looks once at everything that
 * was changed, writes what is broken to the log, and remembers it for the notice.
 *
 * A request of a shopper changes none of this, so there it does nothing.
 */
final class ProductWatch {
	/** Keys of definitions in which something was broken. */
	public const OPTION = 'cwchoice_broken_definitions';

	private const PRICE = '_price';

	private const SKU = '_sku';

	/** @var array<int, true> By product and variation. */
	private array $changed = array();

	/** @var list<BrokenDefinition>|null What is broken, as long as nothing changes. */
	private ?array $broken = null;

	public function __construct( private readonly BrokenDefinitions $definitions ) {}

	public function register(): void {
		foreach ( array( 'added', 'updated', 'deleted' ) as $change ) {
			add_action( "{$change}_post_meta", array( $this, 'see_value' ), 10, 4 );
		}

		add_action( 'transition_post_status', array( $this, 'see_status' ), 10, 3 );
		add_action( 'before_delete_post', array( $this, 'see' ) );
		add_action( 'set_object_terms', array( $this, 'see_type' ), 10, 6 );

		// The next page may be asked for as soon as the redirect is out, before the end of this request.
		add_filter( 'wp_redirect', array( $this, 'check_before_redirect' ) );
		add_action( 'shutdown', array( $this, 'check' ) );
	}

	/** After metadata was written. */
	public function see_value( mixed $meta_ids, mixed $id, mixed $key, mixed $value ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The order is given.
		// Another price is still a price.
		if ( self::SKU === $key || SalesModes::META === $key || ( self::PRICE === $key && ( '' === $value || doing_action( 'deleted_post_meta' ) ) ) ) {
			$this->see( $id );
		}
	}

	public function see_status( mixed $status, mixed $before, mixed $post ): void {
		if ( 'publish' === $before && 'publish' !== $status && $post instanceof WP_Post ) {
			$this->see( $post->ID );
		}
	}

	/**
	 * After the terms of an object were set.
	 *
	 * @param mixed $terms
	 * @param mixed $ids      Of the relation of term and taxonomy.
	 * @param mixed $old_ids  The same before the change.
	 */
	public function see_type( mixed $id, mixed $terms, mixed $ids, mixed $taxonomy, mixed $appends, mixed $old_ids ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The order is given.
		if ( 'product_type' === $taxonomy && array() !== $old_ids && $ids !== $old_ids ) {
			$this->see( $id );
		}
	}

	/** Look at this product at the end of the request. */
	public function see( mixed $id ): void {
		$type = get_post_type( (int) $id );

		if ( in_array( $type, array( 'product', 'product_variation' ), true ) && ! SalesPolicy::is_public() ) {
			$this->changed[ (int) $id ] = true;
			$this->broken               = null;
		}
	}

	public function check_before_redirect( mixed $address ): mixed {
		$this->check();
		$this->broken = null;

		return $address;
	}

	/** Look at what was changed so far. */
	public function check(): void {
		$ids           = array_keys( $this->changed );
		$this->changed = array();

		if ( array() === $ids ) {
			return;
		}

		try {
			$broken = $this->definitions->around( $ids );
		} catch ( Throwable $error ) {
			// The change itself is done. A shopper is not sold anything broken: every quote looks again.
			wc_get_logger()->error( 'The definitions that need a changed product could not be checked: ' . $error->getMessage(), array( 'source' => 'casoware-custom-choices' ) );
			return;
		}

		foreach ( $broken as $definition ) {
			$problems = array_map( static fn( object $problem ): string => "{$problem->issue->error->value} (product $problem->product_id)", $definition->problems );
			wc_get_logger()->warning( "The published definition $definition->key offers or adds products that do not fit any more: " . implode( ', ', $problems ) . '.', array( 'source' => 'casoware-custom-choices' ) );
		}

		if ( array() !== $broken ) {
			self::remember( array( ...array_column( $broken, 'key' ), ...self::known() ) );
		}
	}

	/**
	 * What is still broken, for a screen of staff. What was repaired in the meantime is forgotten.
	 *
	 * @return list<BrokenDefinition>
	 */
	public function broken(): array {
		$this->check();

		return $this->broken ??= $this->look_again();
	}

	/**
	 * @return list<BrokenDefinition>
	 */
	private function look_again(): array {
		$known = self::known();
		$found = array() === $known ? array() : $this->definitions->among( $known );
		$keys  = array_column( $found, 'key' );

		if ( array() !== array_diff( $known, $keys ) ) {
			self::remember( $keys );
		}

		return $found;
	}

	/**
	 * @return list<string>
	 */
	private static function known(): array {
		$stored = get_option( self::OPTION );

		return is_array( $stored ) ? array_values( array_filter( $stored, is_string( ... ) ) ) : array();
	}

	/**
	 * @param list<string> $keys
	 */
	private static function remember( array $keys ): void {
		if ( array() === $keys ) {
			delete_option( self::OPTION );
		} else {
			update_option( self::OPTION, array_slice( array_values( array_unique( $keys ) ), 0, BrokenDefinitions::MOST ), false );
		}
	}
}
