import { useState } from '@wordpress/element';
import { Button, CheckboxControl, TextControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * URL + consent form. "Run audit" is disabled without consent, with an empty URL and while a request runs.
 *
 * @param {Object}                                             props          Component props.
 * @param {(request: {url: string, consent: boolean}) => void} props.onSubmit Called with `{ url, consent: true }`.
 * @param {boolean}                                            props.isBusy   True while an audit request is running.
 */
export default function AuditForm( { onSubmit, isBusy } ) {
	const [ url, setUrl ] = useState( '' );
	const [ consent, setConsent ] = useState( false );
	const trimmed = url.trim();
	const canRun = consent && trimmed !== '' && ! isBusy;

	const handleSubmit = ( event ) => {
		event.preventDefault();
		if ( canRun ) {
			onSubmit( { url: trimmed, consent: true } );
		}
	};

	return (
		<form onSubmit={ handleSubmit }>
			<TextControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ __( 'Site URL', 'wp-zero-audit' ) }
				help={
					<>
						{ __(
							'Public website to audit, for example https://example.com',
							'wp-zero-audit'
						) }
						<br />
						{ __( 'Audits the homepage only', 'wp-zero-audit' ) }
					</>
				}
				type="text"
				inputMode="url"
				maxLength={ 2048 }
				value={ url }
				onChange={ setUrl }
				disabled={ isBusy }
			/>
			<CheckboxControl
				__nextHasNoMarginBottom
				label={ __(
					'I own this site or have permission to audit it',
					'wp-zero-audit'
				) }
				checked={ consent }
				onChange={ setConsent }
				disabled={ isBusy }
			/>
			<Button
				__next40pxDefaultSize
				variant="primary"
				type="submit"
				isBusy={ isBusy }
				disabled={ ! canRun }
				style={ { marginTop: 12 } }
			>
				{ __( 'Run audit', 'wp-zero-audit' ) }
			</Button>
		</form>
	);
}
