# PHP test-runner image for the docker-compose harness.
#
# Supply-chain pinned (security-review-noted): the base image is referenced
# BY DIGEST (not a floating tag), and composer is the VERSIONED phar
# downloaded over an immutable URL with its published SHA-256 verified —
# the earlier `curl installer | php` + pinned-checksum approach broke on the
# first composer release (rotation, round-4 gate); the versioned phar cannot
# rotate. CI passes PHP_IMAGE to switch lanes (8.4 / 8.5).
ARG PHP_IMAGE=php:8.4-cli@sha256:d63e8b80cd4c6cfd01cfa7c910522e299cdc7ca1a2b6d6563db48df3c17e6c55
FROM ${PHP_IMAGE}

WORKDIR /repo

RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip git \
    && rm -rf /var/lib/apt/lists/* \
    && curl -sS https://getcomposer.org/download/2.11.3/composer.phar -o /usr/local/bin/composer \
    && echo "04f8b003da4e3a2459056591fbfebd02b4dc3e5adeb158616b90cf55a65113ec  /usr/local/bin/composer" | sha256sum -c - \
    && chmod +x /usr/local/bin/composer

CMD ["sleep", "infinity"]
