<?php
/**
 * ============================================================================
 * Fichier de configuration centralisée et fonctions utilitaires
 * Portail de recrutement — NexaNet IT
 * ============================================================================
 *
 * Ce fichier centralise :
 *  - L'identité de l'entreprise et les détails de l'offre de stage
 *  - Les identifiants de connexion à l'espace recruteur (admin.php)
 *  - Les chemins de stockage JSON et d'import de CV
 *  - Les fonctions utilitaires partagées (session, CSRF, lecture/écriture JSON)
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

    // Paramètres d'import des CV
    'max_upload_size'     => 5 * 1024 * 1024, // 5 Mo maximum
    'allowed_extensions'  => ['pdf', 'txt', 'doc', 'docx', 'odt'],
    'allowed_mime_types'  => [
        'application/pdf',
        'text/plain',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.oasis.opendocument.text',
    ],
];

// ============================================================================
// 2. CHEMINS DES DOSSIERS ET FICHIERS DE DONNÉES
// ============================================================================

define('BASE_DIR', __DIR__);
define('DATA_DIR', BASE_DIR . '/data');
define('UPLOADS_DIR', BASE_DIR . '/uploads');
define('CANDIDATURES_FILE', DATA_DIR . '/candidatures.json');
define('SETTINGS_FILE', DATA_DIR . '/settings.json');

// Fuseau horaire par défaut (France métropolitaine)
date_default_timezone_set('Europe/Paris');

// ============================================================================
// 3. GESTION DE LA SESSION ET SÉCURITÉ HTTP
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
// 4. LECTURE ET ÉCRITURE DES FICHIERS JSON (AVEC VERROUILLAGE)
// ============================================================================

/**
 * Lit et décode un fichier JSON en tableau associatif.
 *
 * @param array<mixed> $default Valeur par défaut si le fichier est absent ou invalide.
 * @return array<mixed>
 */
function read_json_file(string $path, array $default = []): array
{
    if (!is_file($path) || !is_readable($path)) {
        return $default;
    }

    $handle = fopen($path, 'rb');
    if ($handle === false) {
        return $default;
    }

    $content = '';
    if (flock($handle, LOCK_SH)) {
        $content = stream_get_contents($handle);
        flock($handle, LOCK_UN);
    }
    fclose($handle);

    if (!is_string($content) || trim($content) === '') {
        return $default;
    }

    $decoded = json_decode($content, true);
    return is_array($decoded) ? $decoded : $default;
}

/**
 * Encode et écrit un tableau dans un fichier JSON avec verrou exclusif (LOCK_EX).
 *
 * @param array<mixed> $data
 */
function write_json_file(string $path, array $data): bool
{
    $directory = dirname($path);
    if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
        return false;
    }

    $json = json_encode(
        $data,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );

    if ($json === false) {
        return false;
    }

    $result = @file_put_contents($path, $json . PHP_EOL, LOCK_EX);
    return $result !== false;
}

/**
 * Retourne les paramètres globaux du portail depuis data/settings.json.
 *
 * @return array{portal_open: bool, closed_title: string, closed_message: string, updated_at: string}
 */
function load_settings(): array
{
    $defaults = [
        'portal_open'    => true,
        'closed_title'   => 'Les candidatures sont actuellement fermées',
        'closed_message' => 'Le portail de candidature pour ce poste est temporairement indisponible ou la campagne de recrutement est clôturée. Merci de votre compréhension.',
        'updated_at'     => date('Y-m-d H:i:s'),
    ];

    $stored = read_json_file(SETTINGS_FILE, $defaults);

    return [
        'portal_open'    => isset($stored['portal_open']) ? (bool) $stored['portal_open'] : true,
        'closed_title'   => (string) ($stored['closed_title'] ?? $defaults['closed_title']),
        'closed_message' => (string) ($stored['closed_message'] ?? $defaults['closed_message']),
        'updated_at'     => (string) ($stored['updated_at'] ?? $defaults['updated_at']),
    ];
}

/**
 * Enregistre les paramètres du portail dans data/settings.json.
 *
 * @param array{portal_open: bool, closed_title: string, closed_message: string, updated_at: string} $settings
 */
function save_settings(array $settings): bool
{
    return write_json_file(SETTINGS_FILE, $settings);
}

/**
 * Retourne la liste complète des candidatures depuis data/candidatures.json.
 *
 * @return array<int, array<string, mixed>>
 */
function load_candidatures(): array
{
    $items = read_json_file(CANDIDATURES_FILE, []);
    return array_values(array_filter($items, static fn($item): bool => is_array($item)));
}

/**
 * Enregistre la liste des candidatures dans data/candidatures.json.
 *
 * @param array<int, array<string, mixed>> $candidatures
 */
function save_candidatures(array $candidatures): bool
{
    return write_json_file(CANDIDATURES_FILE, array_values($candidatures));
}

// ============================================================================
// 5. UTILITAIRES DE FORMATAGE ET GESTION DE FICHIERS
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
 * Résout de manière sécurisée le chemin d'un CV dans le dossier uploads/
 * (protection contre le Path Traversal).
 */
function resolve_upload_path(string $filename): ?string
{
    $safeName = basename($filename);
    if ($safeName === '' || $safeName !== $filename) {
        return null;
    }

    $uploadsReal = realpath(UPLOADS_DIR);
    $fileReal    = realpath(UPLOADS_DIR . '/' . $safeName);

    if ($uploadsReal === false || $fileReal === false) {
        return null;
    }

    if (!str_starts_with($fileReal, $uploadsReal . DIRECTORY_SEPARATOR)) {
        return null;
    }

    return is_file($fileReal) ? $fileReal : null;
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
