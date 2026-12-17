import { summarise, mergePagespeed, skippedPagespeed } from '../report';
import auditResponse from '../../../../contracts/fixtures/sample-audit-response.json';
import pagespeedSkipped from '../../../../contracts/fixtures/sample-pagespeed-skipped.json';
import pagespeedOk from '../../../../contracts/fixtures/sample-pagespeed.json';
import sampleResult from '../../../../contracts/fixtures/sample-result.json';

describe( 'summarise', () => {
	it( 'counts statuses and total', () => {
		expect(
			summarise( [
				{ status: 'pass' },
				{ status: 'warn' },
				{ status: 'fail' },
				{ status: 'fail' },
				{ status: 'skipped' },
			] )
		).toEqual( { total: 5, pass: 1, warn: 1, fail: 2, skipped: 1 } );
	} );

	it( 'matches the summary of the audit fixture', () => {
		expect( summarise( auditResponse.checks ) ).toEqual(
			auditResponse.summary
		);
	} );
} );

describe( 'mergePagespeed', () => {
	it( 'turns audit response + skipped pagespeed into sample-result', () => {
		expect( mergePagespeed( auditResponse, pagespeedSkipped ) ).toEqual(
			sampleResult
		);
	} );

	it( 'adds a successful pagespeed check with metrics and recounts', () => {
		const merged = mergePagespeed( auditResponse, pagespeedOk );
		expect( merged.pending_checks ).toEqual( [] );
		expect( merged.checks ).toHaveLength( 18 );
		expect( merged.summary ).toEqual( {
			total: 18,
			pass: 7,
			warn: 7,
			fail: 4,
			skipped: 0,
		} );
		expect( merged.checks[ 17 ].metrics.performance_score ).toBe( 58 );
	} );

	it( 'does not mutate its inputs', () => {
		const before = JSON.stringify( auditResponse );
		mergePagespeed( auditResponse, pagespeedOk );
		expect( JSON.stringify( auditResponse ) ).toBe( before );
	} );
} );

describe( 'skippedPagespeed', () => {
	it( 'keeps evidence.summary within the schema limit of 500 characters', () => {
		const result = skippedPagespeed( 'x'.repeat( 5000 ) );
		expect(
			result.checks[ 0 ].evidence.summary.length
		).toBeLessThanOrEqual( 500 );
	} );

	it( 'builds a schema-shaped skipped check carrying the reason', () => {
		const result = skippedPagespeed( 'Boom' );
		expect( result.checks ).toHaveLength( 1 );
		expect( result.checks[ 0 ] ).toMatchObject( {
			id: 'performance.pagespeed_mobile',
			category: 'performance',
			status: 'skipped',
			severity: 'medium',
			recommendation: null,
			metrics: null,
		} );
		expect( result.checks[ 0 ].evidence.summary ).toContain( 'Boom' );
		expect( mergePagespeed( auditResponse, result ).summary.skipped ).toBe(
			1
		);
	} );
} );
