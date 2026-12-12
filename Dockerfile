# Proofhound in one container: Apache + PHP for the site, the MCP server and the Telegram webhook, plus the agent loop,
# started by deploy/railway/start.sh. Made for Railway (one service, one volume at /app/data); works on any Docker host:
#   docker build -t proofhound . && docker run -p 8080:8080 -v proofhound-data:/app/data --env-file .env proofhound
FROM php:8.3-apache

# The official image already has curl, mbstring, openssl, pdo_sqlite and sodium; gmp is added for Solana addresses (PDAs).
ENV APACHE_DOCUMENT_ROOT=/app/public
RUN set -eux; \
    apt-get update; apt-get install -y --no-install-recommends libgmp-dev xz-utils libstdc++6; \
    docker-php-ext-install gmp; \
    rm -rf /var/lib/apt/lists/*; \
    sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf; \
    sed -ri -e 's!/var/www/!/app/!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf; \
    a2dismod -f mpm_event mpm_worker || true; \
    a2enmod mpm_prefork rewrite headers deflate expires; \
    printf '<Directory /app/public>\n    Options -Indexes +FollowSymLinks\n    AllowOverride All\n    Require all granted\n</Directory>\n' > /etc/apache2/conf-available/proofhound.conf; \
    printf 'ServerName localhost\nServerTokens Prod\nServerSignature Off\n<IfModule mpm_prefork_module>\n    StartServers 2\n    MinSpareServers 1\n    MaxSpareServers 3\n    MaxRequestWorkers 8\n    MaxConnectionsPerChild 300\n</IfModule>\n' > /etc/apache2/conf-available/proofhound-tuning.conf; \
    printf 'SetEnvIf Remote_Addr "^::1$" dontlog\nSetEnvIf Remote_Addr "^127\\.0\\.0\\.1$" dontlog\n' >> /etc/apache2/conf-available/proofhound-tuning.conf; \
    a2enconf proofhound proofhound-tuning; \
    sed -ri 's#(CustomLog .*access\.log combined)$#\1 env=!dontlog#' /etc/apache2/sites-available/000-default.conf; \
    printf 'expose_php = Off\nmemory_limit = 256M\nmax_execution_time = 300\ndisplay_errors = Off\nlog_errors = On\n' > /usr/local/etc/php/conf.d/proofhound.ini

# Node 22 for the real-time worker (bin/stream.mjs, the CoinGecko WebSocket): only the binary from the official image.
COPY --from=node:22-bookworm-slim /usr/local/bin/node /usr/local/bin/node

COPY . /app
RUN set -eux; node --version; mkdir -p /app/data; chown -R www-data:www-data /app/data; chmod +x /app/deploy/railway/start.sh

EXPOSE 8080
CMD ["/app/deploy/railway/start.sh"]
