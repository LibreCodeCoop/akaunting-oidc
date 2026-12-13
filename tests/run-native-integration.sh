#!/bin/sh
# Disposable upstream-only application. No host credentials, services or data.
set -eu
root=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
tmp=$(mktemp -d)
db_container=
db_network=
cleanup() {
    if [ -n "$db_container" ]; then docker rm -fv "$db_container" >/dev/null 2>&1 || :; fi
    if [ -n "$db_network" ]; then docker network rm "$db_network" >/dev/null 2>&1 || :; fi
    rm -rf -- "$tmp"
}
trap cleanup EXIT
trap 'exit 130' HUP INT TERM
image=ghcr.io/librecodecoop/akaunting-docker-php@sha256:94a478100f5ebb5a79b28a2d377da45ec094ecfe16c8d9cf1a1f788fbb8da44d
version=${1:-3.3.2}
case "$version" in
    3.3.1) revision=946e4260a4f43caa78084e7c1255e0c293ba4a54;;
    3.3.2) revision=99c9c22799ae637c1ded44139301b23494fd99ab;;
    3.3.3) revision=03fcf3e63dcb1724825974f8bcc9c2a9104b542d;;
    *) echo 'Unqualified upstream version' >&2; exit 1;;
esac
git clone --quiet --depth 1 --branch "$version" https://github.com/akaunting/akaunting.git "$tmp/core"
test "$(git -C "$tmp/core" rev-parse HEAD)" = "$revision"
mkdir -p "$tmp/core/modules/Oidc"
# Copy only the required package paths; never copy .env, local vendor or credentials.
for f in composer.json module.json Domain Models Support Http Providers Routes Database Console config Resources tests; do
    cp -R "$root/$f" "$tmp/core/modules/Oidc/"
done
cp "$root/tests/native/OidcModuleIntegration.php" "$tmp/core/tests/Feature/Auth/OidcModuleIntegrationTest.php"
docker run --rm --user "$(id -u):$(id -g)" -e HOME=/tmp -e COMPOSER_HOME=/tmp/composer \
    -v "$tmp/core:/workspace" -w /workspace --entrypoint sh "$image" -ec '
    composer config repositories.librecode-oidc '"'"'{"type":"path","url":"modules/Oidc","options":{"symlink":false}}'"'"'
    composer require "librecodecoop/akaunting-oidc:*@dev" --minimal-changes --no-scripts --no-plugins --no-interaction --prefer-dist --no-progress
    # Reproduce the manifest reset performed by akaunting-docker, then
    # restore the reviewed dependency delta through its existing local
    # patch hook. No module-specific change to the shared runtime.
    mkdir -p /tmp/locked-patches /tmp/no-core-patches
    git diff -- composer.json composer.lock > /tmp/locked-patches/10-composer.patch
    test -s /tmp/locked-patches/10-composer.patch
    sha256sum composer.json composer.lock > /tmp/manifest.sha256
    git restore --source HEAD -- composer.json composer.lock
    PATCH_DIR=/tmp/no-core-patches LOCAL_PATCH_DIR=/tmp/locked-patches /usr/local/bin/apply-patches.sh
    sha256sum -c /tmp/manifest.sha256
    mv vendor vendor.initial
    composer install --no-scripts --no-plugins --no-interaction --prefer-dist --no-progress
    sha256sum -c /tmp/manifest.sha256
    PATCH_DIR=/tmp/no-core-patches LOCAL_PATCH_DIR=/tmp/locked-patches /usr/local/bin/apply-patches.sh
    sha256sum -c /tmp/manifest.sha256
'
# Run the existing native integration matrix on the supported 3.3.2/3.3.3 cores.
if [ "$version" != 3.3.1 ]; then
docker run --rm --network none --user "$(id -u):$(id -g)" -e HOME=/tmp \
    -e APP_ENV=testing -e APP_DEBUG=false -e APP_INSTALLED=true -e APP_URL=https://rp.example.test \
    -e APP_KEY="base64:$(printf %s xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx | base64)" \
    -e DB_CONNECTION=sqlite -e DB_DATABASE=:memory: -e CACHE_DRIVER=array \
    -e SESSION_DRIVER=array -e QUEUE_CONNECTION=sync -e MAIL_MAILER=array \
    -v "$tmp/core:/workspace" -w /workspace --entrypoint sh "$image" -ec '
    php artisan package:discover --no-ansi >/dev/null
    php artisan route:list --path=oidc --no-ansi
    vendor/bin/phpunit tests/Feature/Auth/OidcModuleIntegrationTest.php
'
fi

