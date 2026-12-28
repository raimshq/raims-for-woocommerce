( function ( wp, wc ) {
	'use strict';

	const { createElement, useEffect, useState } = wp.element;
	const { useDispatch, useSelect } = wp.data;
	const { __, sprintf } = wp.i18n;
	const { validationStore } = wc.wcBlocksData;

	function CheckoutField( { id, label, value, onChange, valid, message, maxLength } ) {
		const { clearValidationError, setValidationErrors } = useDispatch( validationStore );
		const error = useSelect( ( select ) => select( validationStore ).getValidationError( id ), [ id ] );
		const showError = !! error && ! error.hidden;
		const errorId = id + '-error';

		useEffect( () => {
			if ( valid ) {
				clearValidationError( id );
				return;
			}
			setValidationErrors( { [ id ]: { message, hidden: true } } );
			return () => clearValidationError( id );
		}, [ clearValidationError, id, message, setValidationErrors, valid ] );

		return createElement( 'div', { className: 'wc-block-components-text-input' + ( value ? ' is-active' : '' ) + ( showError ? ' has-error' : '' ) },
			createElement( 'input', {
				id, type: 'text', autoComplete: 'off', maxLength, value,
				'aria-required': true,
				'aria-invalid': showError,
				'aria-describedby': showError ? errorId : undefined,
				onChange: ( event ) => onChange( event.target.value ),
			} ),
			createElement( 'label', { htmlFor: id }, label ),
			showError ? createElement( 'div', { className: 'wc-block-components-validation-error', role: 'alert' },
				createElement( 'p', { id: errorId }, error.message )
			) : null
		);
	}

	function PaymentFields( { billing, eventRegistration, emitResponse, settings, boleto } ) {
		const [ taxId, setTaxId ] = useState( '' );
		const [ manualNumber, setManualNumber ] = useState( null );
		const { onPaymentSetup } = eventRegistration;
		const { SUCCESS } = emitResponse.responseTypes;
		const documentNumber = taxId.replace( /[.\/\s-]/g, '' ).toUpperCase();
		const street = billing?.billingAddress?.address_1?.trim() ?? '';
		const suffix = boleto && settings.boleto_number_suffix_pattern
			? street.match( new RegExp( settings.boleto_number_suffix_pattern + '$', 'iu' ) )
			: null;
		const numberInStreet = suffix && suffix[1].length <= settings.boleto_number_max_length ? suffix[1] : '';
		const addressNumber = manualNumber?.street === street ? manualNumber.value : '';
		const boletoNumber = numberInStreet || addressNumber.trim();
		const prefix = boleto ? 'raims-boleto' : 'raims-pix';

		useEffect( () => onPaymentSetup( () => ( {
			type: SUCCESS,
			meta: {
				paymentMethodData: boleto
					? { raims_boleto_tax_id: documentNumber, raims_boleto_number: boletoNumber }
					: { raims_tax_id: documentNumber },
			},
		} ) ), [ boleto, boletoNumber, documentNumber, onPaymentSetup, SUCCESS ] );

		return createElement( 'div', null,
			createElement( 'p', null, settings.description ),
			settings.sandbox ? createElement( 'p', null, __( 'Modo de teste. Nenhum valor será movimentado.', 'raims-for-woocommerce' ) ) : null,
			createElement( CheckoutField, {
				id: prefix + '-tax-id', value: taxId, onChange: setTaxId, maxLength: 24,
				label: __( 'CPF ou CNPJ', 'raims-for-woocommerce' ),
				valid: /^(?:\d{11}|[A-Z0-9]{12}\d{2})$/.test( documentNumber ),
				message: __( 'Informe o CPF ou CNPJ de quem vai pagar.', 'raims-for-woocommerce' ),
			} ),
			boleto && ! numberInStreet ? createElement( CheckoutField, {
				id: prefix + '-number', value: addressNumber, onChange: ( value ) => setManualNumber( { street, value } ), maxLength: settings.boleto_number_max_length,
				label: __( 'Número do endereço de cobrança', 'raims-for-woocommerce' ),
				valid: boletoNumber.length > 0 && boletoNumber.length <= settings.boleto_number_max_length,
				/* translators: %d: maximum number of characters in the billing street number. */
				message: sprintf( __( 'Informe um número de endereço com até %d caracteres.', 'raims-for-woocommerce' ), settings.boleto_number_max_length ),
			} ) : null
		);
	}

	for ( const name of [ 'raims_pix', 'raims_boleto' ] ) {
		const settings = wc.wcSettings.getSetting( name + '_data', null );
		if ( ! settings || ! settings.available ) {
			continue;
		}
		wc.wcBlocksRegistry.registerPaymentMethod( {
			name,
			label: createElement( 'span', null, settings.title ),
			content: createElement( PaymentFields, { settings, boleto: name === 'raims_boleto' } ),
			edit: createElement( 'p', null, settings.description ),
			canMakePayment: () => true,
			ariaLabel: settings.title,
			supports: { features: settings.supports || [ 'products' ] },
		} );
	}
} )( window.wp, window.wc );
