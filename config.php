<?php
/**
 * ============================================================================
 * Fichier de configuration centralisée et accès base de données (PDO MariaDB)
 * Portail de recrutement — NexaNet IT
 * ============================================================================
 *
 * Ce fichier centralise :
 *  - L'identité de l'entreprise et les détails de l'offre de stage
 *  - Les identifiants de connexion à l'espace recruteur (admin.php)
 *  - La connexion PDO vers la base de données MariaDB / MySQL située dans le LAN
 *  - Les fonctions CRUD SQL (candidatures + pièces jointes en BLOB, paramètres)
 *  - Les fonctions utilitaires partagées (session, CSRF, formatage)
 */

declare(strict_types=1);

// Empêche l'accès direct à ce fichier depuis le navigateur
if (!defined('APP_BOOTSTRAPPED')) {
    http_response_code(403);
    exit('Accès direct interdit.');
}

// ============================================================================
// 1. CONFIGURATION DE L'ENTREPRISE ET DE L'OFFRE (facilement modifiable)
// ============================================================================

const APP_CONFIG = [
    // Identité de l'entreprise
    'company_name'        => 'NexaNet IT',
    'company_tagline'     => 'Infrastructures Réseaux, Systèmes & Cybersécurité',
    'company_location'    => 'Lyon (Part-Dieu) — Hybride possible',
    'company_email'       => 'recrutement@nexanet-it.fr',
    'company_website'     => 'www.nexanet-it.fr',
    'company_description' => 'NexaNet IT accompagne les PME et ETI dans la conception, l\'exploitation et la sécurisation de leurs infrastructures informatiques : réseaux d\'entreprise, virtualisation, pare-feu, supervision et continuité d\'activité.',

    // Détails de l'offre unique
    'offer_reference'     => 'STAGE-ARS-2026-01',
    'offer_title'         => 'Stagiaire Administrateur Réseaux & Systèmes (H/F)',
    'offer_contract'      => 'Stage temps plein',
    'offer_duration'      => '4 mois',
    'offer_salary'        => '950 € / mois',
    'offer_start_period'  => 'Dès que possible / Printemps - Été',
    'offer_level'         => 'Bac +2 / Bac +3 (BUT R&T, BTS SIO SISR, Licence Pro)',

    // Identifiants de l'espace Recruteur / Administrateur (admin.php)
    // Modifiez ces valeurs avant toute mise en production.
    'admin_username'      => 'admin',
    'admin_password'      => 'NexaRH2026!',

    // Taille maximale d'import d'un document (5 Mo maximum)
    'max_upload_size'     => 5 * 1024 * 1024,

    // Mode débogage SQL sur le site web (surchargeable via DB_DEBUG=0 ou 1 dans .env)
    'db_debug'            => true,
];

// ============================================================================
// 2. CHEMINS DES DOSSIERS ET CHARGEMENT DU FICHIER .env
// ============================================================================

define('BASE_DIR', __DIR__);
define('DATA_DIR', BASE_DIR . '/data');
define('UPLOADS_DIR', BASE_DIR . '/uploads');

// Fuseau horaire par défaut (France métropolitaine)
date_default_timezone_set('Europe/Paris');

/**
 * Charge les variables d'un fichier .env local sans dépendance externe.
 * Les variables déjà définies dans l'environnement système / Nginx restent prioritaires.
 */
function load_env_file(string $path): void
{
    if (!is_file($path) || !is_readable($path)) {
        return;
    }

    $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        return;
    }

    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }

        $eqPos = strpos($trimmed, '=');
        if ($eqPos === false) {
            continue;
        }

        $key   = trim(substr($trimmed, 0, $eqPos));
        $value = trim(substr($trimmed, $eqPos + 1));

        if ($key === '') {
            continue;
        }

        // Supprime les guillemets englobants simples ou doubles
        $len = strlen($value);
        if (
            $len >= 2
            && (($value[0] === '"' && $value[$len - 1] === '"') || ($value[0] === "'" && $value[$len - 1] === "'"))
        ) {
            $value = substr($value, 1, -1);
        }

        if (getenv($key) === false && !isset($_ENV[$key]) && !isset($_SERVER[$key])) {
            $_ENV[$key] = $value;
            @putenv($key . '=' . $value);
        }
    }
}

load_env_file(BASE_DIR . '/.env');

