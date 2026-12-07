<?php
// Nach /etc/eltern/config.php kopieren, Besitzer root, Rechte 0600
// (systemd reicht die Datei per LoadCredential an den Dienst weiter).
return [
    // Adresse dieser Seite und des IServ
    'base_url' => 'https://eltern.example-schule.de',
    'iserv_url' => 'https://example-schule.de',

    // OAuth-Client aus der IServ-Verwaltung
    'client_id' => '<Client-ID>',
    'client_secret' => '<Client-Secret>',

    // Passwort der lesenden DB-Rolle (siehe README)
    'db_password' => '<Passwort von iserv_readonly>',

    // Gruppen, die als Klassen gelten (PostgreSQL-Regex auf den Gruppennamen)
    'class_regex' => '^[0-9]+[a-z]$',
    // Optional: Klassen im Auswahlfeld nach Präfix gruppieren, z. B.
    // ['st-' => 'Stadtteilschule', 'gy-' => 'Gymnasium']. Leer = eine Liste.
    'class_groups' => [],

    // Rollen der Schüler:innen und Rollen, die die Seite sehen dürfen
    'student_roles' => ['Student'],
    'allowed_roles' => ['Teacher', 'School Management', 'Administrator'],
];
