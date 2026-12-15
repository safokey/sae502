#!/usr/bin/env bash
# ============================================================================
# Export automatique des CV depuis MariaDB vers un dossier local (10.42.5.207)
# Portail de recrutement — NexaNet IT
# ============================================================================
# Lit les candidatures stockées dans `nexanet_recrutement.candidatures` et
# enregistre chaque fichier (`cv_content`) dans un dossier local sur le
# serveur BDD (par défaut : /srv/nexanet-cv) sans les exécuter.
#
# Usage :
#   sudo bash deploy/export-cv.sh            # Export ponctuel immédiat
#   sudo bash deploy/export-cv.sh --install  # Installe le timer auto (30s) + exporte
#   sudo bash deploy/export-cv.sh --prune    # Supprime aussi les fichiers absents de la BDD
# ============================================================================

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCRIPT_PATH="${SCRIPT_DIR}/$(basename "${BASH_SOURCE[0]}")"

EXPORT_DIR="${CV_EXPORT_DIR:-/srv/nexanet-cv}"
DB_NAME="${DB_NAME:-nexanet_recrutement}"
DB_HOST="${DB_HOST:-}"
DB_PORT="${DB_PORT:-3306}"
DB_USER="${DB_USER:-}"
DB_PASS="${DB_PASS:-}"
DB_SOCKET="${DB_SOCKET:-}"
EXPORT_INTERVAL_SEC="${EXPORT_INTERVAL_SEC:-30}"

MODE="run"
PRUNE=0

for arg in "$@"; do
    case "${arg}" in
        --install)
            MODE="install"
            ;;
        --uninstall)
            MODE="uninstall"
            ;;
        --prune)
            PRUNE=1
            ;;
        -h|--help)
            echo "Usage: sudo bash $0 [--install | --uninstall] [--prune]"
            echo "Variables d'environnement optionnelles :"
            echo "  CV_EXPORT_DIR=/srv/nexanet-cv  DB_NAME=nexanet_recrutement"
            echo "  DB_HOST=... DB_PORT=3306 DB_USER=... DB_PASS=... DB_SOCKET=..."
            exit 0
            ;;
        *)
            echo "[ERREUR] Option inconnue : ${arg}" >&2
            exit 1
            ;;
    esac
done

require_root() {
    if [[ "${EUID}" -ne 0 ]]; then
        echo "[ERREUR] Cette action doit être exécutée avec sudo ou en tant que root." >&2
        exit 1
    fi
}

install_automation() {
    require_root
    mkdir -p "${EXPORT_DIR}"
    chmod 750 "${EXPORT_DIR}"

    local prune_flag=""
    if [[ "${PRUNE}" -eq 1 ]]; then
        prune_flag=" --prune"
    fi

    if [[ -d /run/systemd/system ]] && command -v systemctl >/dev/null 2>&1; then
        echo "==> Installation du service et timer systemd (toutes les ${EXPORT_INTERVAL_SEC}s)..."

        cat > /etc/systemd/system/nexanet-cv-export.service <<EOF
[Unit]
Description=Export des CV depuis MariaDB vers ${EXPORT_DIR} (NexaNet IT)
After=mariadb.service mysql.service

[Service]
Type=oneshot
Environment="CV_EXPORT_DIR=${EXPORT_DIR}"
Environment="DB_NAME=${DB_NAME}"
ExecStart=/bin/bash "${SCRIPT_PATH}"${prune_flag}
EOF

        cat > /etc/systemd/system/nexanet-cv-export.timer <<EOF
[Unit]
Description=Exécution périodique de l'export des CV NexaNet IT

[Timer]
OnBootSec=15s
OnUnitActiveSec=${EXPORT_INTERVAL_SEC}s
AccuracySec=5s
Unit=nexanet-cv-export.service

[Install]
WantedBy=timers.target
EOF

        systemctl daemon-reload
        systemctl enable --now nexanet-cv-export.timer
        echo "[OK] Timer systemd 'nexanet-cv-export.timer' activé (intervalle : ${EXPORT_INTERVAL_SEC}s)."
    else
        echo "==> systemd non détecté, installation d'une tâche cron (toutes les minutes)..."
        cat > /etc/cron.d/nexanet-cv-export <<EOF
* * * * * root CV_EXPORT_DIR="${EXPORT_DIR}" DB_NAME="${DB_NAME}" /bin/bash "${SCRIPT_PATH}"${prune_flag} >/var/log/nexanet-cv-export.log 2>&1
EOF
        chmod 644 /etc/cron.d/nexanet-cv-export
        echo "[OK] Tâche cron installée dans /etc/cron.d/nexanet-cv-export."
    fi
}

uninstall_automation() {
    require_root
    if command -v systemctl >/dev/null 2>&1 && [[ -d /run/systemd/system ]]; then
        systemctl disable --now nexanet-cv-export.timer >/dev/null 2>&1 || true
        rm -f /etc/systemd/system/nexanet-cv-export.service /etc/systemd/system/nexanet-cv-export.timer
        systemctl daemon-reload
    fi
    rm -f /etc/cron.d/nexanet-cv-export
    echo "[OK] Automatisation de l'export supprimée (les fichiers dans ${EXPORT_DIR} ont été conservés)."
}

if [[ "${MODE}" == "uninstall" ]]; then
    uninstall_automation
    exit 0
