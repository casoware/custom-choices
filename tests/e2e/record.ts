import type { Browser, Page } from '@playwright/test';
import { logIn } from './shopper';
import { expect } from './store';

// The stored order as WooCommerce's REST API tells it to staff, and what of it one purchase shares with another.

interface Meta {
	id?: number;
	key: string;
	value: unknown;
}

interface Item {
	id?: number;
	product_id?: number;
	variation_id?: number;
	quantity?: number;
	subtotal?: string;
	subtotal_tax?: string;
	total: string;
	total_tax: string;
	meta_data: Meta[];
}

export interface StoredOrder {
	[ field: string ]: unknown;
	id: number;
	version: string;
	created_via: string;
	customer_id: number;
	discount_total: string;
	shipping_total: string;
	shipping_tax: string;
	total: string;
	total_tax: string;
	meta_data: Meta[];
	line_items: Item[];
	shipping_lines: Item[];
	tax_lines: { id?: number; meta_data: Meta[] }[];
}

/** What a flow cannot share with another one, and why. Every other field of the order is compared. */
const LEFT_OUT: Record< string, string > = {
	id: 'order ID',
	number: 'order ID',
	order_key: 'key of this order',
	cart_hash: 'hash over the keys of the cart rows and the group UUID',
	payment_url: 'order ID, order key and the checkout page of the channel',
	_links: 'order ID and customer ID',
	date_created: 'time',
	date_created_gmt: 'time',
	date_modified: 'time',
	date_modified_gmt: 'time',
	customer_id: 'customer; each flow checks it on its own',
	customer_ip_address: 'customer: the address differs between the two stores',
	customer_user_agent: 'customer: the browser, which changes with its image',
	created_via: 'checkout channel; each flow checks it on its own',
	version: 'WooCommerce version of the pair; each flow checks it on its own',
};

/** Order metadata with the same purpose. The item and meta row IDs are left out as well. */
const LEFT_OUT_META: Record< string, string > = {
	_cart_order_items_snapshot:
		'checkout channel: hashes of the classic checkout over item IDs',
	_line_items_hash: 'checkout channel: hash of the Store API over items',
	_shipping_hash: 'checkout channel: hash of the Store API over items',
	_fees_hash: 'checkout channel: hash of the Store API over items',
	_coupons_hash: 'checkout channel: hash of the Store API over items',
	_taxes_hash: 'checkout channel: hash of the Store API over items',
	_debug_log_source_pending_deletion:
		'random name of the log that WooCommerce keeps while it places an order',
	_wc_order_attribution_referrer: 'customer: where the visit came from',
	_wc_order_attribution_session_entry:
		'customer: the first page of the visit',
	_wc_order_attribution_session_pages: 'customer: pages seen in the visit',
	_wc_order_attribution_session_start_time: 'time',
	_wc_order_attribution_user_agent: 'customer: the browser',
	_cwchoice_recorded:
		'note of a background job, when it has told other plugins of the order',
	_cwchoice_recorded_items:
		'order item IDs, and only the Store API records them',
	_cwchoice_recorded_total:
		'checkout channel: only the Store API records it, and the total is compared',
	_cwchoice_work_order:
		'order ID, and hashes of the items and the snapshot, which are compared',
};

/**
 * Staff reading the REST API of WooCommerce, in a browser of their own.
 *
 * @param browser
 * @param baseURL
 */
export async function openStaff(
	browser: Browser,
	baseURL: string | undefined
): Promise< {
	get: < T >( route: string ) => Promise< T >;
	close: () => Promise< void >;
} > {
	// Staff have JavaScript, also when the test switched it off for the shopper.
	const page: Page = await browser.newPage( {
		baseURL,
		javaScriptEnabled: true,
	} );
	await logIn( page, 'manager' );
	const nonce = await (
		await page.request.get( '/wp-admin/admin-ajax.php?action=rest-nonce' )
	).text();

	return {
		get: async < T >( route: string ): Promise< T > => {
			const response = await page.request.get(
				`/wp-json/wc/v3/${ route }`,
				{ headers: { 'X-WP-Nonce': nonce } }
			);
			expect( response.ok(), await response.text() ).toBe( true );
			return response.json();
		},
		close: () => page.close(),
	};
}

/**
 * The ID of the only group of an order.
 *
 * @param order
 */
export function groupOf( order: StoredOrder ): string {
	const ids = order.meta_data
		.filter( ( { key } ) => key.startsWith( '_cwchoice_snapshot_' ) )
		.map( ( { key } ) => key.slice( '_cwchoice_snapshot_'.length ) );
	expect( ids ).toHaveLength( 1 );
	return ids[ 0 ] as string;
}

const withoutId = < T extends { id?: number } >( { id, ...rest }: T ) => rest;

const items = < T extends { id?: number; meta_data: Meta[] } >( list: T[] ) =>
	list.map( ( item ) => ( {
		...withoutId( item ),
		meta_data: item.meta_data.map( withoutId ),
	} ) );

/**
 * The order without what has to differ. The group UUID becomes "<group>", so that what it ties together is still
 * compared, and the snapshot is read, so that a difference names its field.
 *
 * @param order
 */
export function comparable( order: StoredOrder ): Record< string, unknown > {
	const copy = JSON.parse(
		JSON.stringify( order ).replaceAll( groupOf( order ), '<group>' )
	) as StoredOrder;
	const meta = copy.meta_data.filter(
		( { key } ) => ! ( key in LEFT_OUT_META )
	);
	expect( new Set( meta.map( ( { key } ) => key ) ).size ).toBe(
		meta.length
	);

	return {
		...Object.fromEntries(
			Object.entries( copy ).filter(
				( [ key ] ) => ! ( key in LEFT_OUT )
			)
		),
		meta_data: Object.fromEntries(
			meta.map( ( { key, value } ) => [
				key,
				key.startsWith( '_cwchoice_' )
					? JSON.parse( value as string )
					: value,
			] )
		),
		line_items: items( copy.line_items ),
		shipping_lines: items( copy.shipping_lines ),
		tax_lines: items( copy.tax_lines ),
	};
}

/**
 * A record as a browser without JavaScript leaves it: a script of WooCommerce tells where the visitor came from.
 *
 * @param record
 */
export function withoutAttribution(
	record: Record< string, unknown >
): Record< string, unknown > {
	return {
		...record,
		meta_data: Object.fromEntries(
			Object.entries( record.meta_data as object ).filter(
				( [ key ] ) => ! key.startsWith( '_wc_order_attribution_' )
			)
		),
	};
}
