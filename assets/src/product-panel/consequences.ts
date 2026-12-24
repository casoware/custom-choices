/** Where a published definition offers or adds this product or one of its variations. */
export interface UsedPlace {
	/** Of the field or slot. */
	label: string;
	/** Null when the whole product is meant. */
	variationId: number | null;
	/** `linked` unless the part can become an item of its own. */
	link: string;
	/** Sales mode of the variation itself; empty without one. */
	mode: string;
	/** Whether the variation has a SKU of its own. */
	hasOwnSku: boolean;
}

export interface Use {
	title: string;
	/** Empty for people who may not open the definition. */
	url: string;
	/** For which products it is. */
	hosts: string[];
}

export interface Uses {
	parts: ( Use & { places: UsedPlace[] } )[];
	/** Definitions that give this product choices. */
	hosts: Use[];
	/** Whether there are more than these. */
	more: boolean;
}

/** What the form says about a product or variation. */
export interface Facts {
	mode: string;
	isPublished: boolean;
	hasPrice: boolean;
	hasSku: boolean;
	type: string;
	countsStock: boolean;
	isGone: boolean;
}

export interface Change {
	before: Facts;
	after: Facts;
}

export type Reason =
	'gone' | 'status' | 'type' | 'mode' | 'alone' | 'price' | 'sku' | 'stock';

export interface Consequence {
	use: Use;
	/** Labels of the places that suffer; empty when the product is the host. */
	places: string[];
	reasons: Reason[];
}

const PART = [ 'both', 'component_only' ];
const ALONE = [ '', 'retail', 'both' ];

/**
 * What published definitions lose with the changes in the form. The rules are those of the publication: a part exists,
 * is published and approved, and has a price and a SKU.
 *
 * @param uses
 * @param product    The change of the product.
 * @param variations Those of variations, by ID.
 */
export function consequencesOf(
	uses: Uses,
	product: Change,
	variations: ReadonlyMap< number, Change >
): Consequence[] {
	const found: Consequence[] = [];

	for ( const use of uses.parts ) {
		const reasons = new Set< Reason >();
		const places = use.places.filter( ( place ) => {
			const here = reasonsOf(
				place,
				product,
				place.variationId === null
					? undefined
					: variations.get( place.variationId )
			);
			here.forEach( ( reason ) => reasons.add( reason ) );
			return here.length > 0;
		} );

		if ( places.length > 0 ) {
			found.push( {
				use,
				places: [ ...new Set( places.map( ( { label } ) => label ) ) ],
				reasons: [ ...reasons ],
			} );
		}
	}

	const changes = [ product, ...variations.values() ];

	// Without a SKU nobody can buy the product with its choices.
	if (
		changes.some( ( change ) => isLost( change, ( { hasSku } ) => hasSku ) )
	) {
		uses.hosts.forEach( ( use ) =>
			found.push( { use, places: [], reasons: [ 'sku' ] } )
		);
	}

	return found;
}

const isLost = (
	{ before, after }: Change,
	has: ( facts: Facts ) => boolean
): boolean => has( before ) && ! has( after );

function reasonsOf(
	place: UsedPlace,
	product: Change,
	variation: Change | undefined
): Reason[] {
	const isVariation = place.variationId !== null;
	/**
	 * The own value of the variation, whether its form is open or not.
	 * @param read
	 * @param stored
	 */
	const own = < T >( read: ( facts: Facts ) => T, stored: T ) => ( {
		before: variation ? read( variation.before ) : stored,
		after: variation ? read( variation.after ) : stored,
	} );
	const mode = own( ( facts ) => facts.mode, place.mode );
	const sku = own( ( facts ) => facts.hasSku, place.hasOwnSku );
	const isPart = ( when: 'before' | 'after' ) =>
		PART.includes( product[ when ].mode ) &&
		( ! isVariation ||
			mode[ when ] === '' ||
			PART.includes( mode[ when ] ) );
	const isSoldAlone = ( when: 'before' | 'after' ) =>
		ALONE.includes( product[ when ].mode ) &&
		( ! isVariation || ALONE.includes( mode[ when ] ) );
	const hasSku = ( when: 'before' | 'after' ) =>
		product[ when ].hasSku || ( isVariation && sku[ when ] );
	const priced = isVariation ? variation : product;
	const all = variation ? [ product, variation ] : [ product ];
	const lost: Record< Reason, boolean > = {
		gone: all.some( ( change ) =>
			isLost( change, ( { isGone } ) => ! isGone )
		),
		status: all.some( ( change ) =>
			isLost( change, ( { isPublished } ) => isPublished )
		),
		type: product.before.type !== product.after.type,
		mode: isPart( 'before' ) && ! isPart( 'after' ),
		alone:
			place.link !== '' &&
			place.link !== 'linked' &&
			isSoldAlone( 'before' ) &&
			! isSoldAlone( 'after' ),
		price:
			priced !== undefined &&
			// The price of a product with variations is not its own.
			( isVariation || product.before.type === 'simple' ) &&
			isLost( priced, ( { hasPrice } ) => hasPrice ),
		sku: hasSku( 'before' ) && ! hasSku( 'after' ),
		stock: all.some(
			( { before, after } ) => before.countsStock !== after.countsStock
		),
	};

	// Whatever else changes in a product that is gone does not matter.
	return lost.gone
		? [ 'gone' ]
		: ( Object.keys( lost ) as Reason[] ).filter(
				( reason ) => lost[ reason ]
			);
}
