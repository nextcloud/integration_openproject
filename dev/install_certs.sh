#!/bin/bash
# SPDX-FileCopyrightText: 2026 Jankari Tech Pvt. Ltd.
# SPDX-License-Identifier: AGPL-3.0-or-later

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
CERTS_DIR=$SCRIPT_DIR/certs

# install mkcert if not available
if ! command -v mkcert &> /dev/null; then
    sudo apt update && sudo apt install -y mkcert
fi

mkdir -p $CERTS_DIR

mkcert -install

if [ ! -f "$CERTS_DIR/rootCA.pem" ]; then
    MKCERT_DIR=$(mkcert -CAROOT)
    # copy root CA to certs directory
    cp "$MKCERT_DIR"/rootCA.pem $CERTS_DIR/
fi

# generate certs
if [ ! -f "$CERTS_DIR/ssl.crt" ] || [ ! -f "$CERTS_DIR/ssl.key" ]; then
    mkcert -cert-file $CERTS_DIR/ssl.crt -key-file $CERTS_DIR/ssl.key \
        nextcloud.local "*.nextcloud.local" \
        openproject.local "*.openproject.local" \
        keycloak.local "*.keycloak.local" \
        traefik.local "*.traefik.local"

    chmod 644 $CERTS_DIR/ssl.crt $CERTS_DIR/ssl.key $CERTS_DIR/rootCA.pem
    echo "Certificates generated successfully!"
else
    echo "Certificates already exist."
fi
