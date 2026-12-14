FROM composer:2 AS composer

FROM php:8.4-cli AS php-base
RUN apt-get update \
    && apt-get install -y --no-install-recommends libzip-dev \
    && docker-php-ext-install zip \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /app/php

FROM php-base AS php-deps
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY php/composer.json php/composer.lock ./
RUN composer install --no-dev --prefer-dist --no-plugins --no-scripts --no-interaction --no-progress \
    && composer check-platform-reqs --no-dev

FROM php-base AS php
COPY --from=php-deps /app/php/vendor ./vendor
COPY php/src/ ./src/
COPY php/ExportCommand.php php/export.php ./
ENV OMNIDESK_OUTPUT=/exports TMPDIR=/exports
USER 1000:1000
ENTRYPOINT ["php", "/app/php/export.php"]
CMD ["--help"]

FROM php AS php-dev
ENV TMPDIR=/tmp
COPY php/tests/smoke.php ./tests/
ENTRYPOINT ["php"]
CMD ["tests/smoke.php"]

FROM golang:1.26-alpine AS go-dev
WORKDIR /app/go
COPY go/go.mod go/go.sum ./
RUN go mod download && go mod verify
COPY go/*.go go/fields.md ./
CMD ["go", "test", "./..."]

FROM go-dev AS go-build
RUN CGO_ENABLED=0 go build -mod=readonly -trimpath -o /out/omnidesk-export .

FROM php-dev AS contract
USER root
RUN apt-get update \
    && apt-get install -y --no-install-recommends python3 openssl \
    && rm -rf /var/lib/apt/lists/*
COPY --from=go-build /out/omnidesk-export /usr/local/bin/omnidesk-export
COPY tests/contract.py /app/tests/
ENV OMNIDESK_TEST_GO_BIN=/usr/local/bin/omnidesk-export
USER 1000:1000
ENTRYPOINT ["python3", "-u", "/app/tests/contract.py"]

FROM scratch AS go
COPY --from=go-build /etc/ssl/certs/ca-certificates.crt /etc/ssl/certs/
COPY --from=go-build /out/omnidesk-export /usr/local/bin/omnidesk-export
ENV OMNIDESK_OUTPUT=/exports
USER 1000:1000
ENTRYPOINT ["/usr/local/bin/omnidesk-export"]
CMD ["--help"]
