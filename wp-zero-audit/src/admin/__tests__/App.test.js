import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import App from '../App';
import * as api from '../api';
import auditResponse from '../../../../contracts/fixtures/sample-audit-response.json';
import pagespeedOk from '../../../../contracts/fixtures/sample-pagespeed.json';
import pagespeedSkipped from '../../../../contracts/fixtures/sample-pagespeed-skipped.json';

jest.mock( '../api' );

const URL_INPUT = 'https://northwind-bakery.example/';

const deferred = () => {
	const d = {};
	d.promise = new Promise( ( resolve, reject ) => {
		d.resolve = resolve;
		d.reject = reject;
	} );
	return d;
};

async function submit() {
	const user = userEvent.setup();
	render( <App /> );
	await user.type( screen.getByLabelText( 'Site URL' ), URL_INPUT );
	await user.click(
		screen.getByLabelText(
			'I own this site or have permission to audit it'
		)
	);
	await user.click( screen.getByRole( 'button', { name: 'Run audit' } ) );
}

// The Notice component also speaks its text into a live region, so query the notice itself.
const notice = () => document.querySelector( '.components-notice' );

const restError = ( status, code, message ) => ( {
	code,
	message,
	data: { status },
} );

describe( 'App', () => {
	beforeEach( () => {
		jest.resetAllMocks();
	} );

	it( 'runs /audit, shows the report with PageSpeed loading, then merges /audit/pagespeed', async () => {
		const audit = deferred();
		const pagespeed = deferred();
		api.runAudit.mockReturnValue( audit.promise );
		api.runPagespeed.mockReturnValue( pagespeed.promise );

		await submit();

		// Request in flight: button disabled, nothing else called yet.
		expect( api.runAudit ).toHaveBeenCalledWith( {
			url: URL_INPUT,
			consent: true,
		} );
		expect( api.runPagespeed ).not.toHaveBeenCalled();
		expect(
			screen.getByRole( 'button', { name: 'Run audit' } )
		).toBeDisabled();

		audit.resolve( auditResponse );

		// Report appears at once, PageSpeed block is loading.
		expect( await screen.findByTestId( 'summary' ) ).toBeInTheDocument();
		expect( screen.getByRole( 'status' ) ).toHaveTextContent( 'Loading' );
		await waitFor( () =>
			expect( api.runPagespeed ).toHaveBeenCalledWith( {
				url: URL_INPUT,
				consent: true,
			} )
		);
		expect( api.runAudit.mock.invocationCallOrder[ 0 ] ).toBeLessThan(
			api.runPagespeed.mock.invocationCallOrder[ 0 ]
		);
		// Still busy while PageSpeed runs.
		expect(
			screen.getByRole( 'button', { name: 'Run audit' } )
		).toBeDisabled();

		pagespeed.resolve( pagespeedOk );

		const metrics = await screen.findByTestId( 'pagespeed-metrics' );
		expect( within( metrics ).getByText( '58' ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'status' ) ).not.toBeInTheDocument();
		expect( screen.getByText( /18 checks/ ) ).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Run audit' } )
		).toBeEnabled();
	} );

	it( 'shows a skipped PageSpeed result from the API', async () => {
		api.runAudit.mockResolvedValue( auditResponse );
		api.runPagespeed.mockResolvedValue( pagespeedSkipped );
		await submit();
		expect( await screen.findByText( /answered 429/ ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'status' ) ).not.toBeInTheDocument();
	} );

	it( 'turns a /audit/pagespeed HTTP error into a skipped check', async () => {
		api.runAudit.mockResolvedValue( auditResponse );
		api.runPagespeed.mockRejectedValue(
			restError( 500, 'internal_error', 'Upstream exploded' )
		);
		await submit();

		expect(
			await screen.findByText( /Upstream exploded/ )
		).toBeInTheDocument();
		expect( screen.queryByRole( 'status' ) ).not.toBeInTheDocument();
		const perf = screen.getByRole( 'group', { name: 'Performance' } );
		expect(
			within( perf ).getAllByTestId( 'status-badge' ).at( -1 )
		).toHaveTextContent( 'Skipped' );
		// The main report is kept and counted: 17 + skipped PageSpeed.
		expect( screen.getByText( /18 checks/ ) ).toBeInTheDocument();
		expect( notice() ).toBeNull();
	} );

	it.each( [
		[
			400,
			'wpzero_invalid_url',
			'The URL is not valid.',
			'The URL is not valid.',
		],
		[
			401,
			'rest_forbidden',
			'Sorry, you are not allowed.',
			/session has expired|log in/i,
		],
		[
			403,
			'rest_cookie_invalid_nonce',
			'Cookie check failed',
			/permission|reload/i,
		],
	] )(
		'shows a Notice for HTTP %i and re-enables the form',
		async ( status, code, message, expected ) => {
			api.runAudit.mockRejectedValue(
				restError( status, code, message )
			);
			await submit();

			await waitFor( () =>
				expect( notice() ).toHaveTextContent( expected )
			);
			expect( screen.queryByTestId( 'summary' ) ).not.toBeInTheDocument();
			expect( api.runPagespeed ).not.toHaveBeenCalled();
			expect(
				screen.getByRole( 'button', { name: 'Run audit' } )
			).toBeEnabled();
		}
	);

	it( 'shows a generic Notice for network failures', async () => {
		api.runAudit.mockRejectedValue( {
			code: 'fetch_error',
			message: 'You are probably offline.',
		} );
		await submit();
		await waitFor( () =>
			expect( notice() ).toHaveTextContent( 'You are probably offline.' )
		);
	} );
} );
