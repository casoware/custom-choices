/* What the script uses of the packages that WordPress and WooCommerce load. They bring no types of their own. */

declare module '@woocommerce/blocks-checkout' {
	interface Row {
		context: string;
		cartItem: { key: string };
	}

	type Filter< T > = (
		value: T,
		extensions: Record< string, unknown >,
		row: Row
	) => T;

	export function registerCheckoutFilters(
		namespace: string,
		filters: {
			cartItemClass?: Filter< string >;
			showRemoveItemLink?: Filter< boolean >;
		}
	): void;

	export function extensionCartUpdate( change: {
		namespace: string;
		data: Record< string, unknown >;
	} ): Promise< unknown >;
}

declare module '@woocommerce/block-data' {
	export function processErrorResponse(
		error: unknown,
		context?: string
	): void;
}

declare module '@woocommerce/settings' {
	export function getSetting< T >( name: string, fallback: T ): T;
}

declare module '@wordpress/data' {
	export function select( store: string ): {
		getCartData: () => unknown;
		hasFinishedResolution: ( selector: string ) => boolean;
	};

	export function subscribe( listener: () => void, store: string ): void;

	export function dispatch( store: string ): {
		createNotice: (
			status: string,
			content: string,
			options: { id: string; context: string }
		) => void;
		removeNotice: ( id: string, context: string ) => void;
	};
}

declare module '@wordpress/core-data' {
	export function useEntityRecords< T >(
		kind: string,
		name: string,
		query: Record< string, unknown >
	): { records: T[] | null };
}

declare module '@wordpress/block-editor' {
	export function useBlockProps(): Record< string, unknown >;
}

declare module '@wordpress/blocks' {
	export function registerBlockType(
		name: string,
		settings: Record< string, unknown >
	): void;
}

declare module '@wordpress/components' {
	export const ComboboxControl: import( 'react' ).FunctionComponent< {
		label: string;
		help: string;
		value: string;
		options: { value: string; label: string }[];
		onChange: ( value: string | null ) => void;
		onFilterValueChange: ( text: string ) => void;
		__next40pxDefaultSize: boolean;
	} >;
	export const Placeholder: import( 'react' ).FunctionComponent< {
		icon: string;
		label: string;
		instructions: string;
		children?: import( 'react' ).ReactNode;
	} >;
}

declare module '@wordpress/a11y' {
	export function speak( text: string, politeness?: string ): void;
}
