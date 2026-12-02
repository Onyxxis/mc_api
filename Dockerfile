FROM dunglas/frankenphp:php8.3

# Installer les extensions PHP nécessaires (ajuster selon votre projet, ex: pdo_mysql, pdo_pgsql)
RUN install-php-extensions pdo_mysql opcache
# Ajoutez bcmath et gd aux extensions installées
RUN install-php-extensions pdo_mysql opcache bcmath gd


# Copier Composer et installer les dépendances (utiliser le cache layer)
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist

# Copier le reste du code
COPY . .
RUN composer dump-autoload --optimize

# Définir les permissions (Vercel a besoin des droits d'écriture)
RUN chown -R www-data:www-data storage bootstrap/cache

# Exposer le port (Vercel utilisera la variable d'environnement PORT)
EXPOSE 80