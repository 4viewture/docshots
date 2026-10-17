<?php

use FourViewture\Docshots\Controller\OpenController;

return [
    // Public so the runner can call it without a route token; the controller
    // itself requires a logged-in backend user and redirects to the login otherwise.
    // The edit form it redirects to applies the normal permission checks.
    'docshots_open' => [
        'path' => '/docshots/open',
        'target' => OpenController::class . '::openAction',
        'access' => 'public',
    ],
];
