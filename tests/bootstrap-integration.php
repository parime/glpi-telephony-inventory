<?php

/**
 * -------------------------------------------------------------------------
 * Telephony inventory for GLPI
 * Copyright (C) 2026 Vincent GUILLOTTE
 * https://github.com/parime/glpi-telephony-inventory
 * -------------------------------------------------------------------------
 * LICENSE
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version. See LICENSE for the full text.
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

/*
 * Integration tests bootstrap (phpunit-integration.xml.dist): boots the GLPI kernel like
 * bin/console does, so the tests get the database, the cache, the autoload of GLPI and of the
 * active plugin. To run only against a GLPI instance dedicated to tests, never in production:
 * each test rolls its database changes back, but GLPI itself may write elsewhere (cache, files).
 *
 * GLPI_ROOT_DIR: GLPI root (the folder with vendor/ and bin/console); default: this plugin
 * installed in <glpi>/plugins/telephonyinventory/.
 */

$glpiRoot = getenv('GLPI_ROOT_DIR') ?: dirname(__DIR__, 3);
if (!is_file($glpiRoot . '/vendor/autoload.php')) {
    fwrite(STDERR, "GLPI not found in '$glpiRoot': set GLPI_ROOT_DIR to the GLPI root folder.\n");
    exit(1);
}
require $glpiRoot . '/vendor/autoload.php';

// The bootstrap is included from a PHPUnit method: $kernel must be made global explicitly, as
// legacy GLPI code reads it with `global $kernel`.
$kernel = new \Glpi\Kernel\Kernel();
$GLOBALS['kernel'] = $kernel;
$kernel->boot();

if (!\Plugin::isPluginActive('telephonyinventory')) {
    fwrite(STDERR, "Plugin 'telephonyinventory' is not installed and active on this GLPI instance.\n");
    exit(1);
}

require_once __DIR__ . '/Integration/IntegrationTestCase.php';
