import { useState } from '@wordpress/element';
import { Notice } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import AuditForm from './components/AuditForm.js';
import Report from './components/Report.js';
import { runAudit, runPagespeed } from './api.js';
import { mergePagespeed, skippedPagespeed } from './report.js';
import { describeError } from './errors.js';

/**
 * Form → POST /audit → report (PageSpeed loading) → POST /audit/pagespeed → merge (ADR 0002).
 */
export default function App() {
	const [ isBusy, setIsBusy ] = useState( false );
	const [ report, setReport ] = useState( null );
	const [ error, setError ] = useState( null );

	const handleSubmit = async ( request ) => {
		setIsBusy( true );
		setError( null );
		setReport( null );

		let audit;
		try {
			audit = await runAudit( request );
		} catch ( e ) {
			setError( describeError( e ) );
			setIsBusy( false );
			return;
		}
		setReport( audit );

		// Same url as typed (not final_url), so the server validates it again.
		let pagespeed;
		try {
			pagespeed = await runPagespeed( request );
		} catch ( e ) {
			pagespeed = skippedPagespeed( describeError( e ) );
		}
		setReport( mergePagespeed( audit, pagespeed ) );
		setIsBusy( false );
	};

	return (
		<div style={ { maxWidth: 900, marginTop: 16 } }>
			<AuditForm onSubmit={ handleSubmit } isBusy={ isBusy } />
			{ error && (
				<Notice
					status="error"
					isDismissible
					onRemove={ () => setError( null ) }
				>
					{ error }
				</Notice>
			) }
			{ report && (
				<div style={ { marginTop: 24 } }>
					<h2>{ __( 'Audit report', 'wp-zero-audit' ) }</h2>
					<Report report={ report } />
				</div>
			) }
		</div>
	);
}
