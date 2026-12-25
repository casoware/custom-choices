<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cli;

use Casoware\CustomChoices\Import\Importer;
use Casoware\CustomChoices\Import\ImportPlan;
use Casoware\CustomChoices\Import\PlannedHost;
use Casoware\CustomChoices\Storage\Definitions;
use Casoware\CustomChoices\Storage\DefinitionStatus;
use Casoware\CustomChoices\Storage\Revisions;
use Casoware\CustomChoices\Storage\StoredDefinition;

/** Commands that bring definitions in and out, and the way back. */
final readonly class TransferCommands {
	private const VERSION = 1;

	private const DRY_RUN = 'dry-run';
	private const APPLY   = 'apply';

	public function __construct(
		private Definitions $definitions,
		private Revisions $revisions,
		private Importer $importer,
		private DefinitionCommands $commands,
	) {}

	/**
	 * Write definitions as one JSON document.
	 *
	 * "products" says what every ID in them is, so that another store can find its own product. Nothing is changed.
	 *
	 * ## OPTIONS
	 *
	 * [<definition>...]
	 * : IDs of definitions. Everything that is not in the trash without any.
	 *
	 * [--draft]
	 * : The drafts. Without it, the published content, and the draft of what was never published.
	 *
	 * [--<field>=<value>]
	 * : Refused.
	 *
	 * ## EXAMPLES
	 *
	 *     wp casoware-custom-choices export > choices.json
	 *
	 * @param array<array-key, mixed> $arguments
	 * @param array<array-key, mixed> $options
	 */
	public function export( array $arguments, array $options ): void {
		Runner::run(
			function () use ( $arguments, $options ): array {
				$input     = Input::read( $arguments, $options, array( 'definition...' ), array( 'draft' ) );
				$is_draft  = $input->flag( 'draft' );
				$documents = array_map( fn( StoredDefinition $stored ): mixed => $this->document( $stored, $is_draft ), $this->chosen( $input->arguments() ) );

				return array(
					'format'      => self::VERSION,
					'definitions' => $documents,
					'products'    => (object) ProductMap::of( $documents ),
				);
			}
		);
	}

	/**
	 * Import dropdowns that products have in the metadata _product_addons.
	 *
	 * What each option is, is decided on the import screen. --dry-run writes the plan and changes nothing. Look at it,
	 * then pass the same plan to --apply: it stores a draft for each product that is mapped, and refuses with 3 when
	 * anything has changed since. No shopper sees a difference before somebody lets the import screen switch a product.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Write the plan.
	 *
	 * [--apply]
	 * : Store drafts. Needs --user with the right to manage choices.
	 *
	 * [--file=<file>]
	 * : A product file of WooCommerce (CSV), or - for the standard input. The products of this store without it. With
	 * --apply, it becomes the source on the import screen as well.
	 *
	 * [--plan=<file>]
	 * : For --apply: the plan that you have looked at, or - for the standard input. Without it, whatever is approved on
	 * the import screen.
	 *
	 * [--accept-incomplete]
	 * : For --apply: also products with so many combinations that not every price was compared.
	 *
	 * [--products=<ids>]
	 * : Only these products, separated by commas.
	 *
	 * [--<field>=<value>]
	 * : Refused.
	 *
	 * ## EXAMPLES
	 *
	 *     wp casoware-custom-choices import --dry-run > plan.json
	 *     wp casoware-custom-choices import --apply --plan=plan.json --user=admin
	 *
	 * @param array<array-key, mixed> $arguments
	 * @param array<array-key, mixed> $options
	 */
	public function import( array $arguments, array $options ): void {
		Runner::run(
			function () use ( $arguments, $options ): array {
				$input = Input::read( $arguments, $options, array(), array( self::DRY_RUN, self::APPLY, 'file', 'plan', 'accept-incomplete', 'products' ) );

				if ( $input->flag( self::DRY_RUN ) === $input->flag( self::APPLY ) ) {
					throw Stop::invalid( 'Say either --dry-run or --apply.' );
				}

				$ids = $input->numbers( 'products' );

				if ( ! $input->flag( self::APPLY ) ) {
					$source = $input->has( 'file' ) ? Importer::read_file( basename( $input->text( 'file' ) ), Input::content( $input->text( 'file' ) ) ) : null;

					return json_decode( $this->importer->plan( $ids, $source )->to_json(), true, 512, JSON_THROW_ON_ERROR );
				}

				Stop::without( Stop::MANAGE );
				$digests = $input->has( 'plan' ) ? self::digests( Input::content( $input->text( 'plan' ) ), $ids ) : null;

				if ( $input->has( 'file' ) ) {
					$this->importer->use_file( basename( $input->text( 'file' ) ), Input::content( $input->text( 'file' ) ) );
				}

				if ( null !== $digests ) {
					$this->importer->approve( $digests, $input->flag( 'accept-incomplete' ) );
				}

				return array( 'applied' => $this->importer->apply( null === $digests ? $ids : array_keys( $digests ) ) );
			}
		);
	}

	/**
	 * Go back: to an older revision of a definition, or to the old dropdowns of an imported product.
	 *
	 * Needs --user with the right to manage choices, and for a product to edit it.
	 *
	 * ## OPTIONS
	 *
	 * [<definition>]
	 * : ID of a definition. The content of an older revision is published as a new one.
	 *
	 * [--to-revision=<number>]
	 * : Required with a definition: whose content.
	 *
	 * [--expected-revision=<number>]
	 * : Required with a definition: revision that is published now. With another one, the command ends with 3.
	 *
	 * [--product=<id>]
	 * : Instead of a definition: an imported product, which gets its old dropdowns back exactly as they were.
	 *
	 * [--accept-open-carts]
	 * : With a product: also when shoppers have it in their carts right now.
	 *
	 * [--<field>=<value>]
	 * : Refused.
	 *
	 * ## EXAMPLES
	 *
	 *     wp casoware-custom-choices rollback cable --to-revision=6 --expected-revision=7 --user=admin
	 *     wp casoware-custom-choices rollback --product=800 --user=admin
	 *
	 * @param array<array-key, mixed> $arguments
	 * @param array<array-key, mixed> $options
	 */
	public function rollback( array $arguments, array $options ): void {
		Runner::run(
			function () use ( $arguments, $options ): array {
				if ( ! isset( $options['product'] ) ) {
					return $this->commands->roll_back( Input::read( $arguments, $options, array( 'definition' ), array( 'to-revision', 'expected-revision' ) ) );
				}

				$input = Input::read( $arguments, $options, array(), array( 'product', 'accept-open-carts' ) );
				$id    = $input->number( 'product' );

				return array(
					'product' => $id,
					// False when there was nothing to go back to.
					'changed' => $this->importer->roll_back( $id, $input->flag( 'accept-open-carts' ) ),
				);
			}
		);
	}

	/**
	 * @param list<string> $keys
	 * @return list<StoredDefinition>
	 */
	private function chosen( array $keys ): array {
		if ( array() === $keys ) {
			$chosen = array();

			foreach ( array( DefinitionStatus::Published, DefinitionStatus::Paused, DefinitionStatus::Draft ) as $status ) {
				$chosen = array( ...$chosen, ...$this->definitions->with_status( $status ) );
			}

			usort( $chosen, static fn( StoredDefinition $a, StoredDefinition $b ): int => strcmp( $a->key, $b->key ) );

			return $chosen;
		}

		return array_map( fn( string $key ): StoredDefinition => $this->definitions->find( $key ) ?? throw new Stop( Stop::INVALID, 'unknown_definition', "There is no definition $key." ), array_values( array_unique( $keys ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed as JSON.
	}

	private function document( StoredDefinition $stored, bool $is_draft ): mixed {
		$text = $is_draft || null === $stored->published_revision ? $stored->draft : ( $this->revisions->get( $stored->id, $stored->published_revision )?->canonical_json() ?? $stored->draft );

		// With objects as they are, because an empty one is not an empty list.
		return json_decode( $text, false, 512, JSON_THROW_ON_ERROR );
	}

	/**
	 * The approvals in a plan that somebody has looked at.
	 *
	 * @param list<int>|null $ids Only these.
	 * @return array<int, string> By product.
	 */
	private static function digests( string $json, ?array $ids ): array {
		$plan    = json_decode( $json, true );
		$digests = array();

		if ( ! is_array( $plan ) || ImportPlan::VERSION !== ( $plan['version'] ?? null ) || ! is_array( $plan['hosts'] ?? null ) ) {
			throw Stop::invalid( 'That is not a plan of --dry-run.' );
		}

		foreach ( $plan['hosts'] as $host ) {
			if ( is_int( $host['id'] ?? null ) && is_string( $host['digest'] ?? null ) && PlannedHost::MAPPED === ( $host['state'] ?? null ) && ( null === $ids || in_array( $host['id'], $ids, true ) ) ) {
				$digests[ $host['id'] ] = $host['digest'];
			}
		}

		return array() === $digests ? throw Stop::invalid( 'The plan has no product that is mapped.' ) : $digests;
	}
}
