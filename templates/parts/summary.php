<?php
/**
 * The price in lines. The script writes the same elements after each change.
 *
 * @var array{summary: array{lines: list<array{path: string, label: string, name: string, units: int|null, price: string, notes: list<string>}>, total: string, suffix: string}|null} $view
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

?>
<div class="cwchoice-summary" data-cwchoice-summary<?php echo null === $view['summary'] ? ' hidden' : ''; ?>>
	<ul class="cwchoice-lines" data-cwchoice-lines>
		<?php foreach ( $view['summary']['lines'] ?? array() as $cwchoice_line ) : ?>
			<li class="cwchoice-line">
				<span class="cwchoice-line__name">
					<?php
					echo esc_html( in_array( $cwchoice_line['label'], array( '', $cwchoice_line['name'] ), true ) ? $cwchoice_line['name'] : "{$cwchoice_line['label']}: {$cwchoice_line['name']}" );
					?>
					<?php if ( null !== $cwchoice_line['units'] ) : ?>
						<span class="cwchoice-line__units">&times;&nbsp;<?php echo esc_html( number_format_i18n( $cwchoice_line['units'] ) ); ?></span>
					<?php endif; ?>
				</span>
				<span class="cwchoice-line__price"><?php echo esc_html( $cwchoice_line['price'] ); ?></span>
				<?php foreach ( $cwchoice_line['notes'] as $cwchoice_note ) : ?>
					<span class="cwchoice-line__note"><?php echo esc_html( $cwchoice_note ); ?></span>
				<?php endforeach; ?>
			</li>
		<?php endforeach; ?>
	</ul>
	<p class="cwchoice-total">
		<span><?php esc_html_e( 'Total before coupons', 'casoware-custom-choices' ); ?></span>
		<span class="cwchoice-total__price"><strong data-cwchoice-total><?php echo esc_html( $view['summary']['total'] ?? '' ); ?></strong> <small data-cwchoice-suffix><?php echo esc_html( $view['summary']['suffix'] ?? '' ); ?></small></span>
	</p>
</div>
