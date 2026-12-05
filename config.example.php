<?php
declare(strict_types=1);

return [
    'database' => [
        'dsn' => 'mysql:host=127.0.0.1;dbname=redirector;charset=utf8mb4',
        'username' => 'replace-with-database-username',
        'password' => 'replace-with-database-password',
    ],
    'admin' => [
        'username' => 'admin',
        'password_hash' => 'replace-with-a-hash-from-password_hash',
    ],
];
