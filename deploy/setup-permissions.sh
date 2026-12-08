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

# Création des dossiers de stockage si absents
mkdir -p "${PROJECT_DIR}/data" "${PROJECT_DIR}/uploads"

# Permissions lecture seule par défaut sur le code applicatif
chmod 755 "${PROJECT_DIR}"
chmod 644 "${PROJECT_DIR}/index.php" "${PROJECT_DIR}/admin.php" "${PROJECT_DIR}/config.php"

if [[ -d "${PROJECT_DIR}/assets" ]]; then
    find "${PROJECT_DIR}/assets" -type d -exec chmod 755 {} +
    find "${PROJECT_DIR}/assets" -type f -exec chmod 644 {} +
fi

# Attribution du propriétaire www-data:www-data sur data/ et uploads/
chown -R "${WEB_USER}:${WEB_GROUP}" "${PROJECT_DIR}/data" "${PROJECT_DIR}/uploads"

# Droits d'écriture pour PHP-FPM (www-data) sur data/ et uploads/
chmod 770 "${PROJECT_DIR}/data" "${PROJECT_DIR}/uploads"
find "${PROJECT_DIR}/data" -type f -exec chmod 660 {} +
find "${PROJECT_DIR}/uploads" -type f -exec chmod 660 {} +

echo "[OK] Permissions appliquées avec succès :"
echo "     - data/    -> ${WEB_USER}:${WEB_GROUP} (dossier 770, fichiers 660)"
echo "     - uploads/ -> ${WEB_USER}:${WEB_GROUP} (dossier 770, fichiers 660)"
