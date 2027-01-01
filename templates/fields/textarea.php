<?php
/**
 * A text with several lines.
 *
 * @var array{
 *     id: string, path: string, name: string, state: string, label: string, help: string, required: bool, enabled: bool, reason: string, error: string,
 *     value: string, placeholder: string, limits: string, price: string, asks: list<array<string, mixed>>
 * } $view
 */

declare( strict_types=1 );

use Casoware\CustomChoices\Storefront\Template;

defined( 'ABSPATH' ) || exit;

?>
<div class="cwchoice-field cwchoice-field--textarea" data-cwchoice-control="<?php echo esc_attr( $view['path'] ); ?>" data-cwchoice-state="<?php echo esc_attr( $view['state'] ); ?>">
	<label for="<?php echo esc_attr( $view['id'] ); ?>"><?php Template::render( 'parts/label', $view ); ?></label>
	<textarea id="<?php echo esc_attr( $view['id'] ); ?>" name="<?php echo esc_attr( $view['name'] ); ?>" rows="3" placeholder="<?php echo esc_attr( $view['placeholder'] ); ?>" autocomplete="off" data-cwchoice-input aria-describedby="<?php echo esc_attr( "{$view['id']}-hint {$view['id']}-help {$view['id']}-reason {$view['id']}-error" ); ?>"<?php echo $view['required'] ? ' aria-required="true"' : ''; ?><?php echo '' === $view['error'] ? '' : ' aria-invalid="true"'; ?><?php disabled( ! $view['enabled'] ); ?>><?php echo esc_textarea( $view['value'] ); ?></textarea>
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
	?>
</div>
