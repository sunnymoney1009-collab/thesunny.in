#!/bin/sh
# Local test command (Windows PHP needs the extensions loaded explicitly)
exec php -d extension_dir=C:/php/ext -d extension=pdo_sqlite -d extension=openssl -d extension=mbstring -d extension=gd -d extension=fileinfo -d extension=curl -d extension=zip "$(dirname "$0")/run.php" "$@"
