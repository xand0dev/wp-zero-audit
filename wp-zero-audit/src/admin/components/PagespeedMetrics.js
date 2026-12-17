import { __ } from '@wordpress/i18n';

/**
 * Evidence item labels the server uses for the numbers shown in the metrics block
 * (see contracts/fixtures/sample-pagespeed.json). Not translated: they are matched against server text.
 */
export const METRIC_ITEM_LABELS = [
	'Performance score',
	'Largest Contentful Paint',
	'Cumulative Layout Shift',
	'Total Blocking Time',
	'Page weight',
];

const seconds = ( ms ) => `${ ( ms / 1000 ).toFixed( 1 ) } s`;
const megabytes = ( bytes ) => `${ ( bytes / 1048576 ).toFixed( 1 ) } MB`;

/**
 * Core PageSpeed numbers (contracts: $defs.pagespeed_metrics).
 *
 * @param {Object} props         Component props.
 * @param {Object} props.metrics Metrics from `performance.pagespeed_mobile`.
 */
export default function PagespeedMetrics( { metrics } ) {
	const rows = [
		[
			__( 'Performance score', 'wp-zero-audit' ),
			metrics.performance_score,
		],
		[
			__( 'Largest Contentful Paint', 'wp-zero-audit' ),
			seconds( metrics.lcp_ms ),
		],
		[ __( 'Cumulative Layout Shift', 'wp-zero-audit' ), metrics.cls ],
		[
			__( 'Total Blocking Time', 'wp-zero-audit' ),
			`${ metrics.tbt_ms } ms`,
		],
		[
			__( 'Page weight', 'wp-zero-audit' ),
			megabytes( metrics.page_weight_bytes ),
		],
	];
	return (
		<dl
			data-testid="pagespeed-metrics"
			style={ { display: 'flex', flexWrap: 'wrap', gap: 24 } }
		>
			{ rows.map( ( [ label, value ] ) => (
				<div key={ label }>
					<dt style={ { fontSize: 12 } }>{ label }</dt>
					<dd style={ { margin: 0, fontSize: 20, fontWeight: 600 } }>
						{ String( value ) }
					</dd>
				</div>
			) ) }
		</dl>
	);
}
