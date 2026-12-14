#!/usr/bin/env php
<?php
/**
 * ============================================================================
 * Import des 3 candidatures de démonstration dans la base MariaDB / MySQL
 * ============================================================================
 * Usage :
 *   php deploy/seed-demo-data.php
 *
 * Lit data/candidatures.json, data/settings.json et les CV PDF de uploads/
 * puis les insère dans la base configurée dans .env / config.php.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Ce script doit être exécuté en ligne de commande (CLI).\n");
}

define('APP_BOOTSTRAPPED', true);
require_once dirname(__DIR__) . '/config.php';

try {
    $pdo = get_db();
} catch (Throwable $e) {
    fwrite(STDERR, '[ERREUR] Connexion BDD impossible : ' . $e->getMessage() . "\n");
    exit(1);
}

// 1. Paramètres du portail (data/settings.json)
$settingsPath = DATA_DIR . '/settings.json';
if (is_file($settingsPath)) {
    $rawSettings = json_decode((string) file_get_contents($settingsPath), true);
    if (is_array($rawSettings)) {
        save_settings([
            'portal_open'    => isset($rawSettings['portal_open']) ? (bool) $rawSettings['portal_open'] : true,
            'closed_title'   => (string) ($rawSettings['closed_title'] ?? 'Campagne de candidature clôturée'),
            'closed_message' => (string) ($rawSettings['closed_message'] ?? ''),
            'updated_at'     => (string) ($rawSettings['updated_at'] ?? date('Y-m-d H:i:s')),
        ]);
        echo "[OK] Paramètres du portail synchronisés dans la table `settings`.\n";
    }
}

// 2. Candidatures initiales (data/candidatures.json + uploads/*.pdf)
$candidaturesPath = DATA_DIR . '/candidatures.json';
if (!is_file($candidaturesPath)) {
    fwrite(STDERR, "[INFO] Aucun fichier data/candidatures.json trouvé.\n");
    exit(0);
}

$items = json_decode((string) file_get_contents($candidaturesPath), true);
if (!is_array($items)) {
    fwrite(STDERR, "[ERREUR] Impossible de décoder data/candidatures.json.\n");
    exit(1);
}

$inserted = 0;
$skipped  = 0;

foreach ($items as $item) {
    if (!is_array($item) || empty($item['id'])) {
        continue;
    }

    $id = (string) $item['id'];
    if (find_candidature_with_cv($id) !== null) {
        $skipped++;
        continue;
    }

    $cvFile    = basename((string) ($item['cv_filename'] ?? ''));
    $cvPath    = UPLOADS_DIR . '/' . $cvFile;
    $cvContent = ($cvFile !== '' && is_file($cvPath)) ? (string) file_get_contents($cvPath) : '';

    if ($cvContent === '') {
        fwrite(STDERR, "[ATTENTION] Fichier CV introuvable pour {$id} ({$cvFile}), entrée ignorée.\n");
        continue;
    }

    $ok = insert_candidature([
        'id'               => $id,
        'prenom'           => (string) ($item['prenom'] ?? ''),
        'nom'              => (string) ($item['nom'] ?? ''),
        'email'            => (string) ($item['email'] ?? ''),
        'telephone'        => (string) ($item['telephone'] ?? ''),
        'formation'        => (string) ($item['formation'] ?? ''),
        'motivation'       => (string) ($item['motivation'] ?? ''),
        'cv_filename'      => $cvFile,
        'cv_original_name' => (string) ($item['cv_original_name'] ?? $cvFile),
        'cv_mime_type'     => 'application/pdf',
        'cv_size'          => strlen($cvContent),
        'cv_content'       => $cvContent,
        'submitted_at'     => (string) ($item['submitted_at'] ?? date('Y-m-d H:i:s')),
    ]);

    if ($ok) {
        $inserted++;
        echo "[OK] Candidature importée : {$id} ({$item['prenom']} {$item['nom']})\n";
    }
}

echo "\nTerminé : {$inserted} importée(s), {$skipped} déjà présente(s).\n";
