import { Card, CardBody, Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import CheckItem, { statusStyle } from './CheckItem.js';
import { STATUSES } from '../report.js';

const CATEGORIES = [
	[ 'https', __( 'HTTPS', 'wp-zero-audit' ) ],
	[ 'headers', __( 'Security headers', 'wp-zero-audit' ) ],
	[ 'wordpress', __( 'WordPress', 'wp-zero-audit' ) ],
	[ 'email_dns', __( 'Email DNS', 'wp-zero-audit' ) ],
	[ 'performance', __( 'Performance', 'wp-zero-audit' ) ],
];

const PENDING_TITLES = {
	'performance.pagespeed_mobile': __(
		'PageSpeed Insights (mobile)',
		'wp-zero-audit'
	),
};

const categoryOf = ( id ) => id.split( '.' )[ 0 ];

function PendingItem( { id } ) {
	return (
		<Card size="small" style={ { marginBottom: 8 } }>
			<CardBody>
				<strong>{ PENDING_TITLES[ id ] || id }</strong>
				<div role="status" style={ { display: 'flex', gap: 8 } }>
					<Spinner />
					{ __( 'Loading…', 'wp-zero-audit' ) }
				</div>
			</CardBody>
		</Card>
	);
}

/**
 * Summary and checks grouped by category. Checks in `pending_checks` show a loading state.
 *
 * @param {Object} props        Component props.
 * @param {Object} props.report Report shaped like audit-result.schema.json.
 */
export default function Report( { report } ) {
	const { summary } = report;
	return (
		<div>
			<div data-testid="summary" style={ { marginBottom: 16 } }>
				<div style={ { display: 'flex', gap: 24 } }>
					{ STATUSES.map( ( status ) => {
						const { label, bg, fg } = statusStyle( status );
						return (
							<div key={ status }>
								<span
									data-status={ status }
									style={ {
										backgroundColor: bg,
										color: fg,
										padding: '2px 8px',
										borderRadius: 2,
										fontWeight: 600,
									} }
								>
									{ label }
								</span>{ ' ' }
								<span
									style={ { fontSize: 20, fontWeight: 600 } }
								>
									{ summary[ status ] }
								</span>
							</div>
						);
					} ) }
				</div>
				<p>
					{ sprintf(
						/* translators: %d: number of checks */
						__( '%d checks', 'wp-zero-audit' ),
						summary.total
					) }
				</p>
			</div>
			{ CATEGORIES.map( ( [ category, title ] ) => {
				const checks = report.checks.filter(
					( c ) => c.category === category
				);
				const pending = report.pending_checks.filter(
					( id ) => categoryOf( id ) === category
				);
				if ( ! checks.length && ! pending.length ) {
					return null;
				}
				return (
					<div
						key={ category }
						role="group"
						aria-labelledby={ `wpzero-cat-${ category }` }
					>
						<h3 id={ `wpzero-cat-${ category }` }>{ title }</h3>
						{ checks.map( ( check ) => (
							<CheckItem key={ check.id } check={ check } />
						) ) }
						{ pending.map( ( id ) => (
							<PendingItem key={ id } id={ id } />
						) ) }
					</div>
				);
			} ) }
		</div>
	);
}