/**
 * Lit une variable de configuration depuis Nginx (fastcgi_param), l'environnement ou .env.
 */
function env_value(string $key, string $default = ''): string
{
    if (isset($_SERVER[$key]) && is_string($_SERVER[$key]) && $_SERVER[$key] !== '') {
        return $_SERVER[$key];
    }
    if (isset($_ENV[$key]) && is_string($_ENV[$key]) && $_ENV[$key] !== '') {
        return $_ENV[$key];
    }
    $val = getenv($key);
    if ($val !== false && $val !== '') {
        return $val;
    }
    return $default;
}

// ============================================================================
// 3. CONNEXION PDO VERS LA BASE DE DONNÉES DU LAN (MARIADB / MYSQL)
// ============================================================================

/**
 * Retourne les paramètres de connexion à la base de données distante (LAN).
 *
 * @return array{host: string, port: int, name: string, user: string, pass: string, timeout: int, ssl_ca: string}
 */
function get_db_config(): array
{
    return [
        'host'    => env_value('DB_HOST', '10.42.5.207'),
        'port'    => (int) env_value('DB_PORT', '3306'),
        'name'    => env_value('DB_NAME', 'nexanet_recrutement'),
        'user'    => env_value('DB_USER', 'nexanet_web'),
        'pass'    => env_value('DB_PASS', ''),
        'timeout' => max(1, (int) env_value('DB_TIMEOUT', '5')),
        'ssl_ca'  => env_value('DB_SSL_CA', ''),
    ];
}

/**
 * Indique si l'affichage des retours SQL de débogage est activé sur le site web.
 */
function is_db_debug_enabled(): bool
{
    $envFlag = strtolower(trim(env_value('DB_DEBUG', '')));
    if (in_array($envFlag, ['0', 'false', 'off', 'no'], true)) {
        return false;
    }
    if (in_array($envFlag, ['1', 'true', 'on', 'yes'], true)) {
        return true;
    }
    return (bool) APP_CONFIG['db_debug'];
}

/**
 * Formate une exception PDO / SQL de manière détaillée sans exposer de mot de passe.
 */
function format_db_exception(Throwable $e): string
{
    if ($e instanceof PDOException) {
        $sqlState = (string) $e->getCode();
        $message  = $e->getMessage();
        if ($sqlState !== '' && !str_contains($message, $sqlState)) {
            return sprintf('[SQLSTATE %s] %s', $sqlState, $message);
        }
        return $message;
    }
    return $e->getMessage();
}

/**
 * Stocke ou retourne les événements SQL de la requête HTTP en cours.
 *
 * @param array<string, mixed>|null $entry
 * @return array<int, array<string, mixed>>
 */
function sql_debug_store(?array $entry = null, bool $clear = false): array
{
    static $entries = [];

    if ($clear) {
        $entries = [];
        return $entries;
    }

    if ($entry !== null) {
        $entries[] = $entry;
    }

    return $entries;
}

/**
 * Enregistre le retour d'une requête ou connexion SQL dans le journal de débogage.
 */
function record_sql_event(
    string $sql,
    string $status,
    string $summary,
    float $durationMs,
    ?string $errorDetail = null
): void {
    if (!is_db_debug_enabled()) {
        return;
    }

    $compactSql = trim((string) preg_replace('/\s+/', ' ', $sql));

    sql_debug_store([
        'time'        => date('H:i:s'),
        'method'      => (string) ($_SERVER['REQUEST_METHOD'] ?? PHP_SAPI),
        'sql'         => $compactSql,
        'status'      => $status,
        'summary'     => $summary,
        'duration_ms' => round($durationMs, 2),
        'error'       => $errorDetail,
    ]);
}

/**
 * Sauvegarde les traces SQL d'un POST en session avant une redirection PRG (302).
 */
function stash_sql_debug_for_redirect(): void
{
    if (!is_db_debug_enabled() || PHP_SAPI === 'cli') {
        return;
    }

    $entries = sql_debug_store();
    if ($entries === []) {
        return;
    }

    init_session();
    $_SESSION['sql_debug_flash'] = $entries;
}

/**
 * Récupère et efface les traces SQL conservées depuis la redirection précédente.
 *
 * @return array<int, array<string, mixed>>
 */
