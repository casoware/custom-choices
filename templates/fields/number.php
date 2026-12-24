<?php
/**
 * A number or an amount of money, as the shop writes them. The name of the field starts with "cwchoice[numbers]": the
 * server reads its separators. It is no type="number", which has separators of its own and loses what it cannot read.
 *
 * @var array{
 *     id: string, path: string, name: string, state: string, label: string, help: string, required: bool, enabled: bool, reason: string, error: string,
 *     value: string, placeholder: string, limits: string, price: string, inputmode: string, currency: string, is_after: bool,
 *     asks: list<array<string, mixed>>, unit_asks: list<array<string, mixed>>
 * } $view
 */

declare( strict_types=1 );

use Casoware\CustomChoices\Storefront\Template;

defined( 'ABSPATH' ) || exit;

?>
<div class="cwchoice-field cwchoice-field--number" data-cwchoice-control="<?php echo esc_attr( $view['path'] ); ?>" data-cwchoice-state="<?php echo esc_attr( $view['state'] ); ?>">
	<label for="<?php echo esc_attr( $view['id'] ); ?>"><?php Template::render( 'parts/label', $view ); ?></label>
	<div class="cwchoice-number<?php echo $view['is_after'] ? ' cwchoice-number--after' : ''; ?>">
		<?php if ( '' !== $view['currency'] ) : ?>
			<span class="cwchoice-number__currency" id="<?php echo esc_attr( $view['id'] ); ?>-currency"><?php echo esc_html( $view['currency'] ); ?></span>
		<?php endif; ?>
		<input type="text" id="<?php echo esc_attr( $view['id'] ); ?>" name="<?php echo esc_attr( $view['name'] ); ?>" value="<?php echo esc_attr( $view['value'] ); ?>" placeholder="<?php echo esc_attr( $view['placeholder'] ); ?>" inputmode="<?php echo esc_attr( $view['inputmode'] ); ?>" autocomplete="off" data-cwchoice-input aria-describedby="<?php echo esc_attr( "{$view['id']}-currency {$view['id']}-hint {$view['id']}-help {$view['id']}-reason {$view['id']}-error" ); ?>"<?php echo $view['required'] ? ' aria-required="true"' : ''; ?><?php echo '' === $view['error'] ? '' : ' aria-invalid="true"'; ?><?php disabled( ! $view['enabled'] ); ?>>
	</div>
	<?php
	Template::render( 'parts/hint', $view );
	Template::render( 'parts/foot', $view );
	Template::render(
		'parts/asks',
		array(
			'key'  => '*',
			'asks' => $view['asks'],
		)
	);
	// Only for more than zero units.
	Template::render(
		'parts/asks',
		array(
			'key'  => '+',
			'asks' => $view['unit_asks'],
		)
	);
	?>
</div>
