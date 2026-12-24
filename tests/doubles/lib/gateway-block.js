( ( { registerPaymentMethod }, { createElement } ) => {
	registerPaymentMethod( {
		name: 'cwchoice_test',
		label: 'Test payment',
		ariaLabel: 'Test payment',
		content: createElement( 'p', null, 'No money moves.' ),
		edit: createElement( 'p', null, 'No money moves.' ),
		canMakePayment: () => true,
		supports: { features: [ 'products' ] },
	} );
} )( window.wc.wcBlocksRegistry, window.wp.element );
