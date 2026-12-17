<?php
// Fixture: allowed calls that must not trip the boundary check.
$schema = file_get_contents( __DIR__ . '/schema.json' );
// A comment about wp_remote_get is fine.
register_rest_route(
	'wpzero/v1',
	'/audit',
	array(
		'methods'             => 'POST',
		'permission_callback' => static fn() => current_user_can( 'manage_options' ),
	)
);
