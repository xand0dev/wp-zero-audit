<?php
// Fixture: open REST route, upper case and split over lines.
register_rest_route(
	'wpzero/v1',
	'/audit',
	array(
		'methods'             => 'POST',
		'PERMISSION_CALLBACK' =>
			'__RETURN_TRUE',
	)
);
