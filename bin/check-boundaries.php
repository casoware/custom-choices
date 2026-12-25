<?php
/**
 * Fails when a module under src/ uses a namespace that the module table does not allow, or when
 * Engine mentions anything that is not part of PHP or of Engine itself (WordPress, WooCommerce,
 * the clock, globals).
 *
 * Usage: php bin/check-boundaries.php [source folder]
 */

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tools;

use PhpToken;
use ReflectionClass;
use ReflectionFunction;

final class BoundaryChecker {
	private const PREFIX = 'Casoware\\CustomChoices\\';

	/** Modules that offer classes to others; Admin and Cli may use all of them. */
	private const OFFERING = array( 'Engine', 'Storage', 'Catalog', 'Policy', 'Quote', 'Cart', 'Storefront', 'Order', 'Refund', 'Fulfillment', 'Import' );

	/** Module => modules it may use. */
	private const MAY_USE = array(
		'Engine'      => array(),
		'Storage'     => array( 'Engine' ),
		'Catalog'     => array( 'Engine', 'Storage' ),
		'Policy'      => array( 'Catalog' ),
		'Quote'       => array( 'Engine', 'Storage', 'Catalog', 'Policy' ),
		'Cart'        => array( 'Quote', 'Storage', 'Policy' ),
		'Storefront'  => array( 'Quote', 'Cart' ),
		'Rest'        => array( 'Quote', 'Storage', 'Catalog', 'Fulfillment' ),
		'StoreApi'    => array( 'Cart' ),
		'Order'       => array( 'Cart', 'Engine' ),
		'Refund'      => array( 'Order', 'Engine', 'Storage' ),
		'Fulfillment' => array( 'Order', 'Cart', 'Storage' ),
		'Admin'       => array( ...self::OFFERING, 'Diagnostics' ),
		'Import'      => array( 'Storage', 'Catalog', 'Engine' ),
		'Cli'         => array( ...self::OFFERING, 'Diagnostics' ),
		'Privacy'     => array( 'Storage', 'Order', 'Cart' ),
		'Diagnostics' => array( 'Storage', 'Order', 'Catalog', 'Import' ),
		'Saved'       => array( 'Quote', 'Order' ),
		'Files'       => array( 'Quote', 'Order' ),
		'Extras'      => array( 'Engine' ),
		'Updater'     => array(),
	);

	/** Modules that may not use the classes directly under src/ either. Plugin is closed to all. */
	private const SELF_CONTAINED = array( 'Engine', 'Updater' );

	/** PHP functions whose result depends on the clock or on chance. */
	private const IMPURE_FUNCTIONS = array( 'time', 'microtime', 'hrtime', 'date', 'gmdate', 'idate', 'getdate', 'localtime', 'mktime', 'gmmktime', 'strtotime', 'date_create', 'date_create_immutable', 'rand', 'mt_rand', 'random_int', 'random_bytes', 'uniqid' );

	private const SUPERGLOBALS = array( '$GLOBALS', '$_GET', '$_POST', '$_REQUEST', '$_SERVER', '$_COOKIE', '$_ENV', '$_FILES', '$_SESSION' );

	/** Words that PHP tokenizes like names. */
	private const RESERVED = array( 'true', 'false', 'null', 'int', 'float', 'string', 'bool', 'mixed', 'void', 'never', 'object', 'iterable', 'self', 'parent', 'resource' );

	/** @var list<string> */
	private array $violations = array();

	/** @var array<string, true> Lower-case names that Engine declares. */
	private array $engine_symbols = array();

	public function __construct( private readonly string $source ) {}

	/**
	 * @return array{files: int, violations: list<string>}
	 */
	public function run(): array {
		$this->violations = array();
		$files            = $this->files( $this->source );

		foreach ( $files as $path => $relative ) {
			if ( str_starts_with( $relative, 'Engine/' ) ) {
				$this->collect_declarations( $this->tokens( $path ) );
			}
		}

		foreach ( $files as $path => $relative ) {
			$slash = strpos( $relative, '/' );

			// Classes directly under src/ compose the modules and may use all of them.
			if ( false === $slash ) {
				continue;
			}

			$module = substr( $relative, 0, $slash );

			if ( ! isset( self::MAY_USE[ $module ] ) ) {
				$this->violations[] = "$relative:1 $module is not a module of the module table";
				continue;
			}

			$this->check_file( $this->tokens( $path ), $module, $relative );
		}

		return array(
			'files'      => count( $files ),
			'violations' => $this->violations,
		);
	}

