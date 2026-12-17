import { Card, CardBody } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import PagespeedMetrics, { METRIC_ITEM_LABELS } from './PagespeedMetrics.js';

// Colour depends on status only; severity is a neutral text label.
const STATUS = {
	pass: { label: __( 'Pass', 'wp-zero-audit' ), bg: '#00a32a', fg: '#fff' },
	warn: {
		label: __( 'Warning', 'wp-zero-audit' ),
		bg: '#dba617',
		fg: '#1d2327',
	},
	fail: { label: __( 'Fail', 'wp-zero-audit' ), bg: '#d63638', fg: '#fff' },
	skipped: {
		label: __( 'Skipped', 'wp-zero-audit' ),
		bg: '#757575',
		fg: '#fff',
	},
};

export const statusStyle = ( status ) => STATUS[ status ] || STATUS.skipped;

/**
 * One check from the report. All values come from a third-party site, so they are rendered as text only.
 *
 * @param {Object} props       Component props.
 * @param {Object} props.check Check object (contracts: $defs.check).
 */
export default function CheckItem( { check } ) {
	const { label, bg, fg } = statusStyle( check.status );
	const { evidence } = check;
	const hasMetrics = Boolean( check.metrics );
	// With metrics, hide only the items that repeat them; other evidence still shows.
	const items = ( evidence.items || [] ).filter(
		( item ) => ! hasMetrics || ! METRIC_ITEM_LABELS.includes( item.label )
	);

	return (
		<Card size="small" style={ { marginBottom: 8 } }>
			<CardBody>
				<div
					style={ { display: 'flex', gap: 8, alignItems: 'center' } }
				>
					<span
						data-testid="status-badge"
						data-status={ check.status }
						style={ {
							backgroundColor: bg,
							color: fg,
							padding: '2px 8px',
							borderRadius: 2,
							fontWeight: 600,
						} }
					>
						{ label }
					</span>
					<strong>{ check.title }</strong>
					<span
						data-testid="severity-label"
						style={ { marginLeft: 'auto', fontSize: 12 } }
					>
						{ __( 'Severity:', 'wp-zero-audit' ) }{ ' ' }
						{ check.severity }
					</span>
				</div>
				<p>{ evidence.summary }</p>
				{ hasMetrics && <PagespeedMetrics metrics={ check.metrics } /> }
				{ items.length > 0 && (
					<dl>
						{ items.map( ( item, i ) => (
							<div key={ i }>
								<dt style={ { fontWeight: 600 } }>
									{ item.label }
								</dt>
								<dd
									style={ {
										margin: 0,
										overflowWrap: 'anywhere',
									} }
								>
									{ item.value }
								</dd>
							</div>
						) ) }
					</dl>
				) }
				{ evidence.sources?.length > 0 && (
					<ul style={ { fontSize: 12, overflowWrap: 'anywhere' } }>
						{ evidence.sources.map( ( source, i ) => (
							<li key={ i }>{ source }</li>
						) ) }
					</ul>
				) }
				{ check.recommendation && (
					<p>
						<strong>
							{ __( 'Recommendation', 'wp-zero-audit' ) }
						</strong>
						<br />
						{ check.recommendation }
					</p>
				) }
			</CardBody>
		</Card>
	);
}
