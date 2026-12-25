<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cli;

use Casoware\CustomChoices\Catalog\CheckProgress;
use Casoware\CustomChoices\Catalog\Operation;
use Casoware\CustomChoices\Catalog\PriceWarning;
use Casoware\CustomChoices\Catalog\ProductProblem;
use Casoware\CustomChoices\Catalog\Publisher;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\Validation\Publication;
use Casoware\CustomChoices\Quote\QuoteService;
use Casoware\CustomChoices\Settings;
use Casoware\CustomChoices\Storage\Definitions;
use Casoware\CustomChoices\Storage\StoredDefinition;

/** Commands about definitions and what they sell. */
final readonly class DefinitionCommands {
	public function __construct(
		private Definitions $definitions,
		private Publisher $publisher,
		private QuoteService $quotes,
	) {}

	/**
	 * Say what would keep a definition from being published.
	 *
	 * Ends with 2 when there is anything. Nothing is changed.
	 *
	 * ## OPTIONS
	 *
	 * [<definition>]
	 * : ID of a definition. Its draft is compared with the products of the store and with other definitions.
	 *
	 * [--file=<file>]
	 * : A document as a file, or - for the standard input. With a definition, it takes the place of the draft. Alone,
	 * only the document itself is checked.
	 *
	 * [--<field>=<value>]
	 * : Refused.
	 *
	 * ## EXAMPLES
	 *
	 *     wp casoware-custom-choices validate cable
	 *     wp casoware-custom-choices validate --file=cable.json
	 *
	 * @param array<array-key, mixed> $arguments
	 * @param array<array-key, mixed> $options
	 */
	public function validate( array $arguments, array $options ): void {
		Runner::run(
			function () use ( $arguments, $options ): array {
				$input    = Input::read( $arguments, $options, array( 'definition' ), array( 'file' ) );
				$document = $input->has( 'file' ) ? Input::content( $input->text( 'file' ) ) : null;

				if ( array() === $input->arguments() && null !== $document ) {
					$definition = Definition::from_json( $document );

					return self::validated( $definition->id, ( new Publication() )->check( $definition ), array(), array(), 0 );
				}

				$stored   = $this->stored( $input );
				$issues   = array();
				$problems = array();
				$warnings = array();
				$after    = 0;

				do {
					$found    = $this->publisher->findings( $stored, $document ?? $stored->draft, $after );
					$issues   = array( ...$issues, ...$found->issues );
					$problems = array( ...$problems, ...$found->problems );
					$warnings = array( ...$warnings, ...$found->warnings );
					$after    = $found->next;

					if ( null !== $after ) {
						Runner::progress( $found->checked, $found->total );
					}
				} while ( null !== $after );

				return self::validated( $stored->key, $issues, $problems, $warnings, $found->checked );
			}
		);
	}

	/**
	 * Say what a selection buys now, and how that comes about.
	 *
	 * It is the evaluation that the shop does, with the rules, prices and stock behind it. Nothing is changed.
	 *
	 * ## OPTIONS
	 *
	 * [<selection>]
	 * : Required. A selection as a JSON file, or - for the standard input.
	 *
	 * [--<field>=<value>]
	 * : Refused.
	 *
	 * ## EXAMPLES
	 *
	 *     wp casoware-custom-choices explain selection.json
	 *
	 * @param array<array-key, mixed> $arguments
	 * @param array<array-key, mixed> $options
	 */
	public function explain( array $arguments, array $options ): void {
		Runner::run(
			function () use ( $arguments, $options ): array {
				$input = Input::read( $arguments, $options, array( 'selection' ) );
				$offer = $this->quotes->quote( Input::content( $input->argument( 0, 'selection' ) ) );
				$head  = array(
					'valid'  => $offer->is_valid(),
					'paused' => Settings::load()->is_paused,
					'issues' => Runner::issues( $offer->issues ),
				);

				return null === $offer->plan ? throw new Stop( Stop::INVALID, $offer->issues[0]->error->value, implode( ' ', $offer->messages() ), $head ) : $head + array( 'plan' => $offer->plan->to_array() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed as JSON.
			}
		);
	}

	/**
	 * Say what the draft of a definition would do on a product, together with the published ones there.
	 *
	 * Nothing is changed.
	 *
	 * ## OPTIONS
	 *
	 * [<definition>]
	 * : Required. ID of the definition.
	 *
	 * [--product=<id>]
	 * : Required. Product on which the choices are shown.
	 *
	 * [--variation=<id>]
	 * : Chosen variation of the product.
	 *
	 * [--attributes=<pairs>]
	 * : What a shopper chose for attributes that the variation leaves open, such as pa_finish:black,pa_size:large.
	 *
	 * [--quantity=<number>]
	 * : How many. 1 without it.
	 *
	 * [--role=<role>]
	 * : Whose prices count. Those of a guest without it.
	 *
	 * [--chosen=<file>]
	 * : JSON with "answers" and "choices", or - for the standard input. What the draft preselects without it.
	 *
	 * [--<field>=<value>]
	 * : Refused.
	 *
	 * ## EXAMPLES
	 *
	 *     wp casoware-custom-choices simulate cable --product=300 --quantity=2
	 *
	 * @param array<array-key, mixed> $arguments
	 * @param array<array-key, mixed> $options
	 */
	public function simulate( array $arguments, array $options ): void {
		Runner::run(
			function () use ( $arguments, $options ): array {
				$input = Input::read( $arguments, $options, array( 'definition' ), array( 'product', 'variation', 'attributes', 'quantity', 'role', 'chosen' ) );

				return $this->quotes->preview(
					$this->definitions->upcoming( $this->stored( $input ) ),
					$input->number( 'product' ),
					$input->optional_number( 'variation' ),
					$input->pairs( 'attributes' ),
					$input->optional_number( 'quantity' ) ?? 1,
					$input->has( 'chosen' ) ? Input::content( $input->text( 'chosen' ) ) : null,
					$input->has( 'role' ) ? $input->text( 'role' ) : ''
				);
			}
		);
	}

	/**
	 * Publish the draft of a definition.
	 *
	 * It is checked first as on the screen, however long that takes. Needs --user with the right to manage choices.
	 *
	 * ## OPTIONS
	 *
	 * [<definition>]
	 * : Required. ID of the definition.
	 *
	 * [--expected-revision=<number>]
	 * : Required. Revision that is published now, 0 for none. With another one, nothing happens and the command ends with 3.
	 *
	 * [--<field>=<value>]
	 * : Refused.
	 *
	 * ## EXAMPLES
	 *
	 *     wp casoware-custom-choices publish cable --expected-revision=7 --user=admin
	 *
	 * @param array<array-key, mixed> $arguments
	 * @param array<array-key, mixed> $options
	 */
	public function publish( array $arguments, array $options ): void {
		Runner::run(
			function () use ( $arguments, $options ): array {
				$input    = Input::read( $arguments, $options, array( 'definition' ), array( 'expected-revision' ) );
				$expected = $input->number( 'expected-revision', 0 );
				Stop::without( Stop::MANAGE );
				$stored = $this->stored( $input );

				return $this->carry_out( Operation::publish( $stored->key, $stored->lock_version, 0 === $expected ? null : $expected ) );
			}
		);
	}

	/**
	 * Publish the content of an older revision again, as a new one.
	 *
	 * @throws Stop As the command rollback.
	 * @return array<string, mixed>
	 */
	public function roll_back( Input $input ): array {
		$to       = $input->number( 'to-revision' );
		$expected = $input->number( 'expected-revision' );
		Stop::without( Stop::MANAGE );
		$stored = $this->stored( $input );

		return $this->carry_out( Operation::rollback( $stored->key, $stored->lock_version, $expected, $to ) );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function carry_out( Operation $operation ): array {
		$result = $this->publisher->step( $operation );

		while ( $result instanceof CheckProgress ) {
			Runner::progress( $result->checked, $result->total );
			$result = $this->publisher->step( $operation );
		}

		return array(
			'definition' => $result->key,
			'status'     => $result->status->value,
			'revision'   => $result->published_revision,
		);
	}

	private function stored( Input $input ): StoredDefinition {
		$key = $input->argument( 0, 'definition' );

		return $this->definitions->find( $key ) ?? throw new Stop( Stop::INVALID, 'unknown_definition', "There is no definition $key." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed as JSON.
	}

	/**
	 * @param list<Issue>          $issues
	 * @param list<ProductProblem> $problems
	 * @param list<PriceWarning>   $warnings
	 * @return array<string, mixed>
	 */
	private static function validated( string $key, array $issues, array $problems, array $warnings, int $checked ): array {
		$found = array(
			'definition' => $key,
			'valid'      => array() === $issues && array() === $problems,
			'products'   => $checked,
			'issues'     => Runner::issues( $issues ),
			'problems'   => Runner::problems( $problems ),
			'warnings'   => array_map( get_object_vars( ... ), $warnings ),
		);

		return $found['valid'] ? $found : throw new Stop( Stop::INVALID, ( $issues[0] ?? $problems[0]->issue )->error->value, 'The definition cannot be published like this.', $found ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed as JSON.
	}
}
