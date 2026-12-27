import './style.scss';

import { processErrorResponse } from '@woocommerce/block-data';
import {
	extensionCartUpdate,
	registerCheckoutFilters,
} from '@woocommerce/blocks-checkout';
import { getSetting } from '@woocommerce/settings';
// WordPress loads it; it is not bundled.
// eslint-disable-next-line import/no-extraneous-dependencies
import { speak } from '@wordpress/a11y';
import { dispatch, select, subscribe } from '@wordpress/data';
// The same.
// eslint-disable-next-line import/no-extraneous-dependencies
import { addFilter } from '@wordpress/hooks';
import { RequestId } from '../configurator/request';
import { editLink, refocus, rowInPlaceOf, shownKeys } from './focus';
import {
	canRemove,
	isTold,
	NAMESPACE,
	removedBetween,
	rowClass,
	type Cart,
	type Removed,
} from './rows';

/*
 * Groups in the Cart and Checkout blocks. The links in the details of an item work without this script; with it the
 * page stays. The rest is what the blocks do for ordinary items and cannot do for groups: they focus a row that goes
 * away with the one that was removed, and they offer no undo.
 */

const STORE = 'wc/store/cart';
const NOTICES = 'core/notices';
const NOTICE = { id: 'cwchoice-removed', context: 'wc/cart' };

/** Of the link. Notices keep the address of a link and drop its class. */
const UNDO = '#cwchoice-undo';

const texts = getSetting( `${ NAMESPACE }_data`, {
	removed: '',
	undo: '',
	updated: '',
	restored: '',
} );
const requests = new RequestId();
let removed: Removed | null = null;

/** Keys of the rows that went with it. WooCommerce tells of each for some seconds. */
let gone = new Set< string >();
let isBusy = false;

/**
 * Change a group, tell about it and leave the focus at the group.
 *
 * @param group
 * @param data  Operation and its other fields.
 * @param said  When it is done.
 */
async function change(
	group: string,
	data: Record< string, unknown >,
	said: string
): Promise< void > {
	if ( isBusy ) {
		return;
	}

	isBusy = true;
	const input = { ...data, groupId: group };

	try {
		await extensionCartUpdate( {
			namespace: NAMESPACE,
			data: {
				...input,
				requestId: requests.for( JSON.stringify( input ) ),
			},
		} );
		requests.settle();
		const outdated = [ NOTICE.id ];

		if ( data.op === 'undo' ) {
			outdated.push(
				...[ ...gone ].map( ( key ) => `${ key }-removed` )
			);
		}

		removed = null;
		outdated.forEach( ( id ) =>
			dispatch( NOTICES ).removeNotice( id, NOTICE.context )
		);
		speak( said );
		refocus(
			() => !! editLink( group ),
			() => editLink( group )
		);
	} catch ( error ) {
		processErrorResponse(
			error,
			document.querySelector( '.wp-block-woocommerce-checkout' )
				? 'wc/checkout'
				: NOTICE.context
		);
	} finally {
		isBusy = false;
	}
}

document.addEventListener( 'click', ( event ) => {
	const link =
		event.target instanceof Element
			? event.target.closest< HTMLAnchorElement >(
					`a.cwchoice-accept, a[href="${ UNDO }"]`
				)
			: null;

	if (
		! link ||
		event.button !== 0 ||
		event.metaKey ||
		event.ctrlKey ||
		event.shiftKey ||
		event.altKey
	) {
		return;
	}

	event.preventDefault();

	if ( link.classList.contains( 'cwchoice-accept' ) ) {
		const query = new URL( link.href ).searchParams;

		change(
			query.get( 'cwchoice_accept' ) ?? '',
			{
				op: 'accept',
				groupVersion: Number( query.get( 'cwchoice_version' ) ),
				quoteFingerprint: query.get( 'cwchoice_quote' ) ?? '',
			},
			texts.updated
		);
	} else if ( removed ) {
		change( removed.group, { op: 'undo' }, texts.restored );
	}
} );

/**
 * Say what was removed, with a way back.
 *
 * @param what
 */
function offerUndo( what: Removed ): void {
	const undo = document.createElement( 'a' );
	undo.href = UNDO;
	undo.textContent = texts.undo;

	removed = what;
	dispatch( NOTICES ).createNotice(
		'success',
		`${ texts.removed.replace( '%s', () => what.name ) } ${
			undo.outerHTML
		}`,
		NOTICE
	);
}

let cart: Cart | null = null;

function follow(): void {
	const store = select( STORE );

	if ( ! store.hasFinishedResolution( 'getCartData' ) ) {
		return;
	}

	const before = cart;
	cart = store.getCartData() as Cart;

	if ( ! before || before.items === cart.items ) {
		return;
	}

	const what = removedBetween( before, cart );

	if ( ! what ) {
		return;
	}

	const now = new Set( cart.items.map( ( { key } ) => key ) );
	const keys = before.items.map( ( { key } ) => key );
	gone = new Set( keys.filter( ( key ) => ! now.has( key ) ) );

	offerUndo( what );
	refocus(
		() => shownKeys().every( ( key ) => now.has( key ) ),
		() =>
			rowInPlaceOf( keys, gone ) ??
			document.querySelector< HTMLElement >( `a[href="${ UNDO }"]` )
	);
}

registerCheckoutFilters( NAMESPACE, {
	cartItemClass: rowClass,
	showRemoveItemLink: canRemove,
} );

for ( const event of [ 'removed', 'quantity_changed' ] ) {
	addFilter(
		`woocommerce_show_cart_item_${ event }_notice`,
		NAMESPACE,
		isTold
	);
}

follow();
subscribe( follow, STORE );
