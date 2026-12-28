# Dev tooling image: PHP and Composer only. The plugin itself is not run here.
FROM php:8.3-cli

RUN apt-get update \
	&& apt-get install -y --no-install-recommends git unzip \
	&& rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

WORKDIR /app