	/**
	 * @return array<string, string> Path => path relative to the source folder.
	 */
	private function files( string $folder, string $relative = '' ): array {
		$files = array();

		foreach ( (array) scandir( $folder ) as $entry ) {
			$entry = (string) $entry;
			$path  = "$folder/$entry";

			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}

			if ( is_dir( $path ) ) {
				$files += $this->files( $path, "$relative$entry/" );
			} elseif ( str_ends_with( $entry, '.php' ) ) {
				$files[ $path ] = $relative . $entry;
			}
		}

		return $files;
	}

	/**
	 * @return list<PhpToken> Without whitespace and comments.
	 */
	private function tokens( string $path ): array {
		$tokens = PhpToken::tokenize( (string) file_get_contents( $path ), TOKEN_PARSE );

		return array_values( array_filter( $tokens, static fn( PhpToken $token ): bool => ! $token->is( array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG ) ) ) );
	}

	/**
	 * @param list<PhpToken> $tokens
	 */
	private function collect_declarations( array $tokens ): void {
		$namespace = '';

		foreach ( $tokens as $i => $token ) {
			$next = $tokens[ $i + 1 ] ?? null;

			if ( null === $next ) {
				break;
			}

			if ( $token->is( T_NAMESPACE ) && $next->is( array( T_STRING, T_NAME_QUALIFIED ) ) ) {
				$namespace = $next->text . '\\';
			} elseif ( $token->is( array( T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_FUNCTION ) ) && $next->is( T_STRING ) ) {
				$this->engine_symbols[ strtolower( $namespace . $next->text ) ] = true;
			} elseif ( $token->is( T_CONST ) && $next->is( T_STRING ) ) {
				$this->engine_symbols[ strtolower( $namespace . $next->text ) ] = true;
			}
		}
	}

	/**
	 * @param list<PhpToken> $tokens
	 */
	private function check_file( array $tokens, string $module, string $file ): void {
		$namespace = '';
		$aliases   = array();
		$depth     = 0;
		$base      = 0;
		$count     = count( $tokens );
		$is_engine = 'Engine' === $module;

		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			$at    = "$file:{$token->line}";

			if ( $token->is( array( '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ) ) ) {
				++$depth;
			} elseif ( $token->is( '}' ) ) {
				--$depth;
			} elseif ( $token->is( T_NAMESPACE ) ) {
				$name      = $tokens[ $i + 1 ]->is( array( T_STRING, T_NAME_QUALIFIED ) ) ? $tokens[ ++$i ]->text : '';
				$namespace = '' === $name ? '' : "$name\\";
				$aliases   = array();
				$base      = $tokens[ $i + 1 ]->is( '{' ) ? $depth + 1 : $depth;

				if ( ! str_starts_with( $namespace, self::PREFIX . "$module\\" ) ) {
					$this->violations[] = "$at namespace $name does not belong to $module";
				}
			} elseif ( $token->is( T_USE ) && $depth === $base && ! $tokens[ $i + 1 ]->is( '(' ) ) {
				$end = $i + 1;

				while ( $end < $count && ! $tokens[ $end ]->is( ';' ) ) {
					++$end;
				}

				foreach ( $this->imports( array_slice( $tokens, $i + 1, $end - $i - 1 ) ) as $import ) {
					$aliases[ strtolower( $import['alias'] ) ] = $import['name'];
					$this->check_name( $import['name'], $module, $at, $import['kind'] );
				}

				$i = $end;
			} elseif ( $token->is( array( T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE ) ) ) {
				$this->check_name( $this->resolve( $token, $namespace, $aliases ), $module, $at, 'any' );
			} elseif ( $token->is( T_CONSTANT_ENCAPSED_STRING ) ) {
				// A class name written as a string, such as a callable.
				$text  = ltrim( str_replace( '\\\\', '\\', substr( $token->text, 1, -1 ) ), '\\' );
				$class = explode( '::', $text )[0];

				if ( str_starts_with( $class, self::PREFIX ) && strlen( $class ) > strlen( self::PREFIX ) ) {
					$this->check_name( $class, $module, $at, 'any' );
				}
			} elseif ( $is_engine && $token->is( T_NEW ) ) {
				$this->check_clock( $tokens, $i + 1, $at );
			} elseif ( $is_engine && $token->is( T_GLOBAL ) ) {
				$this->violations[] = "$at Engine may not use globals";
			} elseif ( $is_engine && $token->is( T_VARIABLE ) && in_array( $token->text, self::SUPERGLOBALS, true ) ) {
				$this->violations[] = "$at Engine may not use {$token->text}";
			} elseif ( $is_engine && $token->is( T_STRING ) ) {
				$this->check_engine_word( $tokens, $i, $namespace, $aliases, $at );
			}
		}
	}

	/**
	 * The names of one `use` statement, grouped or not.
	 *
	 * @param list<PhpToken> $tokens Between `use` and `;`.
	 * @return list<array{name: string, alias: string, kind: string}>
	 */
	private function imports( array $tokens ): array {
		$imports = array();
		$prefix  = '';
		$outer   = 'class';
		$kind    = 'class';
		$count   = count( $tokens );

		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];

			if ( $token->is( array( T_FUNCTION, T_CONST ) ) ) {
				$kind = $token->is( T_FUNCTION ) ? 'function' : 'constant';

				if ( 0 === $i ) {
					$outer = $kind;
				}
			} elseif ( $token->is( array( T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED ) ) ) {
				$name = ltrim( $token->text, '\\' );

				if ( isset( $tokens[ $i + 1 ] ) && $tokens[ $i + 1 ]->is( T_NS_SEPARATOR ) ) {
					$prefix = "$name\\";
					$i     += 2;
					continue;
				}

				$parts = explode( '\\', $name );
				$alias = (string) end( $parts );

				if ( isset( $tokens[ $i + 1 ] ) && $tokens[ $i + 1 ]->is( T_AS ) ) {
					$alias = $tokens[ $i + 2 ]->text;
					$i    += 2;
				}

				$imports[] = array(
					'name'  => $prefix . $name,
					'alias' => $alias,
					'kind'  => $kind,
				);
				$kind      = $outer;
			}
		}

		return $imports;
	}

	/**
	 * @param array<string, string> $aliases
	 */
	private function resolve( PhpToken $token, string $namespace, array $aliases ): string {
		if ( $token->is( T_NAME_FULLY_QUALIFIED ) ) {
			return substr( $token->text, 1 );
		}

		if ( $token->is( T_NAME_RELATIVE ) ) {
			return $namespace . substr( $token->text, strlen( 'namespace\\' ) );
		}

		$parts = explode( '\\', $token->text, 2 );
		$alias = strtolower( $parts[0] );

		return isset( $aliases[ $alias ] ) ? $aliases[ $alias ] . '\\' . $parts[1] : $namespace . $token->text;
	}

	private function check_name( string $name, string $module, string $at, string $kind ): void {
		if ( ! str_starts_with( $name, self::PREFIX ) ) {
			if ( 'Engine' === $module && ! $this->is_php( $name, $kind ) ) {
				$this->violations[] = "$at Engine may not mention $name";
			} elseif ( 'Engine' === $module && in_array( strtolower( $name ), self::IMPURE_FUNCTIONS, true ) ) {
				$this->violations[] = "$at Engine may not call $name, its result depends on the clock or on chance";
			}

			return;
		}

		$parts  = explode( '\\', substr( $name, strlen( self::PREFIX ) ) );
		$target = $parts[0];

		if ( 1 === count( $parts ) && ! isset( self::MAY_USE[ $target ] ) ) {
			if ( 'Plugin' === $target || in_array( $module, self::SELF_CONTAINED, true ) ) {
				$this->violations[] = "$at $module may not use $name";
			}
		} elseif ( $target !== $module && ! in_array( $target, self::MAY_USE[ $module ], true ) ) {
			$this->violations[] = "$at $module may not use $target ($name)";
		}
	}

	/**
	 * An unqualified word in Engine: it must be a PHP or Engine symbol when it names one.
	 *
	 * @param list<PhpToken>        $tokens
	 * @param array<string, string> $aliases
	 */
	private function check_engine_word( array $tokens, int $i, string $namespace, array $aliases, string $at ): void {
		$word     = $tokens[ $i ]->text;
		$previous = $tokens[ $i - 1 ];
		$before   = $tokens[ $i - 2 ] ?? $previous;
		$next     = $tokens[ $i + 1 ];
		$lower    = strtolower( $word );

		$is_member      = $previous->is( array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON ) );
		$is_declaration = $previous->is( array( T_FUNCTION, T_CONST, T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_AS, T_GOTO ) )
			|| ( '&' === $previous->text && $before->is( T_FUNCTION ) )
			|| ( $previous->is( T_CASE ) && $next->is( array( ';', '=' ) ) )
			|| ( $next->is( '=' ) && $this->in_constant_declaration( $tokens, $i ) );
		$is_label       = $next->is( ':' ) && $previous->is( array( '(', ',', ';', '{', '}' ) );
		$is_declare     = $before->is( T_DECLARE );

		if ( $is_member || $is_declaration || $is_label || $is_declare || in_array( $lower, self::RESERVED, true ) || isset( $aliases[ $lower ] ) ) {
			return;
		}

		$is_call = $next->is( '(' ) && ! $previous->is( T_NEW );

		if ( isset( $this->engine_symbols[ strtolower( $namespace ) . $lower ] ) ) {
			return;
		}

		$this->check_name( $word, 'Engine', $at, $is_call ? 'function' : 'any' );
	}

	/**
	 * @param list<PhpToken> $tokens
	 */
	private function in_constant_declaration( array $tokens, int $i ): bool {
		$back = $i - 1;

		while ( $back >= 0 && ! $tokens[ $back ]->is( array( ';', '{', '}', T_CONST ) ) ) {
			--$back;
		}

		return $back >= 0 && $tokens[ $back ]->is( T_CONST );
	}

	/**
	 * A date object without an explicit time reads the clock.
	 *
	 * @param list<PhpToken> $tokens
	 * @param int            $i Position of the class name after `new`.
	 */
	private function check_clock( array $tokens, int $i, string $at ): void {
		if ( ! in_array( strtolower( ltrim( $tokens[ $i ]->text, '\\' ) ), array( 'datetime', 'datetimeimmutable' ), true ) ) {
			return;
		}

		$open     = $tokens[ $i + 1 ];
		$argument = $tokens[ $i + 2 ] ?? $open;

		if ( ! $open->is( '(' ) || $argument->is( ')' ) || in_array( $argument->text, array( "'now'", '"now"' ), true ) ) {
			$this->violations[] = "$at Engine may not read the clock";
		}
	}

	private function is_php( string $name, string $kind ): bool {
		$is_function = function_exists( $name ) && ( new ReflectionFunction( $name ) )->isInternal();

		if ( 'function' === $kind ) {
			return $is_function;
		}

		$is_class = ( class_exists( $name, false ) || interface_exists( $name, false ) || trait_exists( $name, false ) )
			&& ( new ReflectionClass( $name ) )->isInternal();

		if ( 'class' === $kind ) {
			return $is_class;
		}

		$constants = get_defined_constants( true );
		unset( $constants['user'] );

		return $is_class || $is_function || array_key_exists( $name, array_merge( ...array_values( $constants ) ) );
	}
}

$cwchoice_source = $argv[1] ?? dirname( __DIR__ ) . '/src';

if ( ! is_dir( $cwchoice_source ) ) {
	fwrite( STDERR, "Not a folder: $cwchoice_source\n" );
	exit( 2 );
}

$cwchoice_result = ( new BoundaryChecker( rtrim( $cwchoice_source, '/' ) ) )->run();

if ( array() !== $cwchoice_result['violations'] ) {
	fwrite( STDERR, implode( "\n", $cwchoice_result['violations'] ) . "\n" );
	exit( 1 );
}

echo "Boundaries: {$cwchoice_result['files']} files, no violations.\n";
