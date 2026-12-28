<?php

// The panel tab with erasure requests (App\Http\Controllers\ErasureRequestController)
return [
    'flash' => [
        'added' => 'La solicitud se ha añadido.',
        'already_waiting' => 'Ya hay una solicitud pendiente para esta dirección.',
        'erased' => 'Los datos se han eliminado y la dirección se ha añadido a la lista de supresión.',
        'dismissed' => 'La solicitud se ha rechazado.',
        'not_waiting' => 'Esta solicitud ya está cerrada.',
        'failed' => 'No se han podido eliminar los datos. Inténtalo de nuevo.',
        'not_added' => 'No se pudo añadir la solicitud. Inténtalo de nuevo.',
    ],
    // What a validation message calls the fields
    'fields' => [
        'email' => 'correo electrónico',
        'note' => 'nota',
        'reason' => 'motivo',
    ],
];
