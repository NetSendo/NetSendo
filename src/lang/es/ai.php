<?php

return [
    'chatgpt_plan' => [
        'errors' => [
            'sign_in_again' => 'El plan de ChatGPT necesita un nuevo inicio de sesión. Un administrador puede hacerlo en Configuración → IA.',
            'limit' => 'Se ha alcanzado el límite de uso del plan de ChatGPT. Inténtelo más tarde.',
            'limit_until' => 'Se ha alcanzado el límite de uso del plan de ChatGPT. Volverá a funcionar después de :time.',
            'not_included' => 'Este plan de ChatGPT no incluye este acceso.',
            'blocked' => 'OpenAI no acepta conexiones desde este servidor, por lo que el plan de ChatGPT no se puede usar aquí.',
            'temporary' => 'El plan de ChatGPT no responde en este momento. Inténtelo de nuevo en unos instantes.',
            'incomplete' => 'La respuesta del plan de ChatGPT se ha cortado. Inténtelo de nuevo.',
            'refused' => 'OpenAI ha rechazado la solicitud.',
            'refused_code' => 'OpenAI ha rechazado la solicitud (código :code).',
            'throttled' => 'Demasiados intentos de inicio de sesión. Espere unos minutos e inténtelo de nuevo.',
            'switched_off' => 'El plan de ChatGPT está desactivado en este NetSendo.',
        ],
        'notifications' => [
            'limited_title' => 'Plan de ChatGPT: límite alcanzado',
            'limited_message' => 'Se ha alcanzado el límite de uso del plan de ChatGPT. Brain volverá a probar el plan pronto.',
            'limited_until_message' => 'Se ha alcanzado el límite de uso del plan de ChatGPT. Brain volverá al plan después de :time.',
            'sign_in_title' => 'Plan de ChatGPT: inicie sesión de nuevo',
            'sign_in_message' => 'La sesión del plan de ChatGPT ha caducado. Inicie sesión de nuevo para seguir usándolo.',
            'not_included_title' => 'Plan de ChatGPT: esta cuenta no tiene acceso',
            'not_included_message' => 'Esta cuenta de ChatGPT no incluye el acceso que necesita Brain. Inicie sesión con otra cuenta o desconecte el plan.',
            'blocked_title' => 'Plan de ChatGPT: este servidor no se acepta',
            'blocked_message' => 'OpenAI no acepta conexiones desde este servidor. Brain volverá a probar el plan de vez en cuando; si no ayuda, desconecte el plan.',
            'working_title' => 'El plan de ChatGPT vuelve a funcionar',
            'working_message' => 'Brain puede volver a usar el plan de ChatGPT.',
            'taken_over_by' => 'Hasta entonces, Brain usa: :name.',
            'nobody_takes_over' => 'No hay otro proveedor de IA conectado, así que Brain no responderá hasta entonces.',
        ],
        'test' => [
            'ok' => 'El plan de ChatGPT está conectado y funciona.',
            'model_replaced' => 'El plan de ChatGPT está conectado y funciona. El modelo predeterminado anterior ya no está disponible, así que ahora es :model.',
            'failed' => 'No se ha podido comprobar el plan de ChatGPT. Inténtelo de nuevo en unos instantes.',
        ],
    ],
];
