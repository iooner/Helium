<?php

// Réglages par défaut. Pour les changer, copier ce fichier vers config.php.
return [
    // SQLite : rien d'autre à configurer.
    // PostgreSQL : 'pgsql:host=localhost;dbname=helium'
    'dsn' => 'sqlite:' . __DIR__ . '/data/helium.sqlite',
    'db_user' => null,
    'db_password' => null,

    // Fuseau qui fixe minuit, donc le renouvellement du sel.
    'timezone' => 'Europe/Brussels',

    // À n'activer que si tout le trafic passe par Cloudflare :
    // sinon, n'importe qui peut falsifier son IP et son pays.
    'trust_cloudflare' => false,

    // Page « Vie privée ». Sans contact, elle renvoie vers le site visité. Sans hébergement, elle reste générale.
    // 'contact' => 'vie-privee@example.com',
    // 'hosting' => 'Helium est hébergé chez Exemple, en France.',
];
