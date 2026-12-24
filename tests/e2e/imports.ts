import { expect, type Page } from '@playwright/test';

export const IMPORT = '/wp-admin/admin.php?page=casoware-custom-choices-import';

export const FIELD = '90000000000000027';

/** Label, amount and 1 for an option that shoppers see. */
export type Option = [ string, string, 0 | 1 ];

/** What the lamp and the mat of the test store have. */
export const OPTIONS: Option[] = [
	[ 'Base', '', 1 ],
	[ 'Loose', '4.00', 1 ],
	[ 'Old', '8.00', 0 ],
];

/**
 * A dropdown as another plugin stores it.
 *
 * @param options
 * @param changes
 */
export const dropdown = (
	options: Option[] = OPTIONS,
	changes: Record< string, unknown > = {}
) => ( {
	name: 'Mounting hardware',
	description_enable: 1,
	description: 'What the lamp hangs on.',
	type: 'multiple_choice',
	display: 'select',
	position: 0,
	required: 0,
	default: '',
	options: options.map( ( [ label, price, visibility ] ) => ( {
		label,
		price,
		price_type: 'quantity_based',
		visibility,
	} ) ),
	id: FIELD,
	...changes,
} );

/**
 * Give a product dropdowns, or read them, as staff.
 *
 * @param page
 * @param product
 * @param groups
 */
export async function dropdownsOf(
	page: Page,
	product: number,
	groups?: object[]
): Promise< unknown > {
	const nonce = await (
		await page.request.get( '/wp-admin/admin-ajax.php?action=rest-nonce' )
	).text();
	const answer = await page.request.fetch(
		`/wp-json/wc/v3/products/${ product }`,
		{
			method: groups ? 'PUT' : 'GET',
			headers: { 'X-WP-Nonce': nonce },
			...( groups && {
				data: {
					meta_data: [ { key: '_product_addons', value: groups } ],
				},
			} ),
		}
	);
	expect( answer.ok(), await answer.text() ).toBe( true );
	const { meta_data: metadata } = ( await answer.json() ) as {
		meta_data: { key: string; value: unknown }[];
	};
	return metadata.find( ( { key } ) => key === '_product_addons' )?.value;
}

/**
 * Press a button that sends a form, and wait for the message of the next page.
 *
 * @param page
 * @param name
 * @param message
 */
export async function press(
	page: Page,
	name: string,
	message: string | RegExp
): Promise< void > {
	await page
		.getByRole( 'button', { name, exact: true } )
		.filter( { visible: true } )
		.last()
		.click();
	await expect( page.locator( '.cwchoice-import .notice' ) ).toContainText(
		message
	);
}
