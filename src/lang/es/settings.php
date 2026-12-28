<?php

return [
    'woocommerce' => [
        'connection_failed' => 'No se pudo conectar con WooCommerce',
        'default_set' => 'La tienda predeterminada ha sido establecida',
        'disconnected' => 'La tienda ha sido desconectada',
        'reconnected' => 'La tienda ha sido reconectada',
        'store_added' => 'La tienda ha sido añadida',
        'store_deleted' => 'La tienda ha sido eliminada',
        'store_not_found' => 'No se encontró la tienda',
        'store_updated' => 'La tienda ha sido actualizada',
        'store_url_exists' => 'Ya hay una tienda conectada con esta URL',

        // Why a shop could not be read: the connection test and the product picker
        'errors' => [
            'missing_credentials' => 'Falta la clave de API o el secreto de esta tienda, o ya no se pueden leer. Vuelve a introducir ambos en los ajustes de la tienda.',
            'unreachable' => 'No se pudo conectar con la tienda. Comprueba la dirección de la tienda y que la tienda esté en línea.',
            'timeout' => 'La tienda no respondió a tiempo. Inténtalo de nuevo en un momento.',
            'redirected' => 'La dirección de la tienda redirige a :target. La clave de API no se envió allí. Si esa es la dirección de tu tienda, introdúcela como dirección de la tienda.',
            'not_found' => 'En esta dirección no responde la REST API de WooCommerce. Comprueba la dirección de la tienda y, en WordPress, que los enlaces permanentes no estén en «Simple».',
            'not_authenticated' => 'La tienda no reconoció la clave de API y trató la petición como anónima, por eso se negó a listar los productos. Comprueba en WooCommerce → Ajustes → Avanzado → API REST que la clave sigue existiendo y vuelve a introducir la clave y el secreto. Si la clave es correcta, el servidor de la tienda no pasa la cabecera Authorization a WooCommerce o la tienda no ve la conexión como HTTPS.',
            'key_rejected' => 'La tienda rechazó la clave de API: el secreto no corresponde a esta clave o la clave no tiene permiso de lectura. Crea en WooCommerce una clave con permiso de «Lectura» y vuelve a introducir ambos valores.',
            'no_permission' => 'La tienda reconoció la clave de API, pero el usuario de WordPress al que pertenece no puede leer productos. Crea la clave para un Administrador o un Gestor de la tienda.',
            'blocked' => 'El servidor de la tienda rechazó la petición antes de que llegara a WooCommerce. Un cortafuegos, un plugin de seguridad o una protección con contraseña del sitio bloquea la REST API.',
            'shop_error' => 'La tienda respondió con un error. Inténtalo de nuevo más tarde.',
            'invalid_response' => 'La tienda respondió, pero no con datos de WooCommerce. Comprueba la dirección de la tienda y si la tienda muestra una página de mantenimiento o si otro plugin añade texto a las respuestas de la REST API.',
        ],
    ],

    // Sidebar update notice and Updates page: GitHub could not be asked
    'updates_check_failed' => 'No se pudo comprobar si hay actualizaciones en GitHub.',
];
