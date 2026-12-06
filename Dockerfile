# MedEx Olongapo — production image (Sevalla or any Docker host)
# Stage 1 builds the React app; stage 2 is PHP 8.3 + Apache serving the API and the built site.
# Apache routing is configured here (FallbackResource), so it works even without backend/public/.htaccess:
# real files (built React files, banners) are served directly; everything else goes to index.php.

FROM node:22-alpine AS frontend
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm install --no-audit --no-fund
COPY index.html vite.config.ts tsconfig.json ./
COPY public ./public
COPY src ./src
RUN npm run build

FROM php:8.3-apache
RUN docker-php-ext-install pdo_mysql \
 && a2enmod rewrite headers \
 && sed -ri 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf \
 && { echo '<Directory /var/www/medex/backend/public>'; \
      echo '  DirectoryIndex index.html index.php'; \
      echo '  FallbackResource /index.php'; \
      echo '</Directory>'; \
      echo 'SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1'; } > /etc/apache2/conf-available/medex.conf \
 && a2enconf medex
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/medex
COPY backend/ backend/
COPY database/ database/
RUN cd backend && composer dump-autoload --optimize --no-dev --no-interaction

# Built React files go next to index.php, so Apache serves them directly.
COPY --from=frontend /app/dist/ backend/public/

ENV APACHE_DOCUMENT_ROOT=/var/www/medex/backend/public \
    FRONTEND_DIST_DIR=/var/www/medex/backend/public \
    APP_ENV=production
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
 && mkdir -p uploads \
 && chown -R www-data:www-data uploads \
 && { echo 'upload_max_filesize=16M'; echo 'post_max_size=20M'; echo 'memory_limit=256M'; echo 'expose_php=Off'; } > /usr/local/etc/php/conf.d/medex.ini

# Sevalla (and most platforms) tell the container which port to listen on via $PORT.
CMD ["sh", "-c", "sed -i \"s/Listen 80$/Listen ${PORT:-8080}/\" /etc/apache2/ports.conf && sed -i \"s/:80>/:${PORT:-8080}>/\" /etc/apache2/sites-available/000-default.conf && exec apache2-foreground"]
