<?php

return [
    'woocommerce' => [
        'connection_failed' => 'Nie udało się połączyć z WooCommerce',
        'default_set' => 'Domyślny sklep został ustawiony',
        'disconnected' => 'Sklep został rozłączony',
        'reconnected' => 'Sklep został ponownie połączony',
        'store_added' => 'Sklep został dodany',
        'store_deleted' => 'Sklep został usunięty',
        'store_not_found' => 'Sklep nie został znaleziony',
        'store_updated' => 'Sklep został zaktualizowany',
        'store_url_exists' => 'Sklep o tym adresie URL jest już połączony',

        // Why a shop could not be read: the connection test and the product picker
        'errors' => [
            'missing_credentials' => 'Brakuje klucza API albo sekretu tego sklepu lub nie da się ich już odczytać. Wpisz oba ponownie w ustawieniach sklepu.',
            'unreachable' => 'Nie udało się połączyć ze sklepem. Sprawdź adres sklepu i to, czy sklep działa.',
            'timeout' => 'Sklep nie odpowiedział na czas. Spróbuj ponownie za chwilę.',
            'redirected' => 'Adres sklepu przekierowuje na :target. Klucz API nie został tam wysłany. Jeśli to adres Twojego sklepu, wpisz go jako adres sklepu.',
            'not_found' => 'Pod tym adresem nie odpowiada REST API WooCommerce. Sprawdź adres sklepu oraz to, czy w WordPressie bezpośrednie odnośniki nie są ustawione na „Prosty”.',
            'not_authenticated' => 'Sklep nie rozpoznał klucza API i potraktował zapytanie jak anonimowe, dlatego odmówił listy produktów. Sprawdź w WooCommerce → Ustawienia → Zaawansowane → REST API, czy klucz nadal istnieje, i wpisz klucz oraz sekret ponownie. Jeśli klucz jest poprawny, serwer sklepu nie przekazuje nagłówka Authorization do WooCommerce albo sklep nie widzi połączenia jako HTTPS.',
            'key_rejected' => 'Sklep odrzucił klucz API: sekret nie pasuje do tego klucza albo klucz nie ma uprawnienia do odczytu. Utwórz w WooCommerce klucz z uprawnieniem „Odczyt” i wpisz obie wartości ponownie.',
            'no_permission' => 'Sklep rozpoznał klucz API, ale użytkownik WordPressa, do którego klucz należy, nie może czytać produktów. Utwórz klucz dla konta Administratora albo Kierownika sklepu.',
            'blocked' => 'Serwer sklepu odrzucił zapytanie, zanim dotarło do WooCommerce. REST API blokuje zapora, wtyczka bezpieczeństwa albo hasło założone na całą stronę.',
            'shop_error' => 'Sklep odpowiedział błędem. Spróbuj ponownie później.',
            'invalid_response' => 'Sklep odpowiedział, ale nie danymi WooCommerce. Sprawdź adres sklepu oraz to, czy sklep nie pokazuje strony przerwy technicznej albo czy inna wtyczka nie dopisuje tekstu do odpowiedzi REST API.',
        ],
    ],

    // Sidebar update notice and Updates page: GitHub could not be asked
    'updates_check_failed' => 'Nie udało się sprawdzić aktualizacji w GitHub.',
];
