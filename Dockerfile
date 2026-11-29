
FROM php:8.3-apache

# Install PostgreSQL PHP driver
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev \
    && docker-php-ext-install pdo_pgsql \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*

# Set document root
ENV APACHE_DOCUMENT_ROOT=/var/www/html

# Copy application files
COPY public/ /var/www/html/
COPY src/ /var/www/src/

# Create a default API homepage if none exists
RUN if [ ! -f /var/www/html/index.php ] && [ ! -f /var/www/html/index.html ]; then \
    printf '%s\n' '<?php' \
    'header("Content-Type: application/json");' \
    'echo json_encode(["success"=>true,"message"=>"MDRRMO API is running"]);' \
    > /var/www/html/index.php; \
    fi

# Set permissions
RUN chown -R www-data:www-data /var/www/html /var/www/src

# Configure Render port
RUN printf '%s\n' \
    '#!/bin/sh' \
    'set -eu' \
    'PORT="${PORT:-10000}"' \
    'sed -ri "s/^Listen 80$/Listen ${PORT}/" /etc/apache2/ports.conf' \
    'sed -ri "s/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf' \
    'exec apache2-foreground' \
    > /usr/local/bin/render-entrypoint \
    && chmod +x /usr/local/bin/render-entrypoint

EXPOSE 10000

CMD ["/usr/local/bin/render-entrypoint"]
