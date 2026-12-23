<?php

/*
 * The apps reach the API on their own origin (Cloudflare proxy, functions/_proxy.ts),
 * and the staff mobile app is native, so neither needs CORS. Cross-origin access is
 * only for what other sites embed or call: the public booking and enquiry endpoints,
 * and the marketing site's "is sign-up open?" check (website site.js). Never with
 * credentials, so no cookie-authenticated route is readable from another origin.
 */
return [

    'paths' => ['api/public/*', 'api/auth/signup', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['GET', 'POST'],

    'allowed_origins' => ['*'],

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];
