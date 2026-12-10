<?php

/**
 * Point d'entree unique pour tout ce qui est defini globalement dans l'application.
 */

define('ROOT_PATH', dirname(__DIR__, 1));

include __DIR__ . '/config/app.php';

include __DIR__ . '/config/storage.php';

include __DIR__ . '/config/database.php';

include __DIR__ . '/config/service.php';