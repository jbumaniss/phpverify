#!/bin/sh
# Installs one fixture application twice: with PHPVerify as a development dependency, and with --no-dev.
# Usage: install.sh <laravel|symfony> <version constraint> <new directory>
set -eu

framework=$1
version=$2
target=$3
package=$(cd "$(dirname "$0")/../.." && pwd)

case $framework in
    laravel) pins="--with laravel/framework:$version" ;;
    symfony) pins="--with symfony/framework-bundle:$version --with symfony/console:$version --with symfony/validator:$version --with symfony/http-kernel:$version --with symfony/dependency-injection:$version" ;;
    *) echo "Unknown framework: $framework" >&2; exit 2 ;;
esac

mkdir -p "$(dirname "$target")"
cp -R "$package/tests/Integration/apps/$framework" "$target"
cp -R "$package/examples/shop/src" "$target/domain"
cd "$target"
composer config repositories.phpverify "{\"type\": \"path\", \"url\": \"$package\", \"options\": {\"symlink\": false}}"

cp -R "$target" "$target-no-dev"
# shellcheck disable=SC2086
composer update --no-interaction --no-progress $pins

cp composer.lock "$target-no-dev"
cd "$target-no-dev"
APP_ENV=prod composer install --no-interaction --no-progress --no-dev
