<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Rest;

use Casoware\CustomChoices\Catalog\CheckProgress;
use Casoware\CustomChoices\Catalog\ProductProblem;
use Casoware\CustomChoices\Catalog\UnfitProducts;
use Casoware\CustomChoices\Quote\Rejection;
use Casoware\CustomChoices\Quote\TargetText;
use WP_Error;
use WP_REST_Response;

/** Refusals of the routes for definitions, in one form and for the author of a definition. */
final class DefinitionsAnswer {
	private const PREFIX = 'cwchoice_';

	/** So many issues are told in the message; all of them are in the list. */
	private const MAX_IN_MESSAGE = 3;

	/**
	 * @param string $code For programs, without the prefix.
	 */
	public static function refuse( string $code, string $message, int $status ): WP_REST_Response {
		return self::error( self::PREFIX . $code, $message, $status, array() );
	}

	/**
	 * @param int|null $status Null for the one of the first issue.
	 */
	public static function because( Rejection $refusal, ?int $status = null ): WP_REST_Response {
		return self::error( self::PREFIX . $refusal->code(), self::message( array_map( static fn( object $issue ): string => DefinitionsText::issue( $issue->error->value ), $refusal->issues ) ), $status ?? $refusal->http_status(), self::issues( $refusal->issues ) );
	}

	/**
	 * Entries that cannot be accepted, with words of their own.
	 *
	 * @param non-empty-array<string, array{string, string}> $fields Code and message by the name of the entry.
	 */
	public static function fields( array $fields, int $status ): WP_REST_Response {
		$issues = array();

		foreach ( $fields as $path => list( $code, $message ) ) {
			$issues[] = array(
				'error'      => $code,
				'path'       => $path,
				'httpStatus' => $status,
				'message'    => $message,
			);
		}

		return self::error( self::PREFIX . $issues[0]['error'], self::message( array_column( $issues, 'message' ) ), $status, $issues );
	}

	/** Products of the store are in the way of a publication. */
	public static function unfit( UnfitProducts $refusal ): WP_REST_Response {
		$issues = array();

		// Many products can have the same problem.
		foreach ( self::issues( $refusal->issues ) as $issue ) {
			$issues[ "{$issue['error']} {$issue['path']}" ] ??= $issue;
		}

		foreach ( $refusal->problems as $problem ) {
			$issues[ "{$problem->issue->error->value} {$problem->issue->path}" ] ??= $problem->issue->to_array() + array( 'message' => self::reason( $problem ) );
		}

		$issues = array_values( $issues );

		return self::error( self::PREFIX . $issues[0]['error'], self::message( array_column( $issues, 'message' ) ), 422, $issues, array( 'problems' => self::problems( $refusal->problems ) ) );
	}

	/** Neither done nor refused: the same request goes on with it. */
	public static function unfinished( CheckProgress $progress ): WP_REST_Response {
		return QuoteRoute::respond(
			array(
				'message'  => sprintf(
					/* translators: 1: number of products, 2: number of all products. */
					__( '%1$s of %2$s products are checked, and nothing has changed in the shop yet. Send the same request again to go on.', 'casoware-custom-choices' ),
					number_format_i18n( $progress->checked ),
					number_format_i18n( $progress->total )
				),
				'checked'  => $progress->checked,
				'total'    => $progress->total,
				'issues'   => self::issues( $progress->issues ),
				'problems' => self::problems( $progress->problems ),
			),
			202
		);
	}

	/** An error of WordPress, for example about an argument. */
	public static function of_wordpress( WP_Error $error ): WP_REST_Response {
		$data   = $error->get_error_data();
		$params = is_array( $data ) && is_array( $data['params'] ?? null ) ? $data['params'] : array();
		$names  = array_is_list( $params ) ? $params : array_keys( $params );

		return self::error(
			(string) $error->get_error_code(),
			$error->get_error_message(),
			is_array( $data ) && is_int( $data['status'] ?? null ) ? $data['status'] : 500,
			array_map(
				static fn( mixed $name ): array => array(
					'error'      => 'malformed_input',
					'path'       => (string) $name,
					'httpStatus' => 400,
					'message'    => is_string( $params[ $name ] ?? null ) ? $params[ $name ] : DefinitionsText::issue( 'malformed_input' ),
				),
				$names
			)
		);
	}

	/**
	 * @param list<object> $issues
	 * @return list<array<string, mixed>>
	 */
	public static function issues( array $issues ): array {
		return array_map( static fn( object $issue ): array => $issue->to_array() + array( 'message' => DefinitionsText::issue( $issue->error->value ) ), $issues );
	}

	/**
	 * @param list<ProductProblem> $problems
	 * @return list<array{productId: int, name: string, editUrl: string, error: string, path: string, message: string}>
	 */
	public static function problems( array $problems ): array {
		_prime_post_caches( array_column( $problems, 'product_id' ), false );

		return array_map(
			static function ( ProductProblem $problem ): array {
				$post = get_post( $problem->product_id );

				return array(
					'productId' => $problem->product_id,
					'name'      => null === $post ? TargetText::missing( $problem->product_id ) : html_entity_decode( $post->post_title, ENT_QUOTES, 'UTF-8' ),
					'editUrl'   => null === $post ? '' : admin_url( 'post.php?post=' . ( 'product_variation' === $post->post_type ? $post->post_parent : $post->ID ) . '&action=edit' ),
					'error'     => $problem->issue->error->value,
					'path'      => $problem->issue->path,
					'message'   => self::reason( $problem ),
				);
			},
			$problems
		);
	}

	private static function reason( ProductProblem $problem ): string {
		return match ( true ) {
			$problem->is_unclear  => __( 'Another published definition for this product is damaged or contradicts this one, so the product could not be bought.', 'casoware-custom-choices' ),
			$problem->has_choices => __( 'A product with required choices of its own cannot become an item of its own in the cart. Tie it to the main product where it is offered, or make its choices optional.', 'casoware-custom-choices' ),
			default               => DefinitionsText::issue( $problem->issue->error->value ),
		};
	}

	/**
	 * @param list<string> $texts
	 */
	private static function message( array $texts ): string {
		return implode( ' ', array_slice( array_unique( $texts ), 0, self::MAX_IN_MESSAGE ) );
	}

	/**
	 * @param list<array<string, mixed>> $issues
	 * @param array<string, mixed>       $more
	 */
	private static function error( string $code, string $message, int $status, array $issues, array $more = array() ): WP_REST_Response {
		return QuoteRoute::respond(
			array(
				'code'    => $code,
				'message' => $message,
				'data'    => array( 'status' => $status ),
				'issues'  => $issues,
			) + $more,
			$status
		);
	}
}
