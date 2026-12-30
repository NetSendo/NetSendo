FROM php:8.6-fpm

# Install system dependencies
RUN apt-get update && apt-get install -y \
    git \
    curl \
    libpng-dev \
    libjpeg62-turbo-dev \
    libwebp-dev \
    libonig-dev \
    libxml2-dev \
    zip \
    unzip \
    libzip-dev \
    libicu-dev \
    default-mysql-client \
    rsync \
    poppler-utils

# Clear cache
RUN apt-get clean && rm -rf /var/lib/apt/lists/*

# Install PHP extensions
# Without these GD reads neither JPEG nor WebP
RUN docker-php-ext-configure gd --with-jpeg --with-webp
RUN docker-php-ext-install pdo_mysql mbstring exif pcntl bcmath gd intl zip

# Install Redis extension
RUN pecl install redis && docker-php-ext-enable redis

# Get latest Composer
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

# Install Node.js
RUN curl -fsSL https://deb.nodesource.com/setup_24.x | bash - \
    && apt-get install -y nodejs

# Set working directory
WORKDIR /var/www

# Create system user to run Composer and Artisan Commands
RUN useradd -G www-data,root -u 1000 -d /home/dev dev
RUN mkdir -p /home/dev/.composer && \
    chown -R dev:dev /home/dev

# Copy entrypoint script (path relative to build context, which is repo root)
COPY docker/php/docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

# Copy application source code (path relative to build context)
COPY --chown=dev:www-data src/ /var/www/

# Install Composer dependencies (as root for proper permissions, then fix ownership)
USER root
RUN cd /var/www && composer install --no-dev --optimize-autoloader --no-interaction

# Build frontend assets
RUN cd /var/www && npm ci && npm run build && rm -rf node_modules

# Scripts, styles and the other text assets also get a .gz twin. The bundled nginx serves it
# as is (gzip_static), so they travel compressed even where no proxy compresses them.
RUN find /var/www/public/build -type f \( -name '*.js' -o -name '*.css' -o -name '*.json' -o -name '*.svg' \) -size +1k -exec gzip -9 -k {} +

# =============================================================================
# CONNECTOR TOOL ENGINE
# =============================================================================
# The connector (remote MCP endpoint, /mcp) runs the tools of the MCP client
# package with Node.js: App\Services\Connector\NodeToolEngine starts
# /opt/netsendo-mcp/dist/bridge.js for each tool call. Built from mcp/ so the
# image always carries the tools of its own commit; only runtime dependencies stay.
COPY mcp/package.json mcp/package-lock.json mcp/tsconfig.json /opt/netsendo-mcp/
COPY mcp/src /opt/netsendo-mcp/src
RUN cd /opt/netsendo-mcp \
    && npm ci \
    && npm run build \
    && npm prune --omit=dev \
    && rm -rf src tsconfig.json /root/.npm

# =============================================================================
# CREATE BACKUP OF PUBLIC DIRECTORY FOR PRODUCTION SYNC
# =============================================================================
# This backup is used by docker-entrypoint.sh to sync files to the shared volume.
# This ensures that `docker compose pull && up` correctly updates static files.
RUN cp -r /var/www/public /var/www/public.dist

# =============================================================================
# MYSQL CLIENT SSL CONFIGURATION (GitHub #11)
# =============================================================================
# MySQL 8.0 generates self-signed SSL certificates by default.
# The MariaDB client (default-mysql-client) rejects these during mysqldump,
# causing "TLS/SSL error: self-signed certificate in certificate chain".
# Disabling SSL for the client is safe for internal Docker network connections.
RUN printf '[client]\nssl=0\n' > /etc/my.cnf

# Set proper permissions
RUN chown -R dev:www-data /var/www \
    && chmod -R 755 /var/www/storage \
    && chmod -R 755 /var/www/bootstrap/cache

# Ensure backup temp directory exists with correct permissions (GitHub #11)
RUN mkdir -p /var/www/storage/app/backup-temp \
    && chown dev:www-data /var/www/storage/app/backup-temp \
    && chmod 775 /var/www/storage/app/backup-temp

# NMI: the logins of the NetSendo MTA are written here, on a volume shared with the
# nmi-mta container (docker-compose.yml: nmi-auth). The directory must exist in the image
# so that the new volume takes over its ownership.
RUN mkdir -p /var/www/storage/app/nmi-mta \
    && chown dev:www-data /var/www/storage/app/nmi-mta \
    && chmod 755 /var/www/storage/app/nmi-mta

USER dev

ENTRYPOINT ["docker-entrypoint.sh"]
