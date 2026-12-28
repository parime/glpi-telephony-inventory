#!/bin/sh
# PHPStan (phpstan.neon) dans l'image officielle glpi/glpi, sans base de données. PHPStan et PHPUnit
# sont installés dans le conteneur, jetable : le plugin n'a pas de composer.json.
# Usage : sh tools/phpstan.sh [image GLPI]   (défaut : glpi/glpi:11.0.12)
set -eu
image=${1:-glpi/glpi:11.0.12}
root=$(cd "$(dirname "$0")/.." && pwd)
# Git Bash sous Windows : chemin Windows pour le montage, sans conversion des chemins du conteneur.
command -v cygpath >/dev/null 2>&1 && root=$(cygpath -w "$root")
export MSYS_NO_PATHCONV=1
docker run --rm -u www-data -e COMPOSER_HOME=/tmp/composer -e PHPUNIT_AUTOLOAD=/tmp/composer/vendor/autoload.php \
  -v "$root:/var/www/glpi/plugins/telephonyinventory:ro" -w /var/www/glpi/plugins/telephonyinventory \
  --entrypoint sh "$image" -c '
    set -e
    php -r "copy(\"https://getcomposer.org/download/latest-stable/composer.phar\", \"/tmp/composer.phar\") || exit(1);"
    php /tmp/composer.phar global require --quiet --no-interaction phpstan/phpstan:^2.2 phpunit/phpunit:^11
    php /tmp/composer/vendor/bin/phpstan analyse -c phpstan.neon --no-progress --memory-limit=2G
  '
