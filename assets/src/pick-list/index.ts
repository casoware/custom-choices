import './style.scss';

document.addEventListener( 'click', ( event ) => {
	if (
		event.target instanceof Element &&
		event.target.closest( '[data-cwchoice-print]' )
	) {
		window.print();
	}
} );
