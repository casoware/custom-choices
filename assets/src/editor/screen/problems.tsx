import { Button } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { isPresent, pathOfPart, type Place, placeOf } from '../model/issues';
import { named } from '../labels';
import { nodeLabel } from '../model/describe';
import { type JsonObject, objectsAt } from '../model/json';
import type { Issue, Problem, Warning } from '../session/api';
import { settings } from '../settings';

/**
 * Where an issue is, in words.
 *
 * @param path     Of the issue.
 * @param document
 */
export function sourceOf( path: string, document: JsonObject ): string {
	const place: Place = placeOf( path );

	switch ( place.kind ) {
		case 'node': {
			const node = objectsAt( document, 'nodes' )[ place.index ];
			return node ? nodeLabel( node ) : path;
		}
		case 'rule':
			return sprintf(
				/* translators: %d: position of a rule. */
				__( 'Rule %d', 'casoware-custom-choices' ),
				place.index + 1
			);
		case 'targets':
			return __( 'Where it applies', 'casoware-custom-choices' );
		case 'translations':
			return __( 'Translations', 'casoware-custom-choices' );
		default:
			return /^(package|placement|preset|example)/.test( path )
				? __( 'Settings', 'casoware-custom-choices' )
				: __( 'Definition', 'casoware-custom-choices' );
	}
}

/**
 * What keeps the definition from being published, with buttons that lead there.
 *
 * @param props
 * @param props.issues
 * @param props.problems About products of the shop.
 * @param props.document
 * @param props.onGo     Opens the place of an issue.
 */
export const IssueList = ( {
	issues,
	problems,
	document,
	onGo,
}: {
	issues: Issue[];
	problems: Problem[];
	document: JsonObject;
	onGo: ( path: string ) => void;
} ) => (
	<ul className="cwchoice-issues">
		{ issues.map( ( issue, index ) => (
			<li key={ `${ issue.path }/${ index }` }>
				<Button variant="link" onClick={ () => onGo( issue.path ) }>
					{ sourceOf( issue.path, document ) }
				</Button>
				<span>{ issue.message }</span>
			</li>
		) ) }
		{ problems.map( ( problem, index ) => (
			<li key={ `${ problem.productId }/${ index }` }>
				<Source
					problem={ problem }
					document={ document }
					onGo={ onGo }
				/>
				<a
					href={
						problem.editUrl ||
						`${ settings.adminUrl }post.php?post=${ problem.productId }&action=edit`
					}
					target="_blank"
					rel="noreferrer"
				>
					{ problem.name || `#${ problem.productId }` }
					<span className="screen-reader-text">
						{ __(
							'(opens in a new tab)',
							'casoware-custom-choices'
						) }
					</span>
				</a>
				<span>{ problem.message }</span>
			</li>
		) ) }
	</ul>
);

function Source( {
	problem: { path, productId },
	document,
	onGo,
}: {
	problem: Problem;
	document: JsonObject;
	onGo: ( path: string ) => void;
} ) {
	const place = pathOfPart( document, path, productId );

	return place ? (
		<Button variant="link" onClick={ () => onGo( place ) }>
			{ sourceOf( place, document ) }
		</Button>
	) : null;
}

/**
 * Problems of offered products as issues of the places that offer them.
 *
 * @param problems
 * @param document That was checked.
 */
export const issuesOfParts = (
	problems: Problem[],
	document: JsonObject
): Issue[] =>
	problems.flatMap( ( { error, path, productId, name, message } ) => {
		const place = pathOfPart( document, path, productId );
		return place
			? [ { error, path: place, message: named( name, message ) } ]
			: [];
	} );

/**
 * The issues that are still about the document on the screen.
 *
 * @param issues
 * @param checked  The document that they are about.
 * @param document On the screen.
 */
export const present = (
	issues: Issue[],
	checked: JsonObject,
	document: JsonObject
) =>
	checked === document
		? issues
		: issues.filter( ( { path } ) => isPresent( path, checked, document ) );

/**
 * What the author should know before publishing. It keeps nothing from being published.
 *
 * @param props
 * @param props.warnings
 */
export const WarningList = ( {
	warnings,
}: {
	warnings: readonly Warning[];
} ) => (
	<ul className="cwchoice-issues cwchoice-warnings">
		{ warnings.map( ( { code, message } ) => (
			<li key={ code }>
				<span>{ message }</span>
			</li>
		) ) }
	</ul>
);

export const warningText = () =>
	__( 'To know before publishing', 'casoware-custom-choices' );

export const countText = ( count: number ) =>
	sprintf(
		/* translators: %d: number of problems. */
		_n(
			'%d problem keeps this from being published',
			'%d problems keep this from being published',
			count,
			'casoware-custom-choices'
		),
		count
	);
