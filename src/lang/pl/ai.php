<?php

return [
    'chatgpt_plan' => [
        'errors' => [
            'sign_in_again' => 'Plan ChatGPT wymaga ponownego zalogowania. Administrator może to zrobić w Ustawienia → AI.',
            'limit' => 'Limit użycia planu ChatGPT został wyczerpany. Spróbuj ponownie później.',
            'limit_until' => 'Limit użycia planu ChatGPT został wyczerpany. Plan zadziała ponownie po :time.',
            'not_included' => 'Ten plan ChatGPT nie obejmuje takiego dostępu.',
            'blocked' => 'OpenAI nie przyjmuje połączeń z tego serwera, więc nie można tu używać planu ChatGPT.',
            'temporary' => 'Plan ChatGPT chwilowo nie odpowiada. Spróbuj ponownie za chwilę.',
            'incomplete' => 'Odpowiedź z planu ChatGPT została przerwana. Spróbuj ponownie.',
            'refused' => 'OpenAI odrzuciło zapytanie.',
            'refused_code' => 'OpenAI odrzuciło zapytanie (kod :code).',
            'throttled' => 'Zbyt wiele prób logowania. Odczekaj kilka minut i spróbuj ponownie.',
            'switched_off' => 'Plan ChatGPT jest wyłączony w tym NetSendo.',
        ],
        'notifications' => [
            'limited_title' => 'Plan ChatGPT: limit wyczerpany',
            'limited_message' => 'Limit użycia planu ChatGPT został wyczerpany. Brain wkrótce spróbuje użyć go ponownie.',
            'limited_until_message' => 'Limit użycia planu ChatGPT został wyczerpany. Brain wróci do planu po :time.',
            'sign_in_title' => 'Plan ChatGPT: zaloguj się ponownie',
            'sign_in_message' => 'Logowanie do planu ChatGPT wygasło. Zaloguj się ponownie, aby dalej z niego korzystać.',
            'not_included_title' => 'Plan ChatGPT: to konto nie ma dostępu',
            'not_included_message' => 'To konto ChatGPT nie obejmuje dostępu, którego potrzebuje Brain. Zaloguj się innym kontem albo rozłącz plan.',
            'blocked_title' => 'Plan ChatGPT: ten serwer nie jest przyjmowany',
            'blocked_message' => 'OpenAI nie przyjmuje połączeń z tego serwera. Brain będzie co jakiś czas próbował ponownie; jeśli to nie pomoże, rozłącz plan.',
            'working_title' => 'Plan ChatGPT znowu działa',
            'working_message' => 'Brain może znowu korzystać z planu ChatGPT.',
            'taken_over_by' => 'Do tego czasu Brain korzysta z: :name.',
            'nobody_takes_over' => 'Nie ma innego podłączonego dostawcy AI, więc do tego czasu Brain nie będzie odpowiadać.',
        ],
        'test' => [
            'ok' => 'Plan ChatGPT jest podłączony i działa.',
            'model_replaced' => 'Plan ChatGPT jest połączony i działa. Dotychczasowy model domyślny nie jest już dostępny, więc teraz jest nim :model.',
            'failed' => 'Nie udało się sprawdzić planu ChatGPT. Spróbuj ponownie za chwilę.',
        ],
    ],
];
