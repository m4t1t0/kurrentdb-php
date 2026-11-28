# PHP test-runner image for the docker-compose harness.
#
# Supply-chain pinned (security-review-noted): the base image is referenced
# BY DIGEST (not a floating tag), and the composer installer is verified
# against the checksum published at composer.github.io/installer.sig before
# it executes. CI passes PHP_IMAGE to switch lanes (8.4 / 8.5).
ARG PHP_IMAGE=php:8.4-cli@sha256:d63e8b80cd4c6cfd01cfa7c910522e299cdc7ca1a2b6d6563db48df3c17e6c55
FROM ${PHP_IMAGE}

WORKDIR /repo

RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip git \
    && rm -rf /var/lib/apt/lists/* \
    && curl -sS https://getcomposer.org/installer -o /tmp/composer-setup.php \
    && echo "c8b085408188070d5f52bcfe4ecfbee5f727afa458b2573b8eaaf77b3419b0bf2768dc67c86944da1544f06fa544fd47  /tmp/composer-setup.php" | sha384sum -c - \
    && php /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer \
    && rm /tmp/composer-setup.php

CMD ["sleep", "infinity"]
