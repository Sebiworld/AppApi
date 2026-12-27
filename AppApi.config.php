<?php

$config = [
	'endpoint' => [
		'type' => 'text',
		'label' => 'API Endpoint',
		'description' => 'Endpoint under which your API should be available',
		'pattern' => '[a-z0-9-/]+',
		'minlength' => 1,
		'required' => true,
		'value' => 'api',
		'notes' => "('a-z', 0-9, '-' and '/' allowed, Default: 'api')\nFor subdirectories use e.g. subdir/api (no leading slash)"
	],
	'routes_path' => [
		'type' => 'text',
		'label' => 'Path to Routes.php',
		'value' => 'site/api/Routes.php',
		'notes' => 'default: site/api/Routes.php',
		'description' => 'Location of the Routes.php file, where AppApi will find the $routes definition array. Base of path: ProcessWire-Root (Location of index.php)'
	],
	'access_logging' => [
		'type' => 'checkbox',
		'label' => 'Activate Access-Logging',
		'notes' => 'Will write access-data in "appapi-access.txt" log'
	],
	'deactivate_url_hook' => [
		'type' => 'checkbox',
		'label' => 'Deactivate URL Hook',
		'notes' => 'Will deactivate route-handling by ProcessWire URL hook and fallback to ProcessPageView::pageNotFound hook.'
	],
	'urls_relative_to_root' => [
		'type' => 'checkbox',
		'label' => 'Use URLs relative to ProcessWire root',
		'notes' => 'If activated, all URLs returned by the api endpoints will be relative to the ProcessWire root URL. Can be useful if ProcessWire is installed in a sub-directory.'
	],
	'disable_automatic_access_control_headers' => [
		'type' => 'checkbox',
		'label' => 'Disable the automatic setting of Access-Control-Allow-Origin headers',
		'notes' => 'If activated, AppApi will not add any access-control-headers by itself. You need to take care of that on your own to prevent CORS issues.'
	],
	'allowed_origins' => [
		'type' => 'textarea',
		'label' => 'Allowed origins (CORS)',
		'description' => 'Origins that may access the API from a browser, one per line (scheme, host and optional port, e.g. https://www.example.com or http://localhost:3000). A "*" in the host matches one or more characters except a dot, e.g. https://preview-*.example.com.',
		'notes' => "Leave empty to allow every origin (previous behavior: the request's Origin is mirrored). If set, the Access-Control-* headers are only sent for matching origins, and a \"Vary: Origin\" header is added. Has no effect if the automatic access-control-headers are disabled.",
		'rows' => 4
	],
	'disable_authorization_query_parameter' => [
		'type' => 'checkbox',
		'label' => 'Disable the "authorization" query parameter',
		'notes' => 'If activated, access tokens are only accepted in the Authorization header, not as "?authorization=..." URL parameter. Tokens in URLs can end up in server logs, browser history and referrer headers.'
	],
	'reject_query_credentials' => [
		'type' => 'checkbox',
		'label' => 'Reject login credentials in the URL',
		'description' => 'If activated, a login (POST to the auth endpoint) only accepts username, email and password from the request body or the Basic Authorization header, not as URL query parameters.',
		'notes' => 'Credentials in URLs can end up in server logs, browser history and referrer headers. Off by default, so existing clients that send them in the URL keep working.'
	],
	'throttle_error' => [
		'type' => 'checkbox',
		'label' => 'Answer throttled logins with "429 Too Many Requests"',
		'description' => 'If activated, a login that the login throttle (SessionLoginThrottle) blocks is answered with status 429 and errorcode "too_many_requests", so that clients can tell the user to wait.',
		'notes' => 'Off by default: a blocked login is answered like a failed login (status 401, errorcode "login_not_successful"). Unknown accounts are throttled the same way, so the answer does not reveal whether an account exists.'
	],
	'refresh_token_grace_period' => [
		'type' => 'integer',
		'label' => 'Grace period for replaced refresh tokens (seconds)',
		'description' => 'Double JWT: every renewal of the access token replaces the refresh token. If the answer gets lost or the client retries the request, the replaced refresh token is sent again and would be rejected, which ends the session. Within this grace period, the directly replaced refresh token is still accepted once more and answered with a new access token and the current refresh token. Nothing is renewed by such a retry, so the grace period cannot be extended.',
		'notes' => '0 = off (default, previous behavior). Security trade-off: within the grace period, an intercepted replaced refresh token can be exchanged for the current refresh token, which takes over the session until logout or revocation. Keep the value as small as possible (a few seconds up to a minute). Logout, Auth::revokeAllTokens() and deactivated accounts end the grace period at once.',
		'min' => 0,
		'value' => 0
	],
];
