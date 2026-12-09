<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

// The rules used by the form requests of this application. Any other rule
// falls back to the English message of the framework.

return [

    'array' => 'Le champ :attribute doit être une liste.',
    'between' => [
        'numeric' => 'Le champ :attribute doit être compris entre :min et :max.',
        'string' => 'Le champ :attribute doit contenir entre :min et :max caractères.',
    ],
    'boolean' => 'Le champ :attribute doit être vrai ou faux.',
    'in' => 'La valeur du champ :attribute n’est pas valide.',
    'integer' => 'Le champ :attribute doit être un nombre entier.',
    'max' => [
        'numeric' => 'Le champ :attribute ne doit pas dépasser :max.',
        'string' => 'Le champ :attribute ne doit pas dépasser :max caractères.',
    ],
    'min' => [
        'numeric' => 'Le champ :attribute doit être supérieur ou égal à :min.',
        'string' => 'Le champ :attribute doit contenir au moins :min caractères.',
    ],
    'present' => 'Le champ :attribute doit être présent.',
    'regex' => 'Le format du champ :attribute n’est pas valide.',
    'required' => 'Le champ :attribute est obligatoire.',
    'required_if' => 'Le champ :attribute est obligatoire.',
    'required_with' => 'Le champ :attribute est obligatoire.',
    'starts_with' => 'Le champ :attribute doit commencer par : :values.',
    'string' => 'Le champ :attribute doit être une chaîne de caractères.',
    'timezone' => 'Le champ :attribute doit être un fuseau horaire valide.',
    'unique' => 'Cette valeur du champ :attribute est déjà utilisée.',
    'url' => 'Le champ :attribute doit être une adresse valide.',

    'attributes' => [
        'install_code' => 'code d’installation',
        'dolibarr_url' => 'adresse de Dolibarr',
        'timezone' => 'fuseau horaire',
        'api_key' => 'clé d’API',
        'dolibarr_id' => 'utilisateur Dolibarr',
        'can_use' => 'accès',
        'can_write' => 'écriture',
        'can_delete' => 'suppression de données',
        'can_sql' => 'base de données directe',
        'can_accounting' => 'comptabilité',
        'db' => 'connexion à la base de données',
        'db.host' => 'hôte',
        'db.port' => 'port',
        'db.database' => 'nom de la base',
        'db.username' => 'utilisateur de la base',
        'db.password' => 'mot de passe',
        'db.prefix' => 'préfixe des tables',
        'db.ssl_mode' => 'chiffrement',
        'db.entity' => 'entité',
        'redirect' => 'demande d’autorisation',
    ],

];
