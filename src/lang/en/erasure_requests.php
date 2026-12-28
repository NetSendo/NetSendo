<?php

// The panel tab with erasure requests (App\Http\Controllers\ErasureRequestController)
return [
    'flash' => [
        'added' => 'The request has been added.',
        'already_waiting' => 'A request for this address is already waiting.',
        'erased' => 'The data has been erased and the address added to the suppression list.',
        'dismissed' => 'The request has been dismissed.',
        'not_waiting' => 'This request is already closed.',
        'failed' => 'The data could not be erased. Please try again.',
        'not_added' => 'The request could not be added. Please try again.',
    ],
    // What a validation message calls the fields
    'fields' => [
        'email' => 'email address',
        'note' => 'note',
        'reason' => 'reason',
    ],
];
