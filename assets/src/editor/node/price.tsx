import { __ } from '@wordpress/i18n';
import { basisLabels, priceLabels } from '../labels';
import { flagAt, numberAt, textAt, withMembers } from '../model/json';
import {
	canExceedSale,
	type PriceMode,
	usesAmount,
	usesBasis,
	usesPercent,
	withPriceMode,
} from '../model/nodes';
import {
	CheckField,
	MoneyField,
	PercentField,
	SelectField,
} from '../parts/fields';
import { type PartProps, setters } from '../parts/part';

/**
 * A price rule.
 *
 * @param props
 * @param props.allowsAnswer Whether the shopper can enter the amount.
 * @param props.isAccessory  Whether it is for products that shoppers can choose.
 */
export function PriceFields( {
	allowsAnswer = false,
	isAccessory = false,
	...part
}: PartProps & { allowsAnswer?: boolean; isAccessory?: boolean } ) {
	const { value, onChange, path } = part;
	const mode = textAt( value, 'mode' );
	const { typed, chosen } = setters( part );
	const { answer, ...labels } = priceLabels();

	return (
		<div className="cwchoice-row">
			<SelectField
				label={ __( 'Price', 'casoware-custom-choices' ) }
				path={ `${ path }/mode` }
				value={ mode }
				options={
					allowsAnswer || mode === 'answer'
						? { ...labels, answer }
						: labels
				}
				onChange={ ( next ) =>
					onChange(
						withPriceMode( value, next as PriceMode, isAccessory )
					)
				}
			/>
			{ usesAmount( mode ) && (
				<MoneyField
					label={ __( 'Amount', 'casoware-custom-choices' ) }
					path={ `${ path }/amount` }
					value={ numberAt( value, 'amount' ) }
					onChange={ typed( 'amount' ) }
				/>
			) }
			{ usesPercent( mode ) && (
				<PercentField
					label={ __( 'Percent', 'casoware-custom-choices' ) }
					path={ `${ path }/bps` }
					value={ numberAt( value, 'bps' ) }
					onChange={ typed( 'bps' ) }
				/>
			) }
			{ usesBasis( mode ) && (
				<SelectField
					label={ __( 'Of the', 'casoware-custom-choices' ) }
					path={ `${ path }/basis` }
					value={ textAt( value, 'basis' ) || 'active' }
					options={ basisLabels() }
					onChange={ chosen( 'basis' ) }
				/>
			) }
			{ canExceedSale( mode ) && (
				<CheckField
					label={ __(
						'Never above its current price',
						'casoware-custom-choices'
					) }
					path={ `${ path }/saleCap` }
					value={ flagAt( value, 'saleCap' ) }
					onChange={ ( next ) =>
						onChange(
							withMembers( value, {
								saleCap: next ? true : undefined,
							} )
						)
					}
				/>
			) }
		</div>
	);
}
