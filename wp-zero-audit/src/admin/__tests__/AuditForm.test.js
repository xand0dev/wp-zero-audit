import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import AuditForm from '../components/AuditForm';

const urlField = () => screen.getByLabelText( 'Site URL' );
const consent = () =>
	screen.getByLabelText( 'I own this site or have permission to audit it' );
const runButton = () => screen.getByRole( 'button', { name: 'Run audit' } );

describe( 'AuditForm', () => {
	it( 'disables Run audit until URL is filled and consent is given', async () => {
		const user = userEvent.setup();
		render( <AuditForm onSubmit={ jest.fn() } isBusy={ false } /> );

		expect( runButton() ).toBeDisabled();

		await user.type( urlField(), 'https://example.com' );
		expect( runButton() ).toBeDisabled();

		await user.click( consent() );
		expect( runButton() ).toBeEnabled();

		await user.clear( urlField() );
		expect( runButton() ).toBeDisabled();
	} );

	it( 'stays disabled with consent only', async () => {
		const user = userEvent.setup();
		render( <AuditForm onSubmit={ jest.fn() } isBusy={ false } /> );
		await user.click( consent() );
		expect( runButton() ).toBeDisabled();
	} );

	it( 'limits the URL to 2048 characters (audit-request schema)', () => {
		render( <AuditForm onSubmit={ jest.fn() } isBusy={ false } /> );
		expect( urlField() ).toHaveAttribute( 'maxlength', '2048' );
	} );

	it( 'notes next to the URL field that only the homepage is audited', () => {
		render( <AuditForm onSubmit={ jest.fn() } isBusy={ false } /> );
		expect( urlField() ).toHaveAccessibleDescription(
			expect.stringContaining( 'Audits the homepage only' )
		);
	} );

	it( 'is disabled while a request is running', () => {
		render( <AuditForm onSubmit={ jest.fn() } isBusy /> );
		expect( runButton() ).toBeDisabled();
	} );

	it( 'submits the trimmed url with consent: true', async () => {
		const user = userEvent.setup();
		const onSubmit = jest.fn();
		render( <AuditForm onSubmit={ onSubmit } isBusy={ false } /> );

		await user.type( urlField(), '  https://example.com  ' );
		await user.click( consent() );
		await user.click( runButton() );

		expect( onSubmit ).toHaveBeenCalledWith( {
			url: 'https://example.com',
			consent: true,
		} );
	} );
} );
