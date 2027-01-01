#!/bin/bash
# SPDX-FileCopyrightText: 2025 Jankari Tech Pvt. Ltd.
# SPDX-License-Identifier: AGPL-3.0-or-later

set -e

echo "-----------------------------------------------------------"
echo "[INFO] Installing CA certificates..."
echo "-----------------------------------------------------------"

CERTS_DIR="/certs"

if [ -d "$CERTS_DIR" ]; then
    echo "[INFO] Linking root CA certificate..."
    cp "$CERTS_DIR"/rootCA.pem /usr/local/share/ca-certificates/mkcert-RootCA.crt
    update-ca-certificates
fi

# fix custom_apps permissions
chown www-data custom_apps
find ./custom_apps -mindepth 1 -path ./custom_apps/integration_openproject -prune -o -exec chown www-data {} \;
