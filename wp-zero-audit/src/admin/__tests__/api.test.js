import apiFetch from '@wordpress/api-fetch';
import { runAudit, runPagespeed } from '../api';

jest.mock( '@wordpress/api-fetch' );

describe( 'api', () => {
	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( { ok: true } );
		window.wpZeroAudit = { restNamespace: 'wpzero/v1' };
	} );

	it( 'runAudit POSTs url and consent to /audit', async () => {
		await expect(
			runAudit( { url: 'https://a.example', consent: true } )
		).resolves.toEqual( { ok: true } );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wpzero/v1/audit',
			method: 'POST',
			data: { url: 'https://a.example', consent: true },
		} );
	} );

	it( 'runPagespeed POSTs to /audit/pagespeed', async () => {
		await runPagespeed( { url: 'https://a.example', consent: true } );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wpzero/v1/audit/pagespeed',
			method: 'POST',
			data: { url: 'https://a.example', consent: true },
		} );
	} );

	it.each( [
		[ 'runAudit', runAudit ],
		[ 'runPagespeed', runPagespeed ],
	] )( '%s refuses to call the server without consent', async ( _, run ) => {
		await expect(
			run( { url: 'https://a.example', consent: false } )
		).rejects.toThrow();
		await expect( run( { url: 'https://a.example' } ) ).rejects.toThrow();
		expect( apiFetch ).not.toHaveBeenCalled();
	} );
} );
