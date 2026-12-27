import { useEffect, useRef, useState } from '@wordpress/element';
import { printJson, type JsonObject } from '../model/json';
import { type Issue, previewDefinition } from '../session/api';
import { ApiError } from '../session/error';
import type { FormControl } from './trial';

export interface Staff {
	reaches: boolean;
	rules: {
		rule: string;
		reason: string;
		scope: string;
		holds: boolean | null;
	}[];
	prices: {
		path: string;
		name: string;
		units: number;
		steps: {
			step: string;
			label: string;
			changeText: string;
			amountText: string;
		}[];
	}[];
	offers: { path: string; wins: boolean }[];
	stock: {
		ownerId: number;
		name: string;
		needed: number;
		available: number | null;
		tracked: boolean;
	}[];
	lines: {
		path: string;
		sku: string;
		name: string;
		units: number;
		fulfillment: string | null;
	}[];
	packages: { id: string; containers: number; grams: number }[];
}

export interface PreviewAnswer {
	valid: boolean;
	issues: Issue[];
	revision?: string;
	summary?: {
		lines: {
			path: string;
			label: string;
			name: string;
			units: number | null;
			price: string;
			notes: string[];
		}[];
		total: string;
		suffix: string;
	} | null;
	form: FormControl[];
	staff: Staff;
}

export interface PreviewState {
	answer: PreviewAnswer | null;
	/** Why there is no newer one. */
	error: string;
	isBusy: boolean;
}

const PAUSE = 400;

/**
 * Ask the server how the draft behaves. Only the answer to the last question is used.
 *
 * @param key      Of the definition; empty while it is not stored.
 * @param document The draft.
 * @param question Host, quantity, role and selection; null while they are not complete.
 * @param onAnswer Gets every answer that counts.
 */
export function usePreview(
	key: string,
	document: JsonObject,
	question: Record< string, unknown > | null,
	onAnswer: ( answer: PreviewAnswer ) => void
): PreviewState {
	const [ state, setState ] = useState< PreviewState >( {
		answer: null,
		error: '',
		isBusy: false,
	} );
	const body =
		key && question
			? JSON.stringify( { ...question, document: printJson( document ) } )
			: '';
	const heard = useRef( onAnswer );
	heard.current = onAnswer;

	useEffect( () => {
		if ( ! body ) {
			return;
		}

		const abort = new AbortController();
		const timer = setTimeout( async () => {
			setState( ( now ) => ( { ...now, isBusy: true } ) );

			try {
				const answer = await previewDefinition< PreviewAnswer >(
					key,
					JSON.parse( body ),
					abort.signal
				);

				if ( ! abort.signal.aborted ) {
					setState( { answer, error: '', isBusy: false } );
					heard.current( answer );
				}
			} catch ( error ) {
				if ( ! abort.signal.aborted ) {
					setState( ( now ) => ( {
						...now,
						error: error instanceof ApiError ? error.message : '',
						isBusy: false,
					} ) );
				}
			}
		}, PAUSE );

		return () => {
			clearTimeout( timer );
			abort.abort();
		};
	}, [ key, body ] );

	return state;
}
