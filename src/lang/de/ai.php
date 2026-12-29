<?php

return [
    'chatgpt_plan' => [
        'errors' => [
            'sign_in_again' => 'Das ChatGPT-Abo braucht eine neue Anmeldung. Ein Administrator kann das unter Einstellungen → KI erledigen.',
            'limit' => 'Das Nutzungslimit des ChatGPT-Abos ist erreicht. Versuchen Sie es später erneut.',
            'limit_until' => 'Das Nutzungslimit des ChatGPT-Abos ist erreicht. Es funktioniert wieder nach :time.',
            'not_included' => 'Dieses ChatGPT-Abo enthält diesen Zugang nicht.',
            'blocked' => 'OpenAI nimmt keine Verbindungen von diesem Server an, daher kann das ChatGPT-Abo hier nicht genutzt werden.',
            'temporary' => 'Das ChatGPT-Abo antwortet gerade nicht. Versuchen Sie es gleich noch einmal.',
            'incomplete' => 'Die Antwort des ChatGPT-Abos wurde abgebrochen. Versuchen Sie es erneut.',
            'refused' => 'OpenAI hat die Anfrage abgelehnt.',
            'refused_code' => 'OpenAI hat die Anfrage abgelehnt (Code :code).',
            'throttled' => 'Zu viele Anmeldeversuche. Warten Sie ein paar Minuten und versuchen Sie es erneut.',
            'switched_off' => 'Das ChatGPT-Abo ist in diesem NetSendo ausgeschaltet.',
        ],
        'notifications' => [
            'limited_title' => 'ChatGPT-Abo: Limit erreicht',
            'limited_message' => 'Das Nutzungslimit des ChatGPT-Abos ist erreicht. Brain versucht es bald wieder mit dem Abo.',
            'limited_until_message' => 'Das Nutzungslimit des ChatGPT-Abos ist erreicht. Brain kehrt nach :time zum Abo zurück.',
            'sign_in_title' => 'ChatGPT-Abo: neu anmelden',
            'sign_in_message' => 'Die Anmeldung beim ChatGPT-Abo ist abgelaufen. Melden Sie sich erneut an, um es weiter zu nutzen.',
            'not_included_title' => 'ChatGPT-Abo: Dieses Konto hat keinen Zugang',
            'not_included_message' => 'Dieses ChatGPT-Konto enthält nicht den Zugang, den Brain braucht. Melden Sie sich mit einem anderen Konto an oder trennen Sie das Abo.',
            'blocked_title' => 'ChatGPT-Abo: Dieser Server wird nicht akzeptiert',
            'blocked_message' => 'OpenAI nimmt keine Verbindungen von diesem Server an. Brain versucht es von Zeit zu Zeit erneut; hilft das nicht, trennen Sie das Abo.',
            'working_title' => 'Das ChatGPT-Abo funktioniert wieder',
            'working_message' => 'Brain kann das ChatGPT-Abo wieder nutzen.',
            'taken_over_by' => 'Bis dahin nutzt Brain: :name.',
            'nobody_takes_over' => 'Es ist kein anderer KI-Anbieter verbunden, daher antwortet Brain bis dahin nicht.',
        ],
        'test' => [
            'ok' => 'Das ChatGPT-Abo ist verbunden und funktioniert.',
            'model_replaced' => 'Das ChatGPT-Abo ist verbunden und funktioniert. Das bisherige Standardmodell ist nicht mehr verfügbar, daher gilt jetzt :model.',
            'failed' => 'Das ChatGPT-Abo konnte nicht geprüft werden. Versuchen Sie es gleich noch einmal.',
        ],
    ],
];
