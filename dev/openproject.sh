#!/bin/bash
# SPDX-FileCopyrightText: 2025 Jankari Tech Pvt. Ltd.
# SPDX-License-Identifier: AGPL-3.0-or-later

CERTS_DIR="/certs"

if [ -d "$CERTS_DIR" ]; then
    echo "[INFO] Linking root CA certificate..."
    cp "$CERTS_DIR"/rootCA.pem /usr/local/share/ca-certificates/mkcert-RootCA.crt
    update-ca-certificates
fi

./docker/prod/entrypoint.sh ./docker/prod/supervisord
