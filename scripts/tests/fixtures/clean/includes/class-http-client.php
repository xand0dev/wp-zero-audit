<?php
// Fixture: the only place where raw transports are tolerated; GET only.
$response = wp_remote_get( $url, array( 'redirection' => 0 ) );
$handle   = curl_init();
