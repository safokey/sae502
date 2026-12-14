#!/usr/bin/env bash
# =============================================================================
# Installation et configuration automatique du serveur Web Nginx + PHP-FPM
# Portail de recrutement — NexaNet IT
# =============================================================================
# À exécuter sur le serveur web Nginx (10.43.5.200) après `git clone` :
#   sudo bash deploy/setup-web.sh
#
# Optionnel — surcharger le mot de passe BDD ou les IP :
#   DB_PASS="MonMotDePasseFort!" sudo -E bash deploy/setup-web.sh
# =============================================================================

set -euo pipefail

if [[ "${EUID}" -ne 0 ]]; then
    echo "[ERREUR] Ce script doit être exécuté avec sudo ou en tant que root." >&2
    exit 1
fi

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"

ENV_OVERRIDDEN=0
if [[ -n "${DB_HOST:-}" || -n "${DB_PORT:-}" || -n "${DB_NAME:-}" || -n "${DB_USER:-}" || -n "${DB_PASS:-}" ]]; then
    ENV_OVERRIDDEN=1
fi

WEB_IP="${WEB_IP:-10.43.5.200}"
DB_HOST="${DB_HOST:-10.42.5.207}"
DB_PORT="${DB_PORT:-3306}"
DB_NAME="${DB_NAME:-nexanet_recrutement}"
DB_USER="${DB_USER:-nexanet_web}"
DB_PASS="${DB_PASS:-NexaDB_2026!}"

if [[ ! -f "${PROJECT_DIR}/index.php" || ! -f "${PROJECT_DIR}/config.php" ]]; then
    echo "[ERREUR] Dossier de projet invalide : ${PROJECT_DIR}" >&2
    exit 1
fi

echo "==================================================================="
echo " Configuration du serveur Web Nginx + PHP-FPM — NexaNet IT"
echo "   - Dossier projet : ${PROJECT_DIR}"
echo "   - IP serveur Web : ${WEB_IP}"
echo "   - IP serveur BDD : ${DB_HOST}:${DB_PORT} (${DB_NAME})"
echo "==================================================================="

# 1. Installation des paquets nécessaires
echo "==> Vérification / installation de Nginx, PHP-FPM, PHP-CLI, php-mysql, php-mbstring..."
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get install -y nginx php-fpm php-cli php-mysql php-mbstring openssl mariadb-client

# 2. Détection automatique de la version PHP-FPM et du socket
PHP_VER=""
if [[ -d /etc/php ]]; then
    PHP_VER="$(find /etc/php -maxdepth 2 -type d -name fpm 2>/dev/null | sed -E 's|^/etc/php/([^/]+)/fpm$|\1|' | sort -V | tail -n 1)"
fi

if [[ -z "${PHP_VER}" ]]; then
    echo "[ERREUR] Impossible de détecter la version de PHP-FPM dans /etc/php/." >&2
    exit 1
fi

PHP_FPM_SERVICE="php${PHP_VER}-fpm"
PHP_SOCK="/run/php/php${PHP_VER}-fpm.sock"
echo "==> Version PHP-FPM détectée : ${PHP_VER} (${PHP_SOCK})"

# 3. Relèvement des limites d'upload PHP-FPM (10M au lieu de 2M par défaut)
echo "==> Configuration des limites d'upload PHP-FPM (10M)..."
mkdir -p "/etc/php/${PHP_VER}/fpm/conf.d"
cp "${SCRIPT_DIR}/php-uploads.ini" "/etc/php/${PHP_VER}/fpm/conf.d/99-nexanet-uploads.ini"
chmod 644 "/etc/php/${PHP_VER}/fpm/conf.d/99-nexanet-uploads.ini"

systemctl enable "${PHP_FPM_SERVICE}" >/dev/null 2>&1 || true
systemctl restart "${PHP_FPM_SERVICE}"

if [[ ! -S "${PHP_SOCK}" ]]; then
    FOUND_SOCK="$(find /run/php -maxdepth 1 -name 'php*-fpm.sock' 2>/dev/null | sort -V | tail -n 1 || true)"
    if [[ -n "${FOUND_SOCK}" ]]; then
        PHP_SOCK="${FOUND_SOCK}"
    else
        echo "[ERREUR] Socket PHP-FPM introuvable dans /run/php/." >&2
        exit 1
    fi
fi

# 4. Génération du fichier .env (si absent ou si surchargé par variable d'environnement)
ENV_FILE="${PROJECT_DIR}/.env"
if [[ ! -f "${ENV_FILE}" || "${ENV_OVERRIDDEN}" == "1" ]]; then
    echo "==> Création du fichier ${ENV_FILE}..."
    cat > "${ENV_FILE}" <<EOF
DB_HOST=${DB_HOST}
DB_PORT=${DB_PORT}
DB_NAME=${DB_NAME}
DB_USER=${DB_USER}
DB_PASS=${DB_PASS}
DB_TIMEOUT=5
EOF
else
    echo "==> Fichier ${ENV_FILE} déjà présent (conservé tel quel)."
fi

chown root:www-data "${ENV_FILE}"
chmod 640 "${ENV_FILE}"

# 5. Génération du certificat TLS auto-signé (avec IP SAN 10.43.5.200) si absent
CERT_FILE="/etc/ssl/certs/nexanet-recrutement.crt"
KEY_FILE="/etc/ssl/private/nexanet-recrutement.key"

