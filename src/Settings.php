<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices;

use Casoware\CustomChoices\Storage\Uninstaller;
use WC_Log_Levels;

/**
 * The settings of the whole plugin, one option. Nothing loads it with every page; whoever needs a setting reads it.
 */
final readonly class Settings {
	public const OPTION = Uninstaller::SETTINGS;

	/** What can be written to the log, from little to much. */
	public const LOG_LEVELS = array( WC_Log_Levels::ERROR, WC_Log_Levels::WARNING, WC_Log_Levels::INFO );

	public const MAX_DAYS = 36500;

	private const PAUSED   = 'pause_new';
	private const LOG      = 'log_level';
	private const DAYS     = 'keep_private_days';
	private const STATUSES = 'fulfillment_statuses';

	/**
	 * @param bool         $is_paused            Whether nobody can put a new configured product into the cart. Carts, orders and guards go on.
	 * @param string       $log_level            One of LOG_LEVELS.
	 * @param int|null     $keep_private_days    Days after which a finished order loses its private answers, null for never.
	 * @param bool         $deletes_on_uninstall Whether the configuration goes when the plugin is deleted.
	 * @param list<string> $fulfillment_statuses As stored, without `wc-`. Fulfillment\OrderStatuses says which ones apply.
	 */
	public function __construct(
		public bool $is_paused = false,
		public string $log_level = WC_Log_Levels::ERROR,
		public ?int $keep_private_days = null,
		public bool $deletes_on_uninstall = false,
		public array $fulfillment_statuses = array(),
	) {}

	public static function load(): self {
		$stored = get_option( self::OPTION );
		$stored = is_array( $stored ) ? $stored : array();

		return new self(
			true === ( $stored[ self::PAUSED ] ?? null ),
			self::level( $stored[ self::LOG ] ?? null ),
			self::days( $stored[ self::DAYS ] ?? null ),
			true === ( $stored[ Uninstaller::DELETE ] ?? null ),
			self::texts( $stored[ self::STATUSES ] ?? null )
		);
	}

	public static function level( mixed $value ): string {
		return in_array( $value, self::LOG_LEVELS, true ) ? $value : WC_Log_Levels::ERROR;
	}

	/** A number that makes no sense keeps the answers. */
	public static function days( mixed $value ): ?int {
		$days = is_numeric( $value ) ? (int) $value : 0;

		return $days >= 1 && $days <= self::MAX_DAYS ? $days : null;
	}

	/**
	 * @return list<string>
	 */
	public static function texts( mixed $values ): array {
		return is_array( $values ) ? array_values( array_filter( $values, is_string( ... ) ) ) : array();
	}

	public function save(): void {
		update_option(
			self::OPTION,
			array(
				self::PAUSED        => $this->is_paused,
				self::LOG           => $this->log_level,
				self::DAYS          => $this->keep_private_days,
				self::STATUSES      => $this->fulfillment_statuses,
				Uninstaller::DELETE => $this->deletes_on_uninstall,
			),
			false
		);
	}
}
