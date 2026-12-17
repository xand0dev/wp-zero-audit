<?php
// Fixture: even Http_Client may only use wp_remote_get (B1).
$response = wp_remote_request( $url, array( 'method' => 'GET' ) );
