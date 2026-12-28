<?php

// The panel tab with erasure requests (App\Http\Controllers\ErasureRequestController)
return [
    'flash' => [
        'added' => 'Prośba została dodana.',
        'already_waiting' => 'Prośba dla tego adresu już czeka.',
        'erased' => 'Dane zostały usunięte, a adres dodany do listy blokad.',
        'dismissed' => 'Prośba została odrzucona.',
        'not_waiting' => 'Ta prośba jest już zakończona.',
        'failed' => 'Nie udało się usunąć danych. Spróbuj ponownie.',
        'not_added' => 'Nie udało się dodać prośby. Spróbuj ponownie.',
    ],
    // What a validation message calls the fields
    'fields' => [
        'email' => 'adres e-mail',
        'note' => 'notatka',
        'reason' => 'powód',
    ],
];
