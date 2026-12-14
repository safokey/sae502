#!/usr/bin/env bash
# =============================================================================
# Script de configuration des permissions pour déploiement Ubuntu + Nginx/PHP-FPM
# =============================================================================
# Usage :
#   sudo bash deploy/setup-permissions.sh
#   ou
#   sudo bash deploy/setup-permissions.sh /var/www/nexanet-recrutement
# =============================================================================

set -euo pipefail

if [[ "${EUID}" -ne 0 ]]; then
    echo "[ERREUR] Ce script doit être exécuté avec sudo ou en tant que root." >&2
    exit 1
fi

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_DIR="${1:-$(cd "${SCRIPT_DIR}/.." && pwd)}"
WEB_USER="${WEB_USER:-www-data}"
WEB_GROUP="${WEB_GROUP:-www-data}"

if [[ ! -f "${PROJECT_DIR}/index.php" || ! -f "${PROJECT_DIR}/config.php" ]]; then
    echo "[ERREUR] Dossier de projet invalide : ${PROJECT_DIR}" >&2
    exit 1
fi

echo "==> Application des permissions dans : ${PROJECT_DIR}"

# Permissions lecture seule sur le code applicatif
chmod 755 "${PROJECT_DIR}"
chmod 644 "${PROJECT_DIR}/index.php" "${PROJECT_DIR}/admin.php" "${PROJECT_DIR}/config.php"

if [[ -d "${PROJECT_DIR}/assets" ]]; then
    find "${PROJECT_DIR}/assets" -type d -exec chmod 755 {} +
    find "${PROJECT_DIR}/assets" -type f -exec chmod 644 {} +
fi

# Protection du fichier .env (lisible uniquement par root et www-data)
if [[ -f "${PROJECT_DIR}/.env" ]]; then
    chown "root:${WEB_GROUP}" "${PROJECT_DIR}/.env"
    chmod 640 "${PROJECT_DIR}/.env"
fi

# Scripts de déploiement exécutables
if [[ -d "${PROJECT_DIR}/deploy" ]]; then
    chmod 755 "${PROJECT_DIR}/deploy"
    chmod +x "${PROJECT_DIR}/deploy/"*.sh "${PROJECT_DIR}/deploy/seed-demo-data.php" 2>/dev/null || true
fi

# Dossiers data/ et uploads/ (données de démo uniquement ; le runtime écrit en BDD LAN)
for dir in data uploads; do
    if [[ -d "${PROJECT_DIR}/${dir}" ]]; then
        chown -R "${WEB_USER}:${WEB_GROUP}" "${PROJECT_DIR}/${dir}"
        chmod 750 "${PROJECT_DIR}/${dir}"
        find "${PROJECT_DIR}/${dir}" -type f -exec chmod 640 {} +
    fi
done

echo "[OK] Permissions appliquées avec succès."
