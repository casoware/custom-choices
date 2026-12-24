<?php
/**
 * A short text, an email address or a web address. The field is a plain text field for all of them: a browser rewrites
 * or refuses what is entered into others, before the shop could say what is wrong.
 *
 * @var array{
 *     id: string, path: string, name: string, state: string, label: string, help: string, required: bool, enabled: bool, reason: string, error: string,
 *     type: string, value: string, placeholder: string, limits: string, price: string, inputmode: string, autocomplete: string, asks: list<array<string, mixed>>
 * } $view
 */

declare( strict_types=1 );

use Casoware\CustomChoices\Storefront\Template;

defined( 'ABSPATH' ) || exit;

?>
<div class="cwchoice-field cwchoice-field--text" data-cwchoice-control="<?php echo esc_attr( $view['path'] ); ?>" data-cwchoice-state="<?php echo esc_attr( $view['state'] ); ?>">
	<label for="<?php echo esc_attr( $view['id'] ); ?>"><?php Template::render( 'parts/label', $view ); ?></label>
	<input type="text" id="<?php echo esc_attr( $view['id'] ); ?>" name="<?php echo esc_attr( $view['name'] ); ?>" value="<?php echo esc_attr( $view['value'] ); ?>" placeholder="<?php echo esc_attr( $view['placeholder'] ); ?>" inputmode="<?php echo esc_attr( $view['inputmode'] ); ?>" autocomplete="<?php echo esc_attr( $view['autocomplete'] ); ?>"<?php echo 'text' === $view['type'] ? '' : ' autocapitalize="none" spellcheck="false"'; ?> data-cwchoice-input aria-describedby="<?php echo esc_attr( "{$view['id']}-hint {$view['id']}-help {$view['id']}-reason {$view['id']}-error" ); ?>"<?php echo $view['required'] ? ' aria-required="true"' : ''; ?><?php echo '' === $view['error'] ? '' : ' aria-invalid="true"'; ?><?php disabled( ! $view['enabled'] ); ?>>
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