if [ "$version" = 3.3.2 ] || [ "$version" = 3.3.1 ]; then
    cp "$root/tests/native/UpgradeFixture.php" "$tmp/core/upgrade-fixture.php"
    fixture_network=none
    if [ "$version" = 3.3.1 ]; then
        # Fresh MySQL 9.5 instance with no published port or host data.
        # Only this fixture can access its internal network.
        suffix=$(basename "$tmp" | tr -cd 'a-zA-Z0-9')
        db_network=lc-akaunting-upgrade-"$suffix"
        db_container="$db_network-db"
        docker network create --internal "$db_network" >/dev/null
        docker run --rm -d --name "$db_container" --network "$db_network" --network-alias db \
            --tmpfs /var/lib/mysql:rw,size=1024m \
            -e MYSQL_DATABASE=oidc_upgrade_fixture -e MYSQL_USER=fixture \
            -e MYSQL_PASSWORD=fixture-only-local -e MYSQL_ROOT_PASSWORD=fixture-root-only-local \
            mysql:9.5.0@sha256:57c892ddeb17e6c7dddf219914db017b2cf3e2797806a75424444b83622cc8ef >/dev/null
        ready=false
        for i in $(seq 1 90); do
            if docker exec "$db_container" sh -ec 'MYSQL_PWD="$MYSQL_PASSWORD" mysql -h 127.0.0.1 -u "$MYSQL_USER" "$MYSQL_DATABASE" -e "SELECT 1"' >/dev/null 2>&1; then
                ready=true
                break
            fi
            sleep 1
        done
        [ "$ready" = true ]
        fixture_network=$db_network
        set -- -e DB_CONNECTION=mysql -e DB_HOST=db -e DB_PORT=3306 -e DB_DATABASE=oidc_upgrade_fixture -e DB_USERNAME=fixture -e DB_PASSWORD=fixture-only-local
    else
        touch "$tmp/core/upgrade-fixture.sqlite"
        set -- -e DB_CONNECTION=sqlite -e DB_DATABASE=/workspace/upgrade-fixture.sqlite
    fi
    fixture_run() {
        command=$1
        shift
        docker run --rm --network "$fixture_network" --user "$(id -u):$(id -g)" -e HOME=/tmp \
            -e APP_ENV=production -e APP_DEBUG=false -e APP_INSTALLED=true -e APP_URL=https://rp.example.test \
            -e APP_KEY="base64:$(printf %s xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx | base64)" \
            -e UPGRADE_FIXTURE_SOURCE="$version" "$@" \
            -e CACHE_DRIVER=array -e SESSION_DRIVER=array -e QUEUE_CONNECTION=sync -e MAIL_MAILER=array \
            -v "$tmp/core:/workspace" -w /workspace --entrypoint sh "$image" -ec "$command"
    }
    fixture_run 'php artisan migrate --force --no-interaction
        output=$(php upgrade-fixture.php seed)
        printf "%s\n" "$output"
        printf "%s\n" "$output" | grep -Fx PERSISTED_FIXTURE_CREATED >/dev/null
    ' "$@"

    # Switch only the disposable checkout to the pinned target. Resolve its
    # lock and exercise the same local patch hook as the Docker updater.
    git -C "$tmp/core" fetch --quiet --depth 1 origin refs/tags/3.3.3
    target=03fcf3e63dcb1724825974f8bcc9c2a9104b542d
    test "$(git -C "$tmp/core" rev-parse FETCH_HEAD^{commit})" = "$target"
    git -C "$tmp/core" reset --hard "$target"
    test -f "$tmp/core/modules/Oidc/module.json"
    docker run --rm --user "$(id -u):$(id -g)" -e HOME=/tmp -e COMPOSER_HOME=/tmp/composer \
        -v "$tmp/core:/workspace" -w /workspace --entrypoint sh "$image" -ec '
        composer config repositories.librecode-oidc '"'"'{"type":"path","url":"modules/Oidc","options":{"symlink":false}}'"'"'
        composer require "librecodecoop/akaunting-oidc:*@dev" --minimal-changes --no-scripts --no-plugins --no-interaction --prefer-dist --no-progress
        mkdir -p /tmp/locked-patches /tmp/no-core-patches
        git diff -- composer.json composer.lock > /tmp/locked-patches/10-composer.patch
        test -s /tmp/locked-patches/10-composer.patch
        sha256sum composer.json composer.lock > /tmp/manifest.sha256
        git restore --source HEAD -- composer.json composer.lock
        PATCH_DIR=/tmp/no-core-patches LOCAL_PATCH_DIR=/tmp/locked-patches /usr/local/bin/apply-patches.sh
        composer install --no-dev --no-scripts --no-plugins --no-interaction --prefer-dist --no-progress
        sha256sum -c /tmp/manifest.sha256
    '
    fixture_run '
        # Match the native Composer prod hook. It invalidates the cached
        # provider manifest before Artisan loads the no-dev dependency set.
        COMPOSER_HOME=/tmp/composer composer dump-autoload --no-dev --no-plugins --no-interaction
        php artisan update:finish core 1 3.3.3 "$UPGRADE_FIXTURE_SOURCE" --no-interaction
        php artisan migrate --force --no-interaction
        php artisan optimize:clear
        output=$(php upgrade-fixture.php check)
        printf "%s\n" "$output"
        printf "%s\n" "$output" | grep -Fx PERSISTED_UPGRADE_OK >/dev/null
        php artisan route:list --path=oidc --no-ansi
    ' "$@"
fi
