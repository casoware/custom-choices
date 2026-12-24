<?php
/**
 * A yes or no. A browser sends nothing for an empty checkbox, so a hidden field says "no" once there was an answer. A
 * question that nobody touched has none.
 *
 * @var array{
 *     id: string, path: string, name: string, state: string, label: string, help: string, required: bool, enabled: bool, reason: string, error: string,
 *     answered: bool, checked: bool, price: string, asks: list<array<string, mixed>>
 * } $view
 */

declare( strict_types=1 );

use Casoware\CustomChoices\Storefront\Template;

defined( 'ABSPATH' ) || exit;

?>
<div class="cwchoice-field cwchoice-field--toggle" data-cwchoice-control="<?php echo esc_attr( $view['path'] ); ?>" data-cwchoice-state="<?php echo esc_attr( $view['state'] ); ?>">
	<?php if ( $view['answered'] ) : ?>
		<input type="hidden" name="<?php echo esc_attr( $view['name'] ); ?>" value="0"<?php disabled( ! $view['enabled'] ); ?>>
	<?php endif; ?>
	<label class="cwchoice-choice" for="<?php echo esc_attr( $view['id'] ); ?>">
		<input type="checkbox" id="<?php echo esc_attr( $view['id'] ); ?>" name="<?php echo esc_attr( $view['name'] ); ?>" value="1" data-cwchoice-input aria-describedby="<?php echo esc_attr( "{$view['id']}-help {$view['id']}-reason {$view['id']}-error" ); ?>"<?php echo $view['required'] ? ' aria-required="true"' : ''; ?><?php echo '' === $view['error'] ? '' : ' aria-invalid="true"'; ?><?php checked( $view['checked'] ); ?><?php disabled( ! $view['enabled'] ); ?>>
		<span class="cwchoice-choice__name"><?php Template::render( 'parts/label', $view ); ?></span>
		<span class="cwchoice-price"><?php echo esc_html( $view['price'] ); ?></span>
	</label>
	<?php
	Template::render( 'parts/foot', $view );
	Template::render(
		'parts/asks',
		array(
			'key'  => '1',
			'asks' => $view['asks'],
		)
	);
	?>
</div>
