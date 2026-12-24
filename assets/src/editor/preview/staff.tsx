import type { ReactNode } from 'react';
import { __ } from '@wordpress/i18n';
import { fulfillmentLabels } from '../labels';
import { objectsAt, textAt } from '../model/json';
import { useEditor } from '../parts/context';
import type { Staff } from './use-preview';

function Table( {
	title,
	head,
	rows,
}: {
	title: string;
	head: string[];
	rows: ReactNode[][];
} ) {
	return rows.length > 0 ? (
		<table className="widefat striped cwchoice-table">
			<caption>{ title }</caption>
			<thead>
				<tr>
					{ head.map( ( name ) => (
						<th key={ name } scope="col">
							{ name }
						</th>
					) ) }
				</tr>
			</thead>
			<tbody>
				{ rows.map( ( cells, row ) => (
					<tr key={ row }>
						{ cells.map( ( cell, column ) => (
							<td key={ column }>{ cell }</td>
						) ) }
					</tr>
				) ) }
			</tbody>
		</table>
	) : null;
}

/**
 * What only staff sees: why the result is what it is.
 *
 * @param props
 * @param props.staff
 */
export function StaffDetails( { staff }: { staff: Staff } ) {
	const { document, words } = useEditor();
	const units = __( 'Units', 'casoware-custom-choices' );
	const name = __( 'Product', 'casoware-custom-choices' );
	const amount = __( 'Amount', 'casoware-custom-choices' );
	const stateOf = ( holds: boolean | null ) =>
		holds
			? __( 'applies', 'casoware-custom-choices' )
			: __( 'does not apply', 'casoware-custom-choices' );

	const packages: Record< string, string > = {
		assembly: __( 'Main product', 'casoware-custom-choices' ),
		separate: __( 'Supplied separately', 'casoware-custom-choices' ),
	};

	return (
		<div className="cwchoice-staff">
			<Table
				title={ __( 'Rules', 'casoware-custom-choices' ) }
				head={ [
					__( 'Rule', 'casoware-custom-choices' ),
					__( 'Now', 'casoware-custom-choices' ),
				] }
				rows={ staff.rules.map( ( { rule, reason, holds } ) => {
					const own = objectsAt( document, 'rules' ).find(
						( one ) => textAt( one, 'id' ) === rule
					);
					return [
						own ? words.rule( own ) : reason || rule,
						stateOf( holds ),
					];
				} ) }
			/>
			<Table
				title={ __( 'Price steps', 'casoware-custom-choices' ) }
				head={ [
					name,
					__( 'Step', 'casoware-custom-choices' ),
					__( 'Change', 'casoware-custom-choices' ),
					amount,
				] }
				rows={ staff.prices.flatMap( ( line ) =>
					line.steps.map( ( step, index ) => [
						index === 0 ? `${ line.units } × ${ line.name }` : '',
						step.label,
						step.changeText,
						step.amountText,
					] )
				) }
			/>
			<Table
				title={ __(
					'Discounts on the main product',
					'casoware-custom-choices'
				) }
				head={ [ name, __( 'Now', 'casoware-custom-choices' ) ] }
				rows={ staff.offers.map( ( { path, wins } ) => [
					staff.lines.find( ( line ) => line.path === path )?.name ??
						path,
					wins
						? __( 'applies', 'casoware-custom-choices' )
						: __(
								'gives way to another one',
								'casoware-custom-choices'
							),
				] ) }
			/>
			<Table
				title={ __( 'Parts', 'casoware-custom-choices' ) }
				head={ [
					__( 'SKU', 'casoware-custom-choices' ),
					name,
					units,
					__( 'Supply', 'casoware-custom-choices' ),
				] }
				rows={ staff.lines.map( ( line ) => [
					<code key="sku">{ line.sku }</code>,
					line.name,
					line.units,
					fulfillmentLabels()[ line.fulfillment ?? '' ] ?? '',
				] ) }
			/>
			<Table
				title={ __( 'Stock', 'casoware-custom-choices' ) }
				head={ [
					__( 'Counted at', 'casoware-custom-choices' ),
					__( 'Needed', 'casoware-custom-choices' ),
					__( 'Available', 'casoware-custom-choices' ),
				] }
				rows={ staff.stock.map( ( stock ) => [
					stock.name,
					stock.needed,
					stock.tracked
						? ( stock.available ?? 0 )
						: __( 'not counted', 'casoware-custom-choices' ),
				] ) }
			/>
			<Table
				title={ __( 'Packages', 'casoware-custom-choices' ) }
				head={ [
					__( 'Package', 'casoware-custom-choices' ),
					__( 'Pieces', 'casoware-custom-choices' ),
					__( 'Grams', 'casoware-custom-choices' ),
				] }
				rows={ staff.packages.map( ( one ) => [
					packages[ one.id ] ?? one.id,
					one.containers,
					one.grams,
				] ) }
			/>
		</div>
	);
}
