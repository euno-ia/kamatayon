FROM php:8.3-apache

RUN apt-get update && apt-get install -y \
    libpq-dev libonig-dev ca-certificates \
    && docker-php-ext-install pdo_pgsql pgsql mbstring \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html
COPY . .

RUN sed -i 's|/var/www/html|/var/www/html/public_html|g' \
    /etc/apache2/sites-available/000-default.conf \
    && printf '<Directory /var/www/html/public_html>\nAllowOverride All\nRequire all granted\n</Directory>\n' \
    > /etc/apache2/conf-enabled/docheck.conf

EXPOSE 80
CMD ["apache2-foreground"]
