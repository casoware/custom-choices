<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Policy;

use Automattic\WooCommerce\Blocks\Utils\BlocksWpQuery;
use WP_Comment_Query;
use WP_Query;

/**
 * Keeps closed products out of everything that the public reads from a query: shop, search, archives, collections,
 * sitemaps, feeds, the REST routes that list, and the page of the product itself, which WordPress finds by a query too.
 */
final readonly class PublicQueries {
	/** Separates what is cached for the public from what is cached for staff. */
	private const MARK = 'cwchoice_public';

	public function __construct( private SalesPolicy $policy ) {}

	public function register(): void {
		add_filter( 'posts_where', array( $this, 'limit' ), 10, 2 );
		add_action( 'pre_get_posts', array( $this, 'limit_without_filters' ), PHP_INT_MAX );
		add_filter( 'get_next_post_where', array( $this, 'limit_neighbor' ) );
		add_filter( 'get_previous_post_where', array( $this, 'limit_neighbor' ) );

		// Reviews name their product and link to it.
		add_action( 'pre_get_comments', array( $this, 'mark_comments' ) );
		add_filter( 'comments_clauses', array( $this, 'limit_comments' ) );
		add_filter( 'comment_feed_where', array( $this, 'limit_comment_feed' ) );

		// Results that WooCommerce keeps by their arguments alone.
		add_filter( 'woocommerce_shortcode_products_query', array( $this, 'mark_shortcode' ) );
		add_action( 'parse_query', array( $this, 'mark_grid' ) );
	}

	/**
	 * WordPress names every post type in the condition, also those that it chose itself, such as for a search or a
	 * category page.
	 */
	public function limit( mixed $where, mixed $query ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The arguments are given.
		if ( ! is_string( $where ) || ! SalesPolicy::is_public() ) {
			return $where;
		}

		$has_variations = str_contains( $where, "'product_variation'" );

		if ( ! $has_variations && ! str_contains( $where, "'product'" ) ) {
			return $where;
		}

		$posts = $GLOBALS['wpdb']->posts;

		return $where . SalesPolicy::open_only_sql( "$posts.ID" ) . ( $has_variations ? SalesPolicy::open_only_sql( "$posts.post_parent" ) : '' );
	}

	/**
	 * `get_posts()` ignores filters unless it is told otherwise.
	 *
	 * A query for variations only is left alone: with it WooCommerce reads the variations of a product, and keeps them
	 * for everybody, the cart included. What the public gets to see of them is decided where they are shown.
	 */
	public function limit_without_filters( mixed $query ): void {
		if ( ! $query instanceof WP_Query || ! $query->get( 'suppress_filters' ) || array() === array_intersect( array( 'product', 'any' ), (array) $query->get( 'post_type' ) ) || ! SalesPolicy::is_public() ) {
			return;
		}

		$closed = $this->policy->closed_ids();
		$wanted = array_filter( array_map( intval( ... ), array( $query->get( 'p' ), ...(array) $query->get( 'post__in' ) ) ) );

		// WordPress reads only one of these: the ID, the wanted ones, the unwanted ones.
		if ( array() === $wanted ) {
			$query->set( 'post__not_in', array( ...(array) $query->get( 'post__not_in' ), ...$closed ) );
		} elseif ( array() !== array_intersect( $wanted, $closed ) ) {
			$left = array_values( array_diff( $query->get( 'p' ) ? array( (int) $query->get( 'p' ) ) : $wanted, $closed ) );

			$query->set( 'p', 0 );
			$query->set( 'post__in', array() === $left ? array( 0 ) : $left );
		}
	}

	/** The next and the previous post of a page. */
	public function limit_neighbor( mixed $where ): mixed {
		return is_string( $where ) && str_contains( $where, "'product'" ) && SalesPolicy::is_public() ? $where . SalesPolicy::open_only_sql( 'p.ID' ) : $where;
	}

	public function mark_comments( mixed $query ): void {
		if ( $query instanceof WP_Comment_Query && SalesPolicy::is_public() ) {
			$query->query_vars['cache_domain'] = ( $query->query_vars['cache_domain'] ?? 'core' ) . ':' . self::MARK;
		}
	}

	public function limit_comments( mixed $clauses ): mixed {
		if ( is_array( $clauses ) && SalesPolicy::is_public() ) {
			$clauses['where']  = '' === trim( (string) ( $clauses['where'] ?? '' ) ) ? '1 = 1' : $clauses['where'];
			$clauses['where'] .= SalesPolicy::open_only_sql( $GLOBALS['wpdb']->comments . '.comment_post_ID' );
		}

		return $clauses;
	}

	public function limit_comment_feed( mixed $where ): mixed {
		return is_string( $where ) && '' !== $where && SalesPolicy::is_public() ? $where . SalesPolicy::open_only_sql( $GLOBALS['wpdb']->comments . '.comment_post_ID' ) : $where;
	}

	public function mark_shortcode( mixed $arguments ): mixed {
		return is_array( $arguments ) && SalesPolicy::is_public() ? $arguments + array( self::MARK => true ) : $arguments;
	}

	/** The product grids of WooCommerce Blocks. */
	public function mark_grid( mixed $query ): void {
		if ( $query instanceof BlocksWpQuery && SalesPolicy::is_public() ) {
			$query->set( self::MARK, true );
		}
	}
}
