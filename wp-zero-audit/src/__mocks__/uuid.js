/**
 * Jest cannot load the ESM-only `uuid` that the WordPress components package pulls in (jest.config.cjs does not
 * transform node_modules). Root-level mock for node modules, picked up automatically via `roots`.
 */
const { randomUUID } = require( 'node:crypto' );

module.exports = { v4: randomUUID };
