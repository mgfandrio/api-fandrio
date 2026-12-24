<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // Passerelle de paiement mobile money (API des opérateurs, à renseigner à la signature des contrats).
    // Les clés restent dans le .env du serveur ; le choix manuel / simulation / API se fait dans l'admin système.
    'passerelles' => [
        'mvola' => [
            'url' => env('PASSERELLE_MVOLA_URL'),
            'cle_client' => env('PASSERELLE_MVOLA_CLE'),
            'secret_client' => env('PASSERELLE_MVOLA_SECRET'),
            'secret_notification' => env('PASSERELLE_MVOLA_SECRET_NOTIFICATION'),
        ],
        'orange' => [
            'url' => env('PASSERELLE_ORANGE_URL'),
            'cle_client' => env('PASSERELLE_ORANGE_CLE'),
            'secret_client' => env('PASSERELLE_ORANGE_SECRET'),
            'secret_notification' => env('PASSERELLE_ORANGE_SECRET_NOTIFICATION'),
        ],
        'airtel' => [
            'url' => env('PASSERELLE_AIRTEL_URL'),
            'cle_client' => env('PASSERELLE_AIRTEL_CLE'),
            'secret_client' => env('PASSERELLE_AIRTEL_SECRET'),
            'secret_notification' => env('PASSERELLE_AIRTEL_SECRET_NOTIFICATION'),
        ],
    ],

];
