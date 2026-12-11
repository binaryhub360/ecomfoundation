# Local preview image: Apache + PHP 8.2 serving the project root (which is the
# web root for this application, protected by the root .htaccess).
# Used only by docker-compose.dev.yml; not a production image.
FROM php:8.2-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev libwebp-dev libicu-dev unzip \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install pdo_mysql mysqli zip gd bcmath intl exif opcache \
    && rm -rf /var/lib/apt/lists/* \
    && a2enmod rewrite headers \
    && sed -ri 's!AllowOverride None!AllowOverride All!g' /etc/apache2/apache2.conf \
    && echo 'ServerName localhost' > /etc/apache2/conf-enabled/servername.conf

# OPcache + realpath cache matter a lot here: the code is bind-mounted from
# Windows, where every file stat is slow.
RUN { \
      echo 'memory_limit=512M'; \
      echo 'upload_max_filesize=64M'; \
      echo 'post_max_size=64M'; \
      echo 'max_execution_time=120'; \
      echo 'opcache.enable=1'; \
      echo 'opcache.memory_consumption=256'; \
      echo 'opcache.interned_strings_buffer=32'; \
      echo 'opcache.max_accelerated_files=60000'; \
      echo 'opcache.validate_timestamps=1'; \
      echo 'opcache.revalidate_freq=5'; \
      echo 'realpath_cache_size=16M'; \
      echo 'realpath_cache_ttl=600'; \
    } > /usr/local/etc/php/conf.d/app.ini

WORKDIR /var/www/html