function consume_stashed_sql_debug(): array
{
    if (!is_db_debug_enabled() || PHP_SAPI === 'cli') {
        return [];
    }

    init_session();
    if (!isset($_SESSION['sql_debug_flash']) || !is_array($_SESSION['sql_debug_flash'])) {
        return [];
    }

    $stashed = $_SESSION['sql_debug_flash'];
    unset($_SESSION['sql_debug_flash']);
    return $stashed;
}

/**
 * Exécute une opération PDO en mesurant son temps et en enregistrant son retour SQL.
 *
 * @template T
 * @param callable(): T $runner
 * @param callable(T): string $onSuccessSummary
 * @return T
 */
function db_execute_traced(string $displaySql, callable $runner, callable $onSuccessSummary): mixed
{
    $start = microtime(true);
    try {
        $result     = $runner();
        $durationMs = (microtime(true) - $start) * 1000;
        record_sql_event($displaySql, 'OK', $onSuccessSummary($result), $durationMs);
        return $result;
    } catch (Throwable $e) {
        $durationMs = (microtime(true) - $start) * 1000;
        record_sql_event($displaySql, 'ERREUR', 'Échec de la requête SQL', $durationMs, format_db_exception($e));
        throw $e;
    }
}

/**
 * Retourne une instance PDO connectée à la base MariaDB / MySQL du LAN.
 *
 * @throws PDOException En cas d'échec de connexion ou d'authentification.
 */
function get_db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $cfg = get_db_config();
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        $cfg['host'],
        $cfg['port'],
        $cfg['name']
    );

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_TIMEOUT            => $cfg['timeout'],
    ];

    if ($cfg['ssl_ca'] !== '' && is_file($cfg['ssl_ca'])) {
        $sslCaAttr = defined('Pdo\\Mysql::ATTR_SSL_CA')
            ? constant('Pdo\\Mysql::ATTR_SSL_CA')
            : constant('PDO::MYSQL_ATTR_SSL_CA');
        $options[$sslCaAttr] = $cfg['ssl_ca'];
    }

    $connectLabel = sprintf('CONNECT %s (%s@%s:%d)', $dsn, $cfg['user'], $cfg['host'], $cfg['port']);
    $start        = microtime(true);

    try {
        $pdo        = new PDO($dsn, $cfg['user'], $cfg['pass'], $options);
        $durationMs = (microtime(true) - $start) * 1000;
        $srvVersion = (string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
        record_sql_event($connectLabel, 'OK', 'Connecté (serveur ' . $srvVersion . ')', $durationMs);
        return $pdo;
    } catch (Throwable $e) {
        $durationMs = (microtime(true) - $start) * 1000;
        record_sql_event($connectLabel, 'ERREUR', 'Connexion refusée / impossible', $durationMs, format_db_exception($e));
        throw $e;
    }
}

// ============================================================================
// 4. GESTION DE LA SESSION ET SÉCURITÉ HTTP
// ============================================================================

/**
 * Initialise la session PHP avec des options de cookie sécurisées.
 */
function init_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $isHttps = (
        (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443)
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
    );

    session_name('NEXANET_SESSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
}

/**
 * Envoie des en-têtes HTTP de sécurité de base.
 */
function send_security_headers(): void
{
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
}

/**
 * Échappe une chaîne pour un affichage HTML sûr (prévention XSS).
 */
function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Génère ou retourne le jeton CSRF stocké en session.
 */
