# Run PHP tooling in Docker. Bare `just` lists the targets.
image := "hoolaha-dev"
# Run as the host user so files in vendor/ are not owned by root.
run := "docker run --rm -u $(id -u):$(id -g) -e COMPOSER_HOME=/tmp/composer -v $PWD:/app " + image

[private]
default:
    @just --list

# Build the dev image
build:
    docker build -t {{image}} .

# Install Composer dependencies
install: build
    {{run}} composer install --no-interaction

# Update one package, or all if none is given
update *packages: build
    {{run}} composer update {{packages}}

# Run PHPCS (WordPress coding standards)
lint: build
    {{run}} composer lint

# Run PHPStan (level 8)
analyse: build
    {{run}} composer analyse

# Run PHPUnit
test: build
    {{run}} composer test

# Run the lexlegis laws (slow: many random sequences)
laws *args: build
    {{run}} vendor/bin/phpunit -c phpunit.laws.xml.dist {{args}}

# Run lint, analyse, test and laws
check: lint analyse test laws

# Generate languages/hoolaha.pot
pot: build
    {{run}} wp i18n make-pot . languages/hoolaha.pot --slug=hoolaha --domain=hoolaha --exclude=vendor,tests,doc,assets,skills-lock.json --allow-root

# Open a shell in the container
shell: build
    docker run --rm -it -u $(id -u):$(id -g) -v $PWD:/app {{image}} bash

# Run the plugin in real WordPress (Docker Compose: WordPress, MariaDB, WP-CLI). Always tears down.
wp-test:
    bash tests/wp/run.sh

# WordPress.org's Plugin Check on the plugin as it ships (Docker; needs network to fetch the checker). Always tears down.
plugin-check:
    bash tests/wp/plugin-check.sh

# Build hoolaha-<version>.zip for WordPress.org: the files .distignore keeps, in a folder named hoolaha.
zip:
    #!/usr/bin/env bash
    set -euo pipefail
    version=$(sed -n 's/^ \* Version: *//p' hoolaha.php | head -n1 | tr -d '[:space:]')
    out="$PWD/hoolaha-$version.zip"
    stage=$(mktemp -d)
    trap 'rm -rf "$stage"' EXIT
    mkdir "$stage/hoolaha"
    rsync -a --exclude-from=.distignore ./ "$stage/hoolaha/"
    rm -f "$out"
    (cd "$stage" && zip -qr "$out" hoolaha)
    echo "$out"
    unzip -l "$out" | tail -n +4 | head -n -2 | awk '{print $4}'