if [[ ! -f "${CERT_FILE}" || ! -f "${KEY_FILE}" ]]; then
    echo "==> Génération du certificat TLS auto-signé pour ${WEB_IP}..."
    mkdir -p /etc/ssl/certs /etc/ssl/private
    if ! openssl req -x509 -nodes -days 365 -newkey rsa:2048 \
        -keyout "${KEY_FILE}" \
        -out "${CERT_FILE}" \
        -subj "/CN=${WEB_IP}" \
        -addext "subjectAltName=IP:${WEB_IP},DNS:recrutement.nexanet-it.local" 2>/dev/null; then
        openssl req -x509 -nodes -days 365 -newkey rsa:2048 \
            -keyout "${KEY_FILE}" \
            -out "${CERT_FILE}" \
            -subj "/CN=${WEB_IP}"
    fi
    chmod 644 "${CERT_FILE}"
    chmod 600 "${KEY_FILE}"
else
    echo "==> Certificat TLS déjà présent (${CERT_FILE})."
fi

# 6. Déploiement du VirtualHost Nginx (gestion sites-available ou conf.d + IPv4 seul)
if [[ -d /etc/nginx/sites-available && -d /etc/nginx/sites-enabled ]]; then
    NGINX_TARGET="/etc/nginx/sites-available/nexanet-recrutement"
    NGINX_USE_SITES=1
else
    NGINX_TARGET="/etc/nginx/conf.d/nexanet-recrutement.conf"
    NGINX_USE_SITES=0
fi

echo "==> Déploiement de la configuration Nginx (${NGINX_TARGET})..."
sed \
    -e "s|root /var/www/nexanet-recrutement;|root ${PROJECT_DIR};|g" \
    -e "s|unix:/run/php/php8.3-fpm.sock;|unix:${PHP_SOCK};|g" \
    -e "s|10\.43\.5\.200|${WEB_IP}|g" \
    "${SCRIPT_DIR}/nginx.conf" > "${NGINX_TARGET}"

# Si IPv6 est désactivé sur la VM, retirer les directives `listen [::]:`
if [[ ! -f /proc/net/if_inet6 ]] || ! grep -q . /proc/net/if_inet6 2>/dev/null; then
    echo "==> IPv6 désactivé sur cette machine : suppression des directives listen [::]..."
    sed -i '/listen \[::\]/d' "${NGINX_TARGET}"
fi

# Compatibilité si snippets/fastcgi-php.conf n'existe pas (dépôt nginx.org officiel)
if [[ ! -f /etc/nginx/snippets/fastcgi-php.conf ]]; then
    echo "==> Adaptation FastCGI (snippets/fastcgi-php.conf absent)..."
    sed -i 's|include snippets/fastcgi-php.conf;|try_files $uri =404;\n        include fastcgi_params;|g' "${NGINX_TARGET}"
fi

if [[ "${NGINX_USE_SITES}" == "1" ]]; then
    if [[ -L /etc/nginx/sites-enabled/default || -f /etc/nginx/sites-enabled/default ]]; then
        echo "==> Désactivation du site Nginx 'default'..."
        rm -f /etc/nginx/sites-enabled/default
    fi
    ln -sfn "${NGINX_TARGET}" /etc/nginx/sites-enabled/nexanet-recrutement
else
    if [[ -f /etc/nginx/conf.d/default.conf ]]; then
        mv /etc/nginx/conf.d/default.conf /etc/nginx/conf.d/default.conf.disabled
    fi
fi

# 7. Permissions applicatives
bash "${SCRIPT_DIR}/setup-permissions.sh" "${PROJECT_DIR}"

# Vérification de la traversée par www-data (si cloné dans /root ou /home privé)
if ! su -s /bin/sh www-data -c "test -r '${PROJECT_DIR}/index.php'" 2>/dev/null; then
    echo "[ATTENTION] L'utilisateur www-data ne peut pas lire ${PROJECT_DIR}/index.php !" >&2
    echo "            Assurez-vous d'avoir cloné le dépôt dans /var/www/nexanet-recrutement" >&2
    echo "            (et non dans /root ou un dossier /home en mode 700)." >&2
fi

# 8. Validation et rechargement Nginx
echo "==> Test et rechargement de Nginx..."
nginx -t
systemctl enable nginx >/dev/null 2>&1 || true
systemctl restart nginx

# 9. Ouverture HTTP/HTTPS sur UFW si actif
if command -v ufw >/dev/null 2>&1 && ufw status | grep -q "Status: active"; then
    echo "==> Règles UFW : autorisation HTTP (80) et HTTPS (443)..."
    ufw allow 80/tcp
    ufw allow 443/tcp
fi

# 10. Test de connexion vers la BDD du LAN + import des 3 candidatures de démo
echo ""
echo "==> Test de connexion vers la base de données LAN (${DB_HOST}:${DB_PORT})..."
if php "${PROJECT_DIR}/deploy/seed-demo-data.php"; then
    echo "[OK] Connexion BDD LAN validée et données initiales synchronisées."
else
    echo ""
    echo "[INFO] La base de données ${DB_HOST}:${DB_PORT} n'est pas encore joignable."
    echo "       Une fois 'sudo bash deploy/setup-db.sh' exécuté sur ${DB_HOST}"
    echo "       et le flux TCP 3306 ouvert sur le pare-feu, lancez simplement :"
    echo "         sudo php ${PROJECT_DIR}/deploy/seed-demo-data.php"
fi

echo ""
echo "==================================================================="
echo " [OK] Serveur Web Nginx configuré !"
echo "   - Portail public   : https://${WEB_IP}/"
echo "   - Espace recruteur : https://${WEB_IP}/admin.php"
echo "   - Fichier env      : ${ENV_FILE}"
echo "==================================================================="
