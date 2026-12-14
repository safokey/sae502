#!/usr/bin/env bash
# =============================================================================
# Installation et configuration automatique du serveur MariaDB (LAN)
# Portail de recrutement — NexaNet IT
# =============================================================================
# À exécuter sur le serveur de base de données (10.42.5.207) :
#   sudo bash deploy/setup-db.sh
#
# Optionnel — surcharger le mot de passe ou les IP :
#   DB_PASS="MonMotDePasseFort!" sudo -E bash deploy/setup-db.sh
# =============================================================================

set -euo pipefail

if [[ "${EUID}" -ne 0 ]]; then
    echo "[ERREUR] Ce script doit être exécuté avec sudo ou en tant que root." >&2
    exit 1
fi

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

DB_HOST="${DB_HOST:-10.42.5.207}"
WEB_IP="${WEB_IP:-10.43.5.200}"
DB_NAME="${DB_NAME:-nexanet_recrutement}"
DB_USER="${DB_USER:-nexanet_web}"
DB_PASS="${DB_PASS:-NexaDB_2026!}"

echo "==================================================================="
echo " Configuration du serveur MariaDB (LAN) — NexaNet IT"
echo "   - IP écoute BDD : ${DB_HOST}:3306"
echo "   - IP serveur Web: ${WEB_IP}"
echo "   - Base          : ${DB_NAME}"
echo "   - Utilisateur   : ${DB_USER}@${WEB_IP}"
echo "==================================================================="

# 1. Installation de mariadb-server si aucun démon serveur SQL n'est installé
if ! command -v mariadbd >/dev/null 2>&1 && ! command -v mysqld >/dev/null 2>&1; then
    echo "==> Installation de mariadb-server..."
    export DEBIAN_FRONTEND=noninteractive
    apt-get update -qq
    apt-get install -y mariadb-server
else
    echo "==> Serveur MariaDB / MySQL déjà installé."
fi

SQL_BIN="mariadb"
if ! command -v mariadb >/dev/null 2>&1; then
    SQL_BIN="mysql"
fi

# Détection du dossier de configuration et du service systemd (MariaDB vs MySQL)
if [[ -d /etc/mysql/mariadb.conf.d ]]; then
    SQL_CONF_DIR="/etc/mysql/mariadb.conf.d"
    SQL_SERVICE="mariadb"
elif [[ -d /etc/mysql/mysql.conf.d ]]; then
    SQL_CONF_DIR="/etc/mysql/mysql.conf.d"
    SQL_SERVICE="mysql"
else
    SQL_CONF_DIR="/etc/mysql/mariadb.conf.d"
    SQL_SERVICE="mariadb"
    mkdir -p "${SQL_CONF_DIR}"
fi

# Vérification informative de l'IP locale
if command -v ip >/dev/null 2>&1 && [[ "${DB_HOST}" != "0.0.0.0" && "${DB_HOST}" != "127.0.0.1" ]]; then
    if ! ip -4 addr show | grep -qF "${DB_HOST}"; then
        echo "[ATTENTION] L'adresse ${DB_HOST} n'a pas été détectée sur les interfaces locales." >&2
        echo "            Si MariaDB échoue au redémarrage, vérifiez l'IP de cette machine (ip a)." >&2
    fi
fi

# 2. Configuration de l'écoute sur le LAN (10.42.5.207) + max_allowed_packet
SQL_DROPIN="${SQL_CONF_DIR}/99-nexanet-lan.cnf"
echo "==> Déploiement de ${SQL_DROPIN}..."
sed "s|bind-address.*=.*|bind-address       = ${DB_HOST}|" \
    "${SCRIPT_DIR}/mariadb-lan.cnf" > "${SQL_DROPIN}"
chmod 644 "${SQL_DROPIN}"

echo "==> Activation et redémarrage du service ${SQL_SERVICE}..."
systemctl enable "${SQL_SERVICE}" >/dev/null 2>&1 || true
systemctl restart "${SQL_SERVICE}"

# 3. Création de la base et des tables depuis deploy/init-db.sql
echo "==> Initialisation de la base et des tables (${SCRIPT_DIR}/init-db.sql)..."
"${SQL_BIN}" < "${SCRIPT_DIR}/init-db.sql"

# 4. Application de l'utilisateur SQL avec l'IP et le mot de passe configurés
DB_PASS_ESCAPED="${DB_PASS//\\/\\\\}"
DB_PASS_ESCAPED="${DB_PASS_ESCAPED//\'/\'\'}"
echo "==> Configuration de l'utilisateur '${DB_USER}'@'${WEB_IP}'..."
"${SQL_BIN}" <<SQL
CREATE USER IF NOT EXISTS '${DB_USER}'@'${WEB_IP}' IDENTIFIED BY '${DB_PASS_ESCAPED}';
ALTER USER '${DB_USER}'@'${WEB_IP}' IDENTIFIED BY '${DB_PASS_ESCAPED}';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${DB_NAME}\`.* TO '${DB_USER}'@'${WEB_IP}';
FLUSH PRIVILEGES;
SQL

# 5. Ouverture du pare-feu local UFW si actif
if command -v ufw >/dev/null 2>&1 && ufw status | grep -q "Status: active"; then
    echo "==> Règle UFW : autorisation TCP 3306 depuis ${WEB_IP} uniquement..."
    ufw allow from "${WEB_IP}" to any port 3306 proto tcp
fi

echo ""
echo "[OK] Serveur ${SQL_SERVICE} prêt !"
echo "     Écoute réseau :"
ss -tlnp 2>/dev/null | grep ":3306 " || true
echo ""
echo "     Tables créées dans ${DB_NAME} :"
"${SQL_BIN}" -e "SHOW TABLES FROM \`${DB_NAME}\`;"
echo ""
echo "     Pensez à vérifier sur votre pare-feu réseau (DMZ -> LAN) que le flux"
echo "     ${WEB_IP} -> ${DB_HOST} (TCP 3306) est bien autorisé."
