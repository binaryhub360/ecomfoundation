# Test runner image: PHP 8.2 CLI with the extensions this application needs.
# Used only by docker-compose.test.yml; not a production image.
FROM php:8.2-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev libicu-dev unzip \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install pdo_mysql mysqli zip gd bcmath intl exif \
    && rm -rf /var/lib/apt/lists/*

RUN echo "memory_limit=1G" > /usr/local/etc/php/conf.d/memory.ini

WORKDIR /app
