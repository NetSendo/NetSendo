<?php

// The panel tab with erasure requests (App\Http\Controllers\ErasureRequestController)
return [
    'flash' => [
        'added' => 'Die Anfrage wurde hinzugefügt.',
        'already_waiting' => 'Für diese Adresse liegt bereits eine offene Anfrage vor.',
        'erased' => 'Die Daten wurden gelöscht und die Adresse wurde zur Sperrliste hinzugefügt.',
        'dismissed' => 'Die Anfrage wurde abgelehnt.',
        'not_waiting' => 'Diese Anfrage ist bereits abgeschlossen.',
        'failed' => 'Die Daten konnten nicht gelöscht werden. Bitte versuchen Sie es erneut.',
        'not_added' => 'Die Anfrage konnte nicht hinzugefügt werden. Bitte versuchen Sie es erneut.',
    ],
    // What a validation message calls the fields
    'fields' => [
        'email' => 'E-Mail-Adresse',
        'note' => 'Notiz',
        'reason' => 'Grund',
    ],
];
