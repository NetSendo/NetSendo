<?php

return [
    'chatgpt_plan' => [
        'errors' => [
            'sign_in_again' => 'Der ChatGPT-Plan braucht eine neue Anmeldung. Ein Administrator kann das unter Einstellungen → KI erledigen.',
            'limit' => 'Das Nutzungslimit des ChatGPT-Plans ist erreicht. Versuche es später erneut.',
            'limit_until' => 'Das Nutzungslimit des ChatGPT-Plans ist erreicht. Er funktioniert wieder nach :time.',
            'not_included' => 'Dieser ChatGPT-Plan enthält diesen Zugang nicht.',
            'blocked' => 'OpenAI nimmt keine Verbindungen von diesem Server an, daher kann der ChatGPT-Plan hier nicht genutzt werden.',
            'temporary' => 'Der ChatGPT-Plan antwortet gerade nicht. Versuche es gleich noch einmal.',
            'incomplete' => 'Die Antwort des ChatGPT-Plans wurde abgebrochen. Versuche es erneut.',
            'refused' => 'OpenAI hat die Anfrage abgelehnt.',
            'refused_code' => 'OpenAI hat die Anfrage abgelehnt (Code :code).',
            'throttled' => 'Zu viele Anmeldeversuche. Warte ein paar Minuten und versuche es erneut.',
            'switched_off' => 'Das ChatGPT-Abo ist in diesem NetSendo ausgeschaltet.',
        ],
        'notifications' => [
            'limited_title' => 'ChatGPT-Plan: Limit erreicht',
            'limited_message' => 'Das Nutzungslimit des ChatGPT-Plans ist erreicht. Brain versucht es bald wieder mit dem Plan.',
            'limited_until_message' => 'Das Nutzungslimit des ChatGPT-Plans ist erreicht. Brain kehrt nach :time zum Plan zurück.',
            'sign_in_title' => 'ChatGPT-Plan: neu anmelden',
            'sign_in_message' => 'Die Anmeldung beim ChatGPT-Plan ist abgelaufen. Melde dich erneut an, um ihn weiter zu nutzen.',
            'not_included_title' => 'ChatGPT-Abo: Dieses Konto hat keinen Zugang',
            'not_included_message' => 'Dieses ChatGPT-Konto enthält nicht den Zugang, den Brain braucht. Melden Sie sich mit einem anderen Konto an oder trennen Sie das Abo.',
            'blocked_title' => 'ChatGPT-Abo: Dieser Server wird nicht akzeptiert',
            'blocked_message' => 'OpenAI nimmt keine Verbindungen von diesem Server an. Brain versucht es von Zeit zu Zeit erneut; hilft das nicht, trennen Sie das Abo.',
            'working_title' => 'Der ChatGPT-Plan funktioniert wieder',
            'working_message' => 'Brain kann das ChatGPT-Abo wieder nutzen.',
            'taken_over_by' => 'Bis dahin nutzt Brain: :name.',
            'nobody_takes_over' => 'Es ist kein anderer KI-Anbieter verbunden, daher antwortet Brain bis dahin nicht.',
        ],
        'test' => [
            'ok' => 'Der ChatGPT-Plan ist verbunden und funktioniert.',
            'model_replaced' => 'Das ChatGPT-Abo ist verbunden und funktioniert. Das bisherige Standardmodell ist nicht mehr verfügbar, daher gilt jetzt :model.',
            'failed' => 'Der ChatGPT-Plan konnte nicht geprüft werden. Versuche es gleich noch einmal.',
        ],
    ],
];
