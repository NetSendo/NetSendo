<?php

return [
    'woocommerce' => [
        'connection_failed' => 'Failed to connect to WooCommerce',
        'default_set' => 'Default store has been set',
        'disconnected' => 'WooCommerce disconnected',
        'reconnected' => 'Store has been reconnected',
        'store_added' => 'Store has been added',
        'store_deleted' => 'Store has been deleted',
        'store_not_found' => 'Store not found',
        'store_updated' => 'Store has been updated',
        'store_url_exists' => 'A store with this URL is already connected',

        // Why a shop could not be read: the connection test and the product picker
        'errors' => [
            'missing_credentials' => 'The API key or the secret of this shop is missing or can no longer be read. Enter both again in the settings of the shop.',
            'unreachable' => 'The shop could not be reached. Check the shop address and whether the shop is online.',
            'timeout' => 'The shop did not answer in time. Try again in a moment.',
            'redirected' => 'The shop address redirects to :target. The API key was not sent there. If that is the address of your shop, enter it as the shop address.',
            'not_found' => 'No WooCommerce REST API answers at this address. Check the shop address and, in WordPress, that permalinks are not set to “Plain”.',
            'not_authenticated' => 'The shop did not recognise the API key and treated the request as anonymous, so it refused to list products. Check in WooCommerce → Settings → Advanced → REST API that the key still exists, then enter the key and the secret again. If the key is right, the server of the shop does not pass the Authorization header on to WooCommerce, or the shop does not see the connection as HTTPS.',
            'key_rejected' => 'The shop rejected the API key: the secret does not belong to this key, or the key has no Read permission. Create a key with Read permission in WooCommerce and enter both values again.',
            'no_permission' => 'The shop recognised the API key, but the WordPress user it belongs to may not read products. Create the key for an Administrator or a Shop manager.',
            'blocked' => 'The server of the shop refused the request before it reached WooCommerce. A firewall, a security plugin or password protection of the site is blocking the REST API.',
            'shop_error' => 'The shop answered with an error. Try again later.',
            'invalid_response' => 'The shop answered, but not with WooCommerce data. Check the shop address and whether the shop shows a maintenance page or another plugin adds text to REST API answers.',
        ],
    ],

    // Sidebar update notice and Updates page: GitHub could not be asked
    'updates_check_failed' => 'Could not check GitHub for updates.',
];
