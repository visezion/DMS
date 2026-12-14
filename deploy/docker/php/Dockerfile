# syntax=docker/dockerfile:1
# Stage 1: build frontend assets.
FROM node:20-alpine AS assets
WORKDIR /app
COPY backend/package.json backend/package-lock.json ./
RUN npm ci
COPY backend/ ./
RUN npm run build

# Stage 2: PHP runtime (target app). Source, vendor/ and built assets are baked in; no bind mounts needed in production.
FROM php:8.2-fpm-alpine AS app

ARG DOTNET_CHANNEL=8.0

# Group Policy (Samba AD): DMS runs samba-tool against the domain controller (LDAP 389 and SMB 445 to the DC). apk picks
# the package that provides the program; the build fails here if it does not work.
RUN apk add --no-cache 'cmd:samba-tool' \
    && samba-tool --version \
    && samba-tool gpo --help > /dev/null

# Imaging: wimlib-imagex looks inside uploaded Windows images (generalized state, DMS agent present, boot signer).
# Samba's net prepares the offline domain join of re-imaged PCs ("net offlinejoin provision") on the local samba-tool channel.
RUN apk add --no-cache wimlib 'cmd:net' \
    && wimlib-imagex --version > /dev/null \
    && command -v net > /dev/null

# Printing: smbclient lists the shared printers of a Windows or Samba print server ("smbclient -g -L host"; its -g output names the
# type of every share, so printers can be told from disks). Read only. The build fails here if it does not work.
RUN apk add --no-cache 'cmd:smbclient' \
    && smbclient --version > /dev/null \
    && command -v smbclient > /dev/null
# Agent code signing: osslsigncode signs the DMS programs of every agent this server builds (Authenticode, with the server's own
# certificate; docs/strategy/SETUP_AND_PKI.md). GPL, used as a separate program and not linked, like the Samba tools above.
# The build fails here if it does not work.
RUN apk add --no-cache 'cmd:osslsigncode' \
    && osslsigncode --version > /dev/null \
    && command -v osslsigncode > /dev/null
COPY deploy/docker/php/conf.d/dms.ini /usr/local/etc/php/conf.d/zz-dms.ini

RUN apk add --no-cache \
    bash \
    ca-certificates \
    curl \
    git \
    python3 \
    py3-pip \
    icu-dev \
    oniguruma-dev \
    libzip-dev \
    postgresql-dev \
    postgresql-client \
    mysql-client \
    openldap-dev \
    $PHPIZE_DEPS \
    && docker-php-ext-install pdo pdo_mysql pdo_pgsql intl bcmath opcache ldap zip \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && ln -sf /usr/bin/python3 /usr/bin/python \
    && python3 -m venv /opt/agent-backend-venv \
    && /opt/agent-backend-venv/bin/pip install --no-cache-dir --upgrade pip \
    && /opt/agent-backend-venv/bin/pip install --no-cache-dir fastapi uvicorn \
    && curl -fsSL https://dot.net/v1/dotnet-install.sh -o /tmp/dotnet-install.sh \
    && chmod +x /tmp/dotnet-install.sh \
    && /tmp/dotnet-install.sh --channel "${DOTNET_CHANNEL}" --install-dir /usr/share/dotnet \
    && ln -sf /usr/share/dotnet/dotnet /usr/bin/dotnet \
    && rm -f /tmp/dotnet-install.sh

ENV DOTNET_ROOT=/usr/share/dotnet
ENV PATH="/usr/share/dotnet:${PATH}"

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Application code, agent/engine sources (used by the in-app agent builder until builds move to CI) and dependencies.
COPY backend/composer.json backend/composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-scripts --no-autoloader
COPY backend/ /var/www/html/
COPY --from=assets /app/public/build /var/www/html/public/build
COPY agent/ /var/www/agent/
COPY freeze/ /var/www/freeze/
# Operator docs embedded on /admin/docs (read from ../docs next to the backend).
COPY docs/ /var/www/docs/
RUN composer dump-autoload --no-dev --optimize --no-scripts --no-interaction     && mkdir -p /var/www/agent/dist /var/www/html/storage /var/www/html/bootstrap/cache     && chown -R 82:82 /var/www/html/bootstrap/cache /var/www/agent

# Builds the configuration cache before php-fpm takes requests (see the script). Other commands pass straight through.
COPY deploy/docker/php/app-entrypoint.sh /usr/local/bin/dms-app-entrypoint
RUN chmod 755 /usr/local/bin/dms-app-entrypoint && sh -n /usr/local/bin/dms-app-entrypoint
ENTRYPOINT ["dms-app-entrypoint"]
CMD ["php-fpm"]

# Stage 3: web server (target web) serving only the static public/ directory.
FROM nginx:1.27-alpine AS web
COPY deploy/docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY --from=app /var/www/html/public /var/www/html/public