fi

if [[ "${MODE}" == "install" ]]; then
    install_automation
fi

# Sélection du client SQL
SQL_BIN=""
if command -v mariadb >/dev/null 2>&1; then
    SQL_BIN="mariadb"
elif command -v mysql >/dev/null 2>&1; then
    SQL_BIN="mysql"
else
    echo "[ERREUR] Client 'mariadb' ou 'mysql' introuvable." >&2
    exit 1
fi

SQL_ARGS=(--batch --raw --skip-column-names --max-allowed-packet=32M)
[[ -n "${DB_SOCKET}" ]] && SQL_ARGS+=(--socket="${DB_SOCKET}")
[[ -n "${DB_HOST}" ]]   && SQL_ARGS+=(-h "${DB_HOST}" -P "${DB_PORT}")
[[ -n "${DB_USER}" ]]   && SQL_ARGS+=(-u "${DB_USER}")

run_sql() {
    local query="$1"
    if [[ -n "${DB_PASS}" ]]; then
        MYSQL_PWD="${DB_PASS}" "${SQL_BIN}" "${SQL_ARGS[@]}" "${DB_NAME}" -e "${query}"
    else
        "${SQL_BIN}" "${SQL_ARGS[@]}" "${DB_NAME}" -e "${query}"
    fi
}

mkdir -p "${EXPORT_DIR}"
chmod 750 "${EXPORT_DIR}"

# Verrou exclusif pour éviter deux exécutions simultanées
LOCK_FILE="${EXPORT_DIR}/.export.lock"
exec 9>"${LOCK_FILE}"
if command -v flock >/dev/null 2>&1; then
    if ! flock -n 9; then
        exit 0
    fi
fi

# Nettoie un nom de fichier pour empêcher tout Path Traversal ou fichier caché
sanitize_filename() {
    local raw="$1"
    local base
    base="$(basename -- "${raw}")"
    base="${base//[^a-zA-Z0-9._-]/_}"
    while [[ "${base}" == .* ]]; do
        base="${base#.}"
    done
    base="${base:0:180}"
    if [[ -z "${base}" ]]; then
        base="document.bin"
    fi
    printf '%s' "${base}"
}

LIST_ROWS="$(run_sql "SELECT HEX(id), REPLACE(cv_filename, '\t', '_'), cv_size FROM candidatures ORDER BY submitted_at ASC;")"

declare -A EXPECTED_FILES=()
exported_count=0
skipped_count=0

while IFS=$'\t' read -r id_hex raw_filename expected_size; do
    [[ -z "${id_hex}" ]] && continue

    # Vérification stricte que id_hex est uniquement hexadécimal
    if [[ ! "${id_hex}" =~ ^[0-9A-Fa-f]+$ ]]; then
        continue
    fi

    safe_name="$(sanitize_filename "${raw_filename}")"
    target_path="${EXPORT_DIR}/${safe_name}"
    EXPECTED_FILES["${safe_name}"]=1

    # Si le fichier existe déjà avec la même taille non nulle, on ne le réécrit pas
    if [[ -f "${target_path}" ]]; then
        current_size="$(wc -c < "${target_path}" | tr -d '[:space:]')"
        if [[ "${current_size}" == "${expected_size}" && "${expected_size}" != "0" ]]; then
            skipped_count=$((skipped_count + 1))
            continue
        fi
    fi

    tmp_file="$(mktemp "${EXPORT_DIR}/.tmp_cv.XXXXXX")"
    if ! run_sql "SELECT COALESCE(REPLACE(REPLACE(TO_BASE64(cv_content), '\n', ''), '\r', ''), '') FROM candidatures WHERE id = UNHEX('${id_hex}') LIMIT 1;" \
        | tr -d '[:space:]' \
        | base64 -d > "${tmp_file}"; then
        rm -f "${tmp_file}"
        echo "[ERREUR] Échec du décodage pour id=0x${id_hex} (${safe_name})" >&2
        continue
    fi

    if [[ ! -s "${tmp_file}" ]]; then
        rm -f "${tmp_file}"
        echo "[ATTENTION] Contenu vide en base pour ${safe_name}, ignoré." >&2
        continue
    fi

    # Droits en lecture/écriture uniquement (jamais exécutable)
    chmod 640 "${tmp_file}"
    mv -f "${tmp_file}" "${target_path}"
    exported_count=$((exported_count + 1))
    echo "[OK] CV exporté : ${target_path}"
done <<< "${LIST_ROWS}"

# Nettoyage optionnel des fichiers supprimés en base (--prune)
pruned_count=0
if [[ "${PRUNE}" -eq 1 ]]; then
    shopt -s nullglob
    for existing in "${EXPORT_DIR}"/*; do
        [[ -f "${existing}" ]] || continue
        fname="$(basename -- "${existing}")"
        if [[ -z "${EXPECTED_FILES[${fname}]:-}" ]]; then
            rm -f -- "${existing}"
            pruned_count=$((pruned_count + 1))
            echo "[INFO] Fichier supprimé (absent de la BDD) : ${existing}"
        fi
    done
    shopt -u nullglob
fi

echo "[INFO] Export terminé dans ${EXPORT_DIR} : ${exported_count} nouveau(x), ${skipped_count} déjà présent(s), ${pruned_count} supprimé(s)."
