<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Support;

/** Notices when anything creates it from stored text, or runs its code. */
final class Witness {
	/** @var list<string> */
	public static array $calls = array();

	public string $file = 'harmless.txt';

	public function __wakeup(): void {
		self::$calls[] = __FUNCTION__;
	}

	public function __destruct() {
		self::$calls[] = __FUNCTION__;
	}

	/** The text that PHP writes for one, without creating it. */
	public static function text(): string {
		return sprintf( 'O:%d:"%s":1:{s:4:"file";s:12:"harmless.txt";}', strlen( self::class ), self::class );
	}
}
