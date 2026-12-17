#!/usr/bin/env node
/**
 * Validates contracts/fixtures/*.json against contracts/*.schema.json (JSON Schema draft 2020-12)
 * and checks invariants that a schema cannot express. Exit code 1 on any failure.
 *
 * Usage: npm run validate:contracts
 */
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import Ajv2020 from 'ajv/dist/2020.js';
import addFormats from 'ajv-formats';

const root = join( dirname( fileURLToPath( import.meta.url ) ), '..' );
const read = ( p ) =>
	JSON.parse( readFileSync( join( root, 'contracts', p ), 'utf8' ) );

const ajv = new Ajv2020( { allErrors: true, strict: true } );
addFormats( ajv );
for ( const name of [ 'audit-result', 'pagespeed-result', 'audit-request' ] ) {
	ajv.addSchema( read( `${ name }.schema.json` ) );
}
const schema = ( name ) =>
	ajv.getSchema( `urn:wpzero:contracts:${ name }:1.0` );

let failures = 0;
const report = ( ok, label, details ) => {
	console.log( `${ ok ? 'ok  ' : 'FAIL' }  ${ label }` );
	if ( ! ok ) {
		failures++;
		if ( details ) {
			console.log( JSON.stringify( details, null, 2 ) );
		}
	}
};

// 1. Fixtures are valid.
const fixtures = {
	'sample-result.json': 'audit-result',
	'sample-audit-response.json': 'audit-result',
	'sample-pagespeed.json': 'pagespeed-result',
	'sample-pagespeed-skipped.json': 'pagespeed-result',
};
const data = {};
console.log( 'Fixtures against schemas' );
for ( const [ file, name ] of Object.entries( fixtures ) ) {
	data[ file ] = read( `fixtures/${ file }` );
	const validate = schema( name );
	report(
		validate( data[ file ] ),
		`${ file } -> ${ name }.schema.json`,
		validate.errors
	);
}

// 2. Invalid documents are rejected.
const full = data[ 'sample-result.json' ];
const byId = ( id ) => full.checks.find( ( c ) => c.id === id );
const withCheck = ( check ) => ( { ...full, checks: [ check ] } );
const negatives = [
	[
		'audit-request',
		'consent is false',
		{ url: 'example.com', consent: false },
	],
	[
		'audit-result',
		'check without severity',
		withCheck( ( ( { severity, ...c } ) => c )( byId( 'headers.hsts' ) ) ),
	],
	[
		'audit-result',
		'fail without recommendation',
		withCheck( { ...byId( 'headers.hsts' ), recommendation: null } ),
	],
	[
		'audit-result',
		'pass with recommendation',
		withCheck( { ...byId( 'https.redirect' ), recommendation: 'x' } ),
	],
	[
		'audit-result',
		'id does not match category',
		withCheck( { ...byId( 'https.redirect' ), category: 'headers' } ),
	],
	[
		'audit-result',
		'unknown status "pending"',
		withCheck( { ...byId( 'https.redirect' ), status: 'pending' } ),
	],
	[
		'audit-result',
		'metrics on a non-PageSpeed check',
		withCheck( { ...byId( 'https.redirect' ), metrics: null } ),
	],
	[
		'audit-result',
		'more than 20 requests to the target',
		{ ...full, requests: { ...full.requests, target: 21 } },
	],
	[
		'pagespeed-result',
		'PageSpeed score above 100',
		( () => {
			const r = structuredClone( data[ 'sample-pagespeed.json' ] );
			r.checks[ 0 ].metrics.performance_score = 101;
			return r;
		} )(),
	],
	[
		'pagespeed-result',
		'PageSpeed response with another check',
		{
			...data[ 'sample-pagespeed.json' ],
			checks: [ byId( 'https.redirect' ) ],
		},
	],
];
console.log( '\nInvalid documents are rejected' );
for ( const [ name, label, doc ] of negatives ) {
	report( ! schema( name )( doc ), label );
}

// 3. Invariants outside the schema.
console.log( '\nInvariants' );
const summarise = ( checks ) => {
	const s = { total: checks.length, pass: 0, warn: 0, fail: 0, skipped: 0 };
	checks.forEach( ( c ) => s[ c.status ]++ );
	return s;
};
for ( const file of [ 'sample-result.json', 'sample-audit-response.json' ] ) {
	const r = data[ file ];
	report(
		JSON.stringify( summarise( r.checks ) ) === JSON.stringify( r.summary ),
		`${ file }: summary matches checks`
	);
	const ids = r.checks.map( ( c ) => c.id );
	report(
		new Set( ids ).size === ids.length,
		`${ file }: check ids are unique`
	);
}

const merged = structuredClone( data[ 'sample-audit-response.json' ] );
const ps = data[ 'sample-pagespeed-skipped.json' ].checks[ 0 ];
merged.checks.push( ps );
merged.pending_checks = merged.pending_checks.filter( ( id ) => id !== ps.id );
merged.summary = summarise( merged.checks );
report(
	JSON.stringify( merged ) === JSON.stringify( full ),
	'merge(sample-audit-response, sample-pagespeed-skipped) equals sample-result'
);

const categories = new Set( full.checks.map( ( c ) => c.category ) );
const statuses = new Set( full.checks.map( ( c ) => c.status ) );
report(
	categories.size === 5,
	`sample-result covers 5 categories (${ [ ...categories ].join( ', ' ) })`
);
report(
	statuses.size === 4,
	`sample-result covers 4 statuses (${ [ ...statuses ].join( ', ' ) })`
);

const masked = byId( 'wordpress.user_enumeration' ).evidence.items.find(
	( i ) => i.label === 'Slugs (masked)'
);
report(
	/^(\*\*\*|[a-z0-9]\*\*\*[a-z0-9])(, (\*\*\*|[a-z0-9]\*\*\*[a-z0-9]))*$/.test(
		masked.value
	),
	`user slugs are masked (${ masked.value })`
);

console.log(
	failures
		? `\n${ failures } check(s) failed`
		: '\nAll contract checks passed'
);
process.exit( failures ? 1 : 0 );
