<?php

/**
 * Amorce de PHPStan, sans base de données : autoload du cœur GLPI (classes CommonDBTM, Session,
 * Toolbox...), autoload de PHPUnit (installé à part par tools/phpstan.sh, pour analyser tests/) et
 * constantes que GLPI ne définit qu'à l'exécution (seule leur existence compte ici).
 */

declare(strict_types=1);

foreach (['GLPI_DOC_DIR', 'GLPI_TMP_DIR', 'GLPI_PLUGIN_DOC_DIR', 'GLPI_THEMES_DIR', 'GLPI_CACHE_DIR'] as $constant) {
    if (!defined($constant)) {
        define($constant, '/tmp/glpi-phpstan');
    }
}

require_once '/var/www/glpi/vendor/autoload.php';

$phpunit = getenv('PHPUNIT_AUTOLOAD');
if (is_string($phpunit) && is_file($phpunit)) {
    require_once $phpunit;
}