function get_csrf_token(): string
{
    init_session();
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Vérifie la validité du jeton CSRF soumis par un formulaire POST.
 */
function verify_csrf_token(?string $token): bool
{
    init_session();
    if (!is_string($token) || empty($_SESSION['csrf_token'])) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Stocke un message flash en session pour l'afficher après une redirection (PRG).
 */
function set_flash(string $type, string $message): void
{
    init_session();
    $_SESSION['flash'] = [
        'type'    => $type, // 'success', 'error', 'info'
        'message' => $message,
    ];
}

/**
 * Récupère et supprime le message flash stocké en session.
 *
 * @return array{type: string, message: string}|null
 */
function get_flash(): ?array
{
    init_session();
    if (!isset($_SESSION['flash']) || !is_array($_SESSION['flash'])) {
        return null;
    }
    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return [
        'type'    => (string) ($flash['type'] ?? 'info'),
        'message' => (string) ($flash['message'] ?? ''),
    ];
}

// ============================================================================
// 5. ACCÈS AUX DONNÉES EN BASE (TABLE settings & TABLE candidatures)
// ============================================================================

/**
 * Retourne les valeurs par défaut des paramètres du portail.
 *
 * @return array{portal_open: bool, closed_title: string, closed_message: string, updated_at: string}
 */
function default_settings(): array
{
    return [
        'portal_open'    => true,
        'closed_title'   => 'Les candidatures sont actuellement fermées',
        'closed_message' => 'Le portail de candidature pour ce poste est temporairement indisponible ou la campagne de recrutement est clôturée. Merci de votre compréhension.',
        'updated_at'     => date('Y-m-d H:i:s'),
    ];
}

/**
 * Charge les paramètres globaux du portail depuis la table `settings`.
 *
 * @return array{portal_open: bool, closed_title: string, closed_message: string, updated_at: string}
 */
function load_settings(): array
{
    $defaults = default_settings();
    $sql      = 'SELECT portal_open, closed_title, closed_message, updated_at FROM settings WHERE id = 1 LIMIT 1';

    $row = db_execute_traced(
        $sql,
        static function () use ($sql) {
            $stmt = get_db()->query($sql);
            return $stmt ? $stmt->fetch() : false;
        },
        static fn($fetched): string => is_array($fetched)
            ? sprintf('1 ligne retournée (portal_open = %d)', (int) ($fetched['portal_open'] ?? 1))
            : '0 ligne retournée (valeurs par défaut utilisées)'
    );

    if (!is_array($row)) {
        return $defaults;
    }

    return [
        'portal_open'    => (bool) ($row['portal_open'] ?? true),
        'closed_title'   => (string) ($row['closed_title'] ?? $defaults['closed_title']),
        'closed_message' => (string) ($row['closed_message'] ?? $defaults['closed_message']),
        'updated_at'     => (string) ($row['updated_at'] ?? $defaults['updated_at']),
    ];
}

/**
 * Enregistre les paramètres du portail dans la table `settings`.
 *
 * @param array{portal_open: bool, closed_title: string, closed_message: string, updated_at: string} $settings
 */
function save_settings(array $settings): bool
{
    $sql = <<<'SQL'
        INSERT INTO settings (id, portal_open, closed_title, closed_message, updated_at)
        VALUES (1, :portal_open, :closed_title, :closed_message, :updated_at)
        ON DUPLICATE KEY UPDATE
            portal_open    = VALUES(portal_open),
            closed_title   = VALUES(closed_title),
            closed_message = VALUES(closed_message),
            updated_at     = VALUES(updated_at)
    SQL;

    $displaySql = sprintf(
        'INSERT INTO settings (id=1, portal_open=%d, closed_title=%s, updated_at=%s) ON DUPLICATE KEY UPDATE ...',
        $settings['portal_open'] ? 1 : 0,
        json_encode($settings['closed_title'], JSON_UNESCAPED_UNICODE),
        $settings['updated_at']
    );

    $result = db_execute_traced(
        $displaySql,
        static function () use ($sql, $settings): array {
            $stmt = get_db()->prepare($sql);
            $ok   = $stmt->execute([
                ':portal_open'    => $settings['portal_open'] ? 1 : 0,
                ':closed_title'   => $settings['closed_title'],
                ':closed_message' => $settings['closed_message'],
                ':updated_at'     => $settings['updated_at'],
            ]);
            return ['ok' => $ok, 'rows' => $stmt->rowCount()];
        },
        static fn(array $res): string => sprintf('Exécuté (rowCount = %d)', $res['rows'])
    );

    return (bool) $result['ok'];
}

/**
 * Retourne le nombre total de candidatures enregistrées en base.
 */
function count_candidatures(): int
{
    $sql = 'SELECT COUNT(*) FROM candidatures';

    return db_execute_traced(
        $sql,
        static function () use ($sql): int {
            $stmt = get_db()->query($sql);
            return $stmt ? (int) $stmt->fetchColumn() : 0;
        },
        static fn(int $count): string => sprintf('COUNT(*) = %d', $count)
    );
}

/**
 * Retourne la liste complète des candidatures (sans le binaire `cv_content`)
 * triée de la plus récente à la plus ancienne.
 *
 * @return array<int, array<string, mixed>>
 */
function load_candidatures(): array
{
    $sql = <<<'SQL'
        SELECT
            id,
            prenom,
            nom,
            email,
            telephone,
            formation,
            motivation,
            cv_filename,
            cv_original_name,
            cv_mime_type,
            cv_size,
            submitted_at
        FROM candidatures
        ORDER BY submitted_at DESC, id DESC
    SQL;

    return db_execute_traced(
        $sql,
        static function () use ($sql): array {
            $stmt = get_db()->query($sql);
            $rows = $stmt ? $stmt->fetchAll() : [];
            return is_array($rows) ? $rows : [];
        },
        static fn(array $rows): string => sprintf('%d ligne(s) retournée(s)', count($rows))
    );
}

/**
 * Insère une nouvelle candidature et sa pièce jointe binaire directement en base.
 *
 * @param array{
 *     id: string,
 *     prenom: string,
 *     nom: string,
 *     email: string,
 *     telephone: string,
 *     formation: string,
 *     motivation: string,
 *     cv_filename: string,
 *     cv_original_name: string,
 *     cv_mime_type: string,
 *     cv_size: int,
 *     cv_content: string,
 *     submitted_at: string
 * } $entry
 */
function insert_candidature(array $entry): bool
{
    $sql = <<<'SQL'
        INSERT INTO candidatures (
            id,
            prenom,
            nom,
            email,
            telephone,
            formation,
            motivation,
            cv_filename,
            cv_original_name,
            cv_mime_type,
            cv_size,
            cv_content,
            submitted_at
        ) VALUES (
            :id,
            :prenom,
            :nom,
            :email,
            :telephone,
            :formation,
            :motivation,
            :cv_filename,
            :cv_original_name,
            :cv_mime_type,
            :cv_size,
            :cv_content,
            :submitted_at
        )
    SQL;

    $displaySql = sprintf(
        "INSERT INTO candidatures (id='%s', nom='%s %s', cv_filename='%s', cv_mime_type='%s', cv_size=%d, cv_content=<BLOB %d octets>)",
        $entry['id'],
        $entry['prenom'],
        $entry['nom'],
        $entry['cv_filename'],
        $entry['cv_mime_type'],
        $entry['cv_size'],
        $entry['cv_size']
    );

    $result = db_execute_traced(
        $displaySql,
        static function () use ($sql, $entry): array {
            $stmt = get_db()->prepare($sql);
            $stmt->bindValue(':id', $entry['id'], PDO::PARAM_STR);
            $stmt->bindValue(':prenom', $entry['prenom'], PDO::PARAM_STR);
            $stmt->bindValue(':nom', $entry['nom'], PDO::PARAM_STR);
            $stmt->bindValue(':email', $entry['email'], PDO::PARAM_STR);
            $stmt->bindValue(':telephone', $entry['telephone'], PDO::PARAM_STR);
            $stmt->bindValue(':formation', $entry['formation'], PDO::PARAM_STR);
            $stmt->bindValue(':motivation', $entry['motivation'], PDO::PARAM_STR);
            $stmt->bindValue(':cv_filename', $entry['cv_filename'], PDO::PARAM_STR);
            $stmt->bindValue(':cv_original_name', $entry['cv_original_name'], PDO::PARAM_STR);
            $stmt->bindValue(':cv_mime_type', $entry['cv_mime_type'], PDO::PARAM_STR);
            $stmt->bindValue(':cv_size', $entry['cv_size'], PDO::PARAM_INT);
            $stmt->bindValue(':cv_content', $entry['cv_content'], PDO::PARAM_LOB);
            $stmt->bindValue(':submitted_at', $entry['submitted_at'], PDO::PARAM_STR);
            $ok = $stmt->execute();
            return ['ok' => $ok, 'rows' => $stmt->rowCount()];
        },
        static fn(array $res): string => sprintf('Insertion réussie (rowCount = %d, id = %s)', $res['rows'], $entry['id'])
    );

    return (bool) $result['ok'];
}

/**
 * Récupère une candidature complète par identifiant, y compris le binaire `cv_content`.
 *
 * @return array<string, mixed>|null
 */
function find_candidature_with_cv(string $id): ?array
{
    $sql = <<<'SQL'
        SELECT
            id,
            prenom,
            nom,
            email,
            telephone,
            formation,
            motivation,
            cv_filename,
            cv_original_name,
            cv_mime_type,
            cv_size,
            cv_content,
            submitted_at
        FROM candidatures
        WHERE id = :id
        LIMIT 1
    SQL;

    $displaySql = sprintf("SELECT ... , cv_content FROM candidatures WHERE id = '%s' LIMIT 1", $id);

    return db_execute_traced(
        $displaySql,
        static function () use ($sql, $id): ?array {
            $stmt = get_db()->prepare($sql);
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch();
            return is_array($row) ? $row : null;
        },
        static fn(?array $row): string => is_array($row)
            ? sprintf('1 ligne trouvée (cv_size = %d octets)', (int) ($row['cv_size'] ?? 0))
            : '0 ligne trouvée'
    );
}

/**
 * Supprime une candidature par identifiant et retourne ses métadonnées si elle existait.
 *
 * @return array<string, mixed>|null
 */
function delete_candidature(string $id): ?array
{
    $selectSql  = 'SELECT id, prenom, nom, cv_filename, cv_original_name FROM candidatures WHERE id = :id LIMIT 1';
    $displaySel = sprintf("SELECT id, prenom, nom, cv_filename FROM candidatures WHERE id = '%s' LIMIT 1", $id);

    $existing = db_execute_traced(
        $displaySel,
        static function () use ($selectSql, $id): ?array {
            $selectStmt = get_db()->prepare($selectSql);
            $selectStmt->execute([':id' => $id]);
            $row = $selectStmt->fetch();
            return is_array($row) ? $row : null;
        },
        static fn(?array $row): string => is_array($row) ? '1 ligne trouvée' : '0 ligne trouvée'
    );

    if ($existing === null) {
        return null;
    }

    $deleteSql  = 'DELETE FROM candidatures WHERE id = :id LIMIT 1';
    $displayDel = sprintf("DELETE FROM candidatures WHERE id = '%s' LIMIT 1", $id);

    db_execute_traced(
        $displayDel,
        static function () use ($deleteSql, $id): int {
            $deleteStmt = get_db()->prepare($deleteSql);
            $deleteStmt->execute([':id' => $id]);
            return $deleteStmt->rowCount();
        },
        static fn(int $rows): string => sprintf('Suppression réussie (rowCount = %d)', $rows)
    );

    return $existing;
}

/**
 * Génère le panneau HTML affichant les retours des commandes SQL (si DB_DEBUG actif).
 */
function render_sql_debug_panel(string $pageLabel): string
{
    if (!is_db_debug_enabled() || PHP_SAPI === 'cli') {
        return '';
    }

    $stashed = consume_stashed_sql_debug();
    $current = sql_debug_store();
    $events  = array_merge($stashed, $current);

    $cfg        = get_db_config();
    $errorCount = 0;
    foreach ($events as $ev) {
        if (($ev['status'] ?? '') === 'ERREUR') {
            $errorCount++;
        }
    }

    $summaryBadge = $errorCount > 0
        ? sprintf('%d erreur(s) / %d requête(s)', $errorCount, count($events))
        : sprintf('%d requête(s) SQL OK', count($events));

    ob_start();
    ?>
    <section class="card sql-debug-panel" aria-label="Console de débogage SQL">
        <div class="sql-debug-header">
            <div>
                <span class="section-eyebrow">Mode Débogage SQL (<code>DB_DEBUG=1</code>)</span>
                <h2>Retours des commandes SQL — <?= e($pageLabel) ?></h2>
                <p class="sql-debug-meta">
                    Cible : <code><?= e($cfg['user']) ?>@<?= e($cfg['host']) ?>:<?= (int) $cfg['port'] ?>/<?= e($cfg['name']) ?></code>
                    &middot; Désactiver dans <code>.env</code> avec <code>DB_DEBUG=0</code>
                </p>
            </div>
            <span class="badge <?= $errorCount > 0 ? 'badge-danger' : 'badge-success' ?>">
                <?= e($summaryBadge) ?>
            </span>
        </div>

        <?php if ($events === []): ?>
            <p class="muted-text">Aucune commande SQL exécutée sur cette requête.</p>
        <?php else: ?>
            <div class="sql-debug-list">
                <?php foreach ($events as $idx => $ev): ?>
                    <?php $isErr = ($ev['status'] ?? '') === 'ERREUR'; ?>
                    <div class="sql-debug-entry <?= $isErr ? 'sql-debug-err' : 'sql-debug-ok' ?>">
                        <div class="sql-debug-entry-head">
                            <span class="badge <?= $isErr ? 'badge-danger' : 'badge-success' ?>">
                                #<?= $idx + 1 ?> &middot; <?= e((string) ($ev['status'] ?? 'OK')) ?>
                            </span>
                            <span class="sql-debug-timing">
                                <?= e((string) ($ev['method'] ?? 'GET')) ?>
                                &middot; <?= e((string) ($ev['time'] ?? '')) ?>
                                &middot; <?= number_format((float) ($ev['duration_ms'] ?? 0), 2, ',', ' ') ?> ms
                            </span>
                        </div>
                        <pre class="sql-debug-sql"><code><?= e((string) ($ev['sql'] ?? '')) ?></code></pre>
                        <div class="sql-debug-result">
                            <strong>Retour :</strong> <?= e((string) ($ev['summary'] ?? '')) ?>
                        </div>
                        <?php if (!empty($ev['error'])): ?>
                            <div class="sql-debug-error">
                                <strong>Détail erreur SQL :</strong> <code><?= e((string) $ev['error']) ?></code>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
    <?php
    return (string) ob_get_clean();
}

// ============================================================================
// 6. UTILITAIRES DE FORMATAGE ET D'AUTHENTIFICATION
// ============================================================================

/**
 * Formate une taille en octets de manière lisible (ex. "142 Ko").
 */
function format_file_size(int $bytes): string
{
    if ($bytes < 1024) {
        return $bytes . ' o';
    }
    if ($bytes < 1048576) {
        return number_format($bytes / 1024, 1, ',', ' ') . ' Ko';
    }
    return number_format($bytes / 1048576, 2, ',', ' ') . ' Mo';
}

/**
 * Formate une date ISO ("YYYY-MM-DD HH:MM:SS") au format français lisible.
 */
function format_date_fr(string $dateString): string
{
    $timestamp = strtotime($dateString);
    if ($timestamp === false) {
        return $dateString;
    }
    return date('d/m/Y à H\hi', $timestamp);
}

/**
 * Transforme une chaîne en slug sûr pour les noms de fichiers (ASCII uniquement).
 */
function slugify_filename(string $text): string
{
    $replacements = [
        'à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        'ç' => 'c', 'À' => 'a', 'Â' => 'a', 'Ä' => 'a', 'É' => 'e', 'È' => 'e', 'Ê' => 'e',
        'Ë' => 'e', 'Î' => 'i', 'Ï' => 'i', 'Ô' => 'o', 'Ö' => 'o', 'Ù' => 'u', 'Û' => 'u',
        'Ü' => 'u', 'Ç' => 'c',
    ];
    $normalized = strtr(trim($text), $replacements);
    $slug = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '_', $normalized));
    $slug = trim($slug, '_');
    return $slug !== '' ? substr($slug, 0, 40) : 'candidat';
}

/**
 * Retourne le texte formaté du compteur de candidatures (singulier / pluriel).
 */
function format_candidatures_count(int $count): string
{
    if ($count === 0) {
        return 'Aucune candidature pour le moment';
    }
    if ($count === 1) {
        return '1 candidature reçue';
    }
    return $count . ' candidatures reçues';
}

/**
 * Retourne la longueur d'une chaîne UTF-8 (avec repli si php-mbstring n'est pas installé).
 */
function text_length(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

/**
 * Extrait une sous-chaîne UTF-8 (avec repli si php-mbstring n'est pas installé).
 */
function text_substr(string $value, int $start, ?int $length = null): string
{
    if (function_exists('mb_substr')) {
        return mb_substr($value, $start, $length, 'UTF-8');
    }
    return $length === null ? substr($value, $start) : substr($value, $start, $length);
}

/**
 * Convertit une chaîne UTF-8 en minuscules (avec repli si php-mbstring n'est pas installé).
 */
function text_lower(string $value): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
}

/**
 * Vérifie si l'utilisateur courant est authentifié en tant qu'administrateur.
 */
function is_admin_authenticated(): bool
{
    init_session();
    return isset($_SESSION['admin_authenticated']) && $_SESSION['admin_authenticated'] === true;
}
