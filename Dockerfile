# Dev tooling image: PHP and Composer only. The plugin itself is not run here.
FROM php:8.4-cli

RUN apt-get update \
	&& apt-get install -y --no-install-recommends git unzip \
	&& rm -rf /var/lib/apt/lists/*
RUN curl -fsSL -o /usr/local/bin/wp https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar \
	&& chmod +x /usr/local/bin/wp
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

WORKDIR /app
