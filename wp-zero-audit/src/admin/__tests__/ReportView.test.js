import { render, screen, within } from '@testing-library/react';
import Report from '../components/Report';
import CheckItem from '../components/CheckItem';
import sampleResult from '../../../../contracts/fixtures/sample-result.json';
import auditResponse from '../../../../contracts/fixtures/sample-audit-response.json';
import pagespeedOk from '../../../../contracts/fixtures/sample-pagespeed.json';
import { mergePagespeed } from '../report';

const byId = ( id ) => sampleResult.checks.find( ( c ) => c.id === id );

describe( 'CheckItem', () => {
	it( 'shows title, status, severity label, evidence and recommendation', () => {
		render( <CheckItem check={ byId( 'https.mixed_content' ) } /> );

		expect(
			screen.getByText( 'No mixed content on the homepage' )
		).toBeInTheDocument();
		expect( screen.getByTestId( 'status-badge' ) ).toHaveTextContent(
			'Warning'
		);
		expect( screen.getByTestId( 'severity-label' ) ).toHaveTextContent(
			'medium'
		);
		expect(
			screen.getByText(
				'2 resources on the HTTPS homepage are loaded over plain http://.'
			)
		).toBeInTheDocument();
		expect( screen.getByText( '<img src>' ) ).toBeInTheDocument();
		expect(
			screen.getByText( /hero-croissants\.jpg/ )
		).toBeInTheDocument();
		expect(
			screen.getByText( 'https://www.northwind-bakery.example/' )
		).toBeInTheDocument();
		expect( screen.getByText( /Change these URLs/ ) ).toBeInTheDocument();
	} );

	it( 'colours by status only, not by severity', () => {
		const { rerender } = render(
			<CheckItem check={ byId( 'headers.hsts' ) } />
		);
		const failColour =
			screen.getByTestId( 'status-badge' ).style.backgroundColor;
		rerender(
			<CheckItem
				check={ { ...byId( 'headers.hsts' ), severity: 'low' } }
			/>
		);
		expect(
			screen.getByTestId( 'status-badge' ).style.backgroundColor
		).toBe( failColour );
		expect(
			screen.getByTestId( 'severity-label' ).style.backgroundColor
		).toBe( '' );
	} );

	it( 'renders untrusted values as text, never as HTML', () => {
		const check = {
			...byId( 'https.mixed_content' ),
			title: '<b id="evil">bold</b>',
		};
		const { container } = render( <CheckItem check={ check } /> );
		expect( container.querySelector( '#evil' ) ).toBeNull();
		expect(
			screen.getByText( '<b id="evil">bold</b>' )
		).toBeInTheDocument();
	} );

	it( 'has no recommendation block for pass', () => {
		render( <CheckItem check={ byId( 'https.redirect' ) } /> );
		expect(
			screen.queryByText( 'Recommendation' )
		).not.toBeInTheDocument();
	} );
} );

describe( 'Report', () => {
	it( 'renders the summary of sample-result', () => {
		render( <Report report={ sampleResult } /> );
		const summary = screen.getByTestId( 'summary' );
		expect( within( summary ).getByText( '7' ) ).toBeInTheDocument();
		expect( within( summary ).getAllByText( '6' ) ).toHaveLength( 1 );
		expect( within( summary ).getByText( '4' ) ).toBeInTheDocument();
		expect( within( summary ).getByText( '1' ) ).toBeInTheDocument();
		expect(
			within( summary ).getByText( /18 checks/ )
		).toBeInTheDocument();
	} );

	it( 'groups all 18 checks under 5 categories', () => {
		render( <Report report={ sampleResult } /> );
		const groups = screen.getAllByRole( 'group' );
		expect( groups ).toHaveLength( 5 );
		expect( screen.getAllByTestId( 'status-badge' ) ).toHaveLength( 18 );
		const wp = screen.getByRole( 'group', { name: 'WordPress' } );
		expect( within( wp ).getAllByTestId( 'status-badge' ) ).toHaveLength(
			4
		);
	} );

	it( 'shows a loading state for pending checks', () => {
		render( <Report report={ auditResponse } /> );
		const perf = screen.getByRole( 'group', { name: 'Performance' } );
		expect(
			within( perf ).getByText( /PageSpeed Insights \(mobile\)/ )
		).toBeInTheDocument();
		expect( within( perf ).getByRole( 'status' ) ).toHaveTextContent(
			'Loading'
		);
	} );

	it( 'shows PageSpeed evidence items that metrics do not cover, once', () => {
		const check = JSON.parse( JSON.stringify( pagespeedOk.checks[ 0 ] ) );
		check.evidence.items.push(
			{ label: 'Strategy', value: 'mobile' },
			{ label: 'Lighthouse version', value: '12.1.0' }
		);
		render( <CheckItem check={ check } /> );

		expect( screen.getByText( 'Strategy' ) ).toBeInTheDocument();
		expect( screen.getByText( 'mobile' ) ).toBeInTheDocument();
		expect( screen.getByText( '12.1.0' ) ).toBeInTheDocument();
		// Items duplicating metrics are not repeated outside the metrics block.
		expect( screen.getAllByText( '4.1 s' ) ).toHaveLength( 1 );
		expect( screen.getAllByText( 'Performance score' ) ).toHaveLength( 1 );
		expect( screen.getAllByText( 'Page weight' ) ).toHaveLength( 1 );
	} );

	it( 'shows PageSpeed metrics after a successful merge', () => {
		render(
			<Report report={ mergePagespeed( auditResponse, pagespeedOk ) } />
		);
		expect( screen.queryByRole( 'status' ) ).not.toBeInTheDocument();
		const metrics = screen.getByTestId( 'pagespeed-metrics' );
		expect( within( metrics ).getByText( '58' ) ).toBeInTheDocument();
		expect( within( metrics ).getByText( '4.1 s' ) ).toBeInTheDocument();
		expect( within( metrics ).getByText( '0.12' ) ).toBeInTheDocument();
		expect( within( metrics ).getByText( '610 ms' ) ).toBeInTheDocument();
		expect( within( metrics ).getByText( '2.7 MB' ) ).toBeInTheDocument();
	} );

	it( 'shows the skipped state with its reason', () => {
		const { container } = render( <Report report={ sampleResult } /> );
		expect(
			container.querySelectorAll(
				'[data-testid="status-badge"][data-status="skipped"]'
			)
		).toHaveLength( 1 );
		expect( screen.getByText( /answered 429/ ) ).toBeInTheDocument();
		expect(
			screen.queryByTestId( 'pagespeed-metrics' )
		).not.toBeInTheDocument();
	} );
} );
