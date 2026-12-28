<?php

return [
    'woocommerce' => [
        'connection_failed' => 'Verbindung zu WooCommerce fehlgeschlagen',
        'default_set' => 'Standard-Shop wurde festgelegt',
        'disconnected' => 'WooCommerce getrennt',
        'reconnected' => 'Shop wurde erneut verbunden',
        'store_added' => 'Shop wurde hinzugefügt',
        'store_deleted' => 'Shop wurde gelöscht',
        'store_not_found' => 'Shop nicht gefunden',
        'store_updated' => 'Shop wurde aktualisiert',
        'store_url_exists' => 'Ein Shop mit dieser URL ist bereits verbunden',

        // Why a shop could not be read: the connection test and the product picker
        'errors' => [
            'missing_credentials' => 'Der API-Schlüssel oder das Secret dieses Shops fehlt oder lässt sich nicht mehr lesen. Gib beide in den Einstellungen des Shops erneut ein.',
            'unreachable' => 'Der Shop war nicht erreichbar. Prüfe die Shop-Adresse und ob der Shop online ist.',
            'timeout' => 'Der Shop hat nicht rechtzeitig geantwortet. Versuche es gleich noch einmal.',
            'redirected' => 'Die Shop-Adresse leitet auf :target weiter. Der API-Schlüssel wurde dorthin nicht gesendet. Wenn das die Adresse deines Shops ist, trage sie als Shop-Adresse ein.',
            'not_found' => 'Unter dieser Adresse antwortet keine WooCommerce REST API. Prüfe die Shop-Adresse und in WordPress, dass die Permalinks nicht auf „Einfach“ stehen.',
            'not_authenticated' => 'Der Shop hat den API-Schlüssel nicht erkannt und die Anfrage als anonym behandelt, deshalb hat er die Produktliste verweigert. Prüfe unter WooCommerce → Einstellungen → Erweitert → REST-API, ob der Schlüssel noch existiert, und gib Schlüssel und Secret erneut ein. Ist der Schlüssel richtig, reicht der Server des Shops den Authorization-Header nicht an WooCommerce weiter oder der Shop erkennt die Verbindung nicht als HTTPS.',
            'key_rejected' => 'Der Shop hat den API-Schlüssel abgelehnt: Das Secret gehört nicht zu diesem Schlüssel oder der Schlüssel hat keine Leseberechtigung. Erstelle in WooCommerce einen Schlüssel mit der Berechtigung „Lesen“ und gib beide Werte erneut ein.',
            'no_permission' => 'Der Shop hat den API-Schlüssel erkannt, aber der WordPress-Benutzer, dem er gehört, darf keine Produkte lesen. Erstelle den Schlüssel für einen Administrator oder Shop-Manager.',
            'blocked' => 'Der Server des Shops hat die Anfrage abgelehnt, bevor sie WooCommerce erreicht hat. Eine Firewall, ein Sicherheits-Plugin oder ein Passwortschutz der Website blockiert die REST API.',
            'shop_error' => 'Der Shop hat mit einem Fehler geantwortet. Versuche es später noch einmal.',
            'invalid_response' => 'Der Shop hat geantwortet, aber nicht mit WooCommerce-Daten. Prüfe die Shop-Adresse und ob der Shop eine Wartungsseite zeigt oder ein anderes Plugin Text in die Antworten der REST API schreibt.',
        ],
    ],

    // Sidebar update notice and Updates page: GitHub could not be asked
    'updates_check_failed' => 'Updates konnten nicht bei GitHub geprüft werden.',
];
