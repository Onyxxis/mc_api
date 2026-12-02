<?php

return [
    // Indicatif pays utilisé pour normaliser les numéros saisis sans préfixe international (228 = Togo).
    'default_country_code' => env('DEFAULT_COUNTRY_CODE', '228'),
    'default_timezone' => env('DEFAULT_SHOP_TIMEZONE', 'Africa/Lome'),

      // Refuser les requêtes non chiffrées en production. À mettre à false UNIQUEMENT derrière une plateforme
    // qui termine le HTTPS et n'expose que du HTTPS (ex. Vercel).
    'require_https' => (bool) env('REQUIRE_HTTPS', true),
    
    // Durée de vie des jetons (minutes).
    'token_ttl_minutes' => [
        'mobile' => (int) env('TOKEN_TTL_MOBILE_MINUTES', 60 * 24 * 30),
        'admin' => (int) env('TOKEN_TTL_ADMIN_MINUTES', 60 * 8),
    ],
    'otp_ttl_minutes' => (int) env('OTP_TTL_MINUTES', 15),

    // Disque privé pour les fichiers (photos de produits) : jamais exposé publiquement.
    'private_disk' => env('PRIVATE_FILES_DISK', 'local'),
    'photo_max_kb' => 2048,

    // Compte superadministrateur initial (seeder) : à fournir par variables d'environnement.
    'superadmin' => [
        'name' => env('SUPERADMIN_NAME', 'Super Administrateur'),
        'email' => env('SUPERADMIN_EMAIL'),
        'password' => env('SUPERADMIN_PASSWORD'),
    ],
];
