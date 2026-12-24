import { guardForm } from './guard';
import { drawPanel } from './panel';
import './style.scss';

const root = document.getElementById( 'cwchoice-product-panel' );
const form = document.querySelector< HTMLFormElement >( 'form#post' );

if ( root ) {
	drawPanel( root );
}

if ( form ) {
	guardForm( form );
}
