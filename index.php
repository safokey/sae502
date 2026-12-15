<?php
/**
 * ============================================================================
 * Page publique du portail de recrutement — NexaNet IT
 * ============================================================================
 *
 * Affiche :
 *  - L'en-tête corporate et la navigation
 *  - La section Hero avec le poste, la durée, la gratification et le compteur
 *    dynamique des candidatures reçues
 *  - La fiche de poste détaillée
 *  - Le formulaire complet de candidature avec import de CV (ou un panneau
 *    de clôture / maintenance lorsque le portail est fermé depuis l'admin)
 */

declare(strict_types=1);

define('APP_BOOTSTRAPPED', true);
require_once __DIR__ . '/config.php';

init_session();
send_security_headers();

$dbError           = '';
$settings          = default_settings();
$candidaturesCount = 0;

try {
    $settings          = load_settings();
    $candidaturesCount = count_candidatures();
} catch (Throwable $e) {
    error_log('[NexaNet][index.php] Erreur de connexion BDD : ' . $e->getMessage());
    $dbError = 'Connexion à la base de données du LAN impossible. Vérifiez la configuration (.env) et l\'accessibilité du serveur SQL.';
    if (is_db_debug_enabled()) {
        $dbError .= ' Détail SQL : ' . format_db_exception($e);
    }
}

$portalOpen = $settings['portal_open'];
$flash      = get_flash();

// Valeurs conservées en cas d'erreur de validation du formulaire
$errors = [];
$old    = [
    'prenom'     => '',
    'nom'        => '',
    'email'      => '',
    'telephone'  => '',
    'formation'  => '',
    'motivation' => '',
];

// ============================================================================
// TRAITEMENT DE LA SOUMISSION D'UNE CANDIDATURE (POST)
// ============================================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $errors[] = 'Le fichier envoyé dépasse la taille maximale autorisée (' . format_file_size(APP_CONFIG['max_upload_size']) . ').';
    } elseif (!$portalOpen) {
        $errors[] = 'Les candidatures sont actuellement fermées. Votre demande n\'a pas pu être enregistrée.';
    } elseif (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $errors[] = 'La session du formulaire a expiré. Veuillez actualiser la page et réessayer.';
    } else {
        // Récupération et nettoyage des champs texte
        $old['prenom']     = trim((string) ($_POST['prenom'] ?? ''));
        $old['nom']        = trim((string) ($_POST['nom'] ?? ''));
        $old['email']      = trim((string) ($_POST['email'] ?? ''));
        $old['telephone']  = trim((string) ($_POST['telephone'] ?? ''));
        $old['formation']  = trim((string) ($_POST['formation'] ?? ''));
        $old['motivation'] = trim((string) ($_POST['motivation'] ?? ''));

        // Validation des champs obligatoires
        if (text_length($old['prenom']) < 2 || text_length($old['prenom']) > 80) {
            $errors[] = 'Veuillez renseigner un prénom valide (entre 2 et 80 caractères).';
        }
        if (text_length($old['nom']) < 2 || text_length($old['nom']) > 80) {
            $errors[] = 'Veuillez renseigner un nom valide (entre 2 et 80 caractères).';
        }
        if ($old['email'] === '' || !filter_var($old['email'], FILTER_VALIDATE_EMAIL) || text_length($old['email']) > 160) {
            $errors[] = 'Veuillez saisir une adresse e-mail professionnelle ou étudiante valide.';
        }
        if (
            text_length($old['telephone']) < 8
            || text_length($old['telephone']) > 25
            || preg_match('/^[0-9+\-\.\s()]+$/', $old['telephone']) !== 1
        ) {
            $errors[] = 'Veuillez saisir un numéro de téléphone valide (ex. 06 12 34 56 78).';
        }
        if (text_length($old['formation']) < 3 || text_length($old['formation']) > 150) {
            $errors[] = 'Veuillez indiquer votre formation actuelle (ex. BUT R&T, BTS SIO SISR, Licence Pro).';
        }
        if (text_length($old['motivation']) < 20 || text_length($old['motivation']) > 5000) {
            $errors[] = 'Votre lettre de motivation doit contenir entre 20 et 5 000 caractères.';
        }

        // Validation basique du document importé (présence et taille maximale uniquement)
        $uploadedFile     = $_FILES['cv'] ?? null;
        $originalFileName = '';
        $extension        = '';
        $mimeType         = 'application/octet-stream';
        $fileSize         = 0;
        $tmpPath          = '';

        if (!is_array($uploadedFile) || !isset($uploadedFile['error'])) {
            $errors[] = 'Veuillez joindre votre CV.';
        } else {
            $uploadError = (int) $uploadedFile['error'];
            if ($uploadError === UPLOAD_ERR_NO_FILE) {
                $errors[] = 'Le CV est obligatoire pour soumettre votre candidature.';
            } elseif ($uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE) {
                $errors[] = 'Le fichier dépasse la taille maximale autorisée (' . format_file_size(APP_CONFIG['max_upload_size']) . ').';
            } elseif ($uploadError !== UPLOAD_ERR_OK) {
                $errors[] = 'Une erreur technique est survenue lors du transfert du CV (code ' . $uploadError . ').';
            } else {
                $originalFileName = basename((string) ($uploadedFile['name'] ?? ''));
                $fileSize         = (int) ($uploadedFile['size'] ?? 0);
                $tmpPath          = (string) ($uploadedFile['tmp_name'] ?? '');
                $extension        = strtolower((string) pathinfo($originalFileName, PATHINFO_EXTENSION));

                if ($fileSize <= 0) {
                    $errors[] = 'Le fichier sélectionné semble vide.';
                } elseif ($fileSize > APP_CONFIG['max_upload_size']) {
                    $errors[] = 'Le fichier ne doit pas dépasser ' . format_file_size(APP_CONFIG['max_upload_size']) . '.';
                } elseif ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
                    $errors[] = 'Le fichier transféré est introuvable sur le serveur.';
                } else {
                    if (class_exists('finfo')) {
                        $finfo        = new finfo(FILEINFO_MIME_TYPE);
                        $detectedMime = (string) $finfo->file($tmpPath);
                        if ($detectedMime !== '') {
                            $mimeType = $detectedMime;
                        }
                    } elseif (!empty($uploadedFile['type']) && is_string($uploadedFile['type'])) {
                        $mimeType = $uploadedFile['type'];
                    }
                    $mimeType = substr(trim($mimeType), 0, 120) ?: 'application/octet-stream';
                }
            }
        }

        // Enregistrement direct de la candidature et du fichier en base de données (LAN)
        if (empty($errors)) {
            $fileContent = @file_get_contents($tmpPath);
            if ($fileContent === false || $fileContent === '') {
                $errors[] = 'Impossible de lire le fichier transféré.';
            } else {
                $slug           = slugify_filename($old['prenom'] . '_' . $old['nom']);
                $safeExt        = substr((string) preg_replace('/[^a-z0-9]/', '', $extension), 0, 20) ?: 'bin';
                $storedFileName = sprintf('cv_%s_%s_%s.%s', $slug, date('Ymd_His'), bin2hex(random_bytes(3)), $safeExt);
                $safeOrigName   = $originalFileName !== '' ? text_substr($originalFileName, 0, 255) : $storedFileName;

                $newEntry = [
                    'id'               => 'cand_' . date('YmdHis') . '_' . bin2hex(random_bytes(3)),
                    'prenom'           => $old['prenom'],
                    'nom'              => $old['nom'],
                    'email'            => $old['email'],
                    'telephone'        => $old['telephone'],
                    'formation'        => $old['formation'],
                    'motivation'       => $old['motivation'],
                    'cv_filename'      => $storedFileName,
                    'cv_original_name' => $safeOrigName,
                    'cv_mime_type'     => $mimeType,
                    'cv_size'          => strlen($fileContent),
                    'cv_content'       => $fileContent,
                    'submitted_at'     => date('Y-m-d H:i:s'),
                ];

                try {
                    insert_candidature($newEntry);
                    set_flash(
                        'success',
                        'Merci ' . $old['prenom'] . ' ! Votre candidature et votre document ont bien été transmis à l\'équipe recrutement de ' . APP_CONFIG['company_name'] . '.'
                    );
                    stash_sql_debug_for_redirect();
                    header('Location: index.php#candidature');
                    exit;
                } catch (Throwable $e) {
                    error_log('[NexaNet][index.php] Échec INSERT candidature : ' . $e->getMessage());
                    $insertErr = 'Impossible d\'enregistrer la candidature dans la base de données du LAN. Veuillez réessayer ultérieurement.';
                    if (is_db_debug_enabled()) {
                        $insertErr .= ' Détail SQL : ' . format_db_exception($e);
                    }
                    $errors[] = $insertErr;
                }
            }
        }
    }
}

$csrfToken = get_csrf_token();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="<?= e(APP_CONFIG['offer_title']) ?> chez <?= e(APP_CONFIG['company_name']) ?> — Stage de <?= e(APP_CONFIG['offer_duration']) ?> rémunéré <?= e(APP_CONFIG['offer_salary']) ?>.">
    <title><?= e(APP_CONFIG['offer_title']) ?> — <?= e(APP_CONFIG['company_name']) ?></title>
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
    <!-- En-tête de navigation -->
    <header class="site-header">
        <div class="container header-inner">
            <a href="index.php" class="brand" aria-label="Accueil <?= e(APP_CONFIG['company_name']) ?>">
                <span class="brand-mark" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <rect x="2" y="3" width="20" height="6" rx="1.5"></rect>
                        <rect x="2" y="15" width="20" height="6" rx="1.5"></rect>
                        <line x1="6" y1="6" x2="6.01" y2="6"></line>
                        <line x1="6" y1="18" x2="6.01" y2="18"></line>
                        <line x1="12" y1="9" x2="12" y2="15"></line>
                    </svg>
                </span>
                <span class="brand-text">
                    <strong><?= e(APP_CONFIG['company_name']) ?></strong>
                    <small>Portail Recrutement</small>
                </span>
            </a>

            <nav class="main-nav" aria-label="Navigation principale">
                <a href="#offre" class="nav-link">Offre de stage</a>
                <?php if ($portalOpen): ?>
                    <a href="#candidature" class="nav-link">Postuler</a>
                <?php endif; ?>
                <a href="admin.php" class="btn btn-nav">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                        <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                    </svg>
                    Espace Recruteur
                </a>
            </nav>
        </div>
    </header>

    <!-- Section Hero -->
    <section class="hero">
        <div class="container hero-content">
            <div class="hero-top-row">
                <?php if ($portalOpen): ?>
                    <span class="status-pill status-open">
                        <span class="status-dot" aria-hidden="true"></span>
                        Recrutement ouvert &middot; Réf. <?= e(APP_CONFIG['offer_reference']) ?>
                    </span>
                <?php else: ?>
                    <span class="status-pill status-closed">
                        <span class="status-dot" aria-hidden="true"></span>
                        Candidatures fermées / Maintenance
                    </span>
                <?php endif; ?>

                <span class="status-pill status-counter" id="live-counter-badge">
                    <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
                        <circle cx="9" cy="7" r="4"></circle>
                        <path d="M23 21v-2a4 4 0 0 0-3-3.87"></path>
                        <path d="M16 3.13a4 4 0 0 1 0 7.75"></path>
                    </svg>
                    <?= e(format_candidatures_count($candidaturesCount)) ?>
                </span>
            </div>

            <h1 class="hero-title"><?= e(APP_CONFIG['offer_title']) ?></h1>
            <p class="hero-subtitle">
                Rejoignez l'équipe Infrastructure &amp; Sécurité de <strong><?= e(APP_CONFIG['company_name']) ?></strong>
                et participez à l'administration quotidienne des réseaux, pare-feu, clusters de virtualisation et plans de sauvegarde de nos clients.
            </p>

            <!-- Badges clés de l'offre -->
            <div class="hero-badges">
                <div class="metric-badge">
                    <span class="metric-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="10"></circle>
                            <polyline points="12 6 12 12 16 14"></polyline>
                        </svg>
                    </span>
                    <div>
                        <span class="metric-label">Durée du stage</span>
                        <strong class="metric-value"><?= e(APP_CONFIG['offer_duration']) ?></strong>
                    </div>
                </div>

                <div class="metric-badge">
                    <span class="metric-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <rect x="2" y="6" width="20" height="12" rx="2"></rect>
                            <circle cx="12" cy="12" r="2"></circle>
                            <path d="M6 12h.01M18 12h.01"></path>
                        </svg>
                    </span>
                    <div>
                        <span class="metric-label">Gratification</span>
                        <strong class="metric-value"><?= e(APP_CONFIG['offer_salary']) ?></strong>
                    </div>
                </div>

                <div class="metric-badge">
                    <span class="metric-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"></path>
                            <circle cx="12" cy="10" r="3"></circle>
                        </svg>
                    </span>
                    <div>
                        <span class="metric-label">Localisation</span>
                        <strong class="metric-value"><?= e(APP_CONFIG['company_location']) ?></strong>
                    </div>
                </div>

                <div class="metric-badge metric-highlight">
                    <span class="metric-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                            <polyline points="14 2 14 8 20 8"></polyline>
                            <line x1="16" y1="13" x2="8" y2="13"></line>
                            <line x1="16" y1="17" x2="8" y2="17"></line>
                        </svg>
                    </span>
                    <div>
                        <span class="metric-label">Candidatures reçues</span>
                        <strong class="metric-value"><?= $candidaturesCount ?> <?= $candidaturesCount > 1 ? 'dossiers' : 'dossier' ?></strong>
                    </div>
                </div>
            </div>

            <?php if ($portalOpen): ?>
                <div class="hero-actions">
                    <a href="#candidature" class="btn btn-primary btn-lg">
                        Postuler maintenant
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <line x1="5" y1="12" x2="19" y2="12"></line>
                            <polyline points="12 5 19 12 12 19"></polyline>
                        </svg>
                    </a>
                    <a href="#offre" class="btn btn-ghost btn-lg">Découvrir la fiche de poste</a>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <main class="container main-layout">
        <!-- Colonne principale : Fiche de poste détaillée -->
        <section id="offre" class="offer-section">
            <!-- À propos -->
            <article class="card">
                <div class="card-header">
                    <span class="section-eyebrow">L'entreprise</span>
                    <h2>À propos de <?= e(APP_CONFIG['company_name']) ?></h2>
                </div>
                <p class="lead-text"><?= e(APP_CONFIG['company_description']) ?></p>
                <p class="muted-text">
                    Au sein d'une équipe technique à taille humaine (14 ingénieurs et techniciens), vous bénéficierez
                    d'un véritable tuteur technique, d'accès à notre plateforme de pré-production et de responsabilités
                    progressives sur des environnements réels.
                </p>
            </article>

            <!-- Missions détaillées -->
            <article class="card">
                <div class="card-header">
                    <span class="section-eyebrow">Vos responsabilités</span>
                    <h2>Missions principales</h2>
                </div>

                <div class="missions-grid">
                    <div class="mission-item">
                        <div class="mission-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <rect x="16" y="16" width="6" height="6" rx="1"></rect>
                                <rect x="2" y="16" width="6" height="6" rx="1"></rect>
                                <rect x="9" y="2" width="6" height="6" rx="1"></rect>
                                <path d="M5 16v-3a1 1 0 0 1 1-1h12a1 1 0 0 1 1 1v3"></path>
                                <path d="M12 12V8"></path>
                            </svg>
                        </div>
                        <div>
                            <h3>Administration Réseaux</h3>
                            <ul>
                                <li>Configuration et maintenance de switches managés (Cisco, Aruba) et segmentation VLAN 802.1Q.</li>
                                <li>Gestion du routage inter-VLAN, des services DHCP/DNS internes et des bornes Wi-Fi d'entreprise.</li>
                                <li>Mise à jour des schémas réseau et des plans d'adressage IP.</li>
                            </ul>
                        </div>
                    </div>

                    <div class="mission-item">
                        <div class="mission-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
                            </svg>
                        </div>
                        <div>
                            <h3>Sécurité &amp; Pare-feu</h3>
                            <ul>
                                <li>Administration de pare-feu pfSense / OPNsense et FortiGate (règles de filtrage, NAT, DMZ).</li>
                                <li>Déploiement et suivi de tunnels VPN sécurisés (IPsec, WireGuard, SSL) pour le télétravail.</li>
                                <li>Participation au durcissement des serveurs et à la veille vulnérabilités (CERT-FR).</li>
                            </ul>
                        </div>
                    </div>

                    <div class="mission-item">
                        <div class="mission-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <rect x="2" y="2" width="20" height="8" rx="2" ry="2"></rect>
                                <rect x="2" y="14" width="20" height="8" rx="2" ry="2"></rect>
                                <line x1="6" y1="6" x2="6.01" y2="6"></line>
                                <line x1="6" y1="18" x2="6.01" y2="18"></line>
                            </svg>
                        </div>
                        <div>
                            <h3>Virtualisation &amp; Systèmes</h3>
                            <ul>
                                <li>Exploitation de clusters Proxmox VE et VMware ESXi (provisionnement, snapshots, ressources).</li>
                                <li>Administration Linux (Debian / Ubuntu Server, Nginx, SSH) et Windows Server (Active Directory, GPO).</li>
                                <li>Automatisation de tâches récurrentes par scripts Bash ou PowerShell.</li>
                            </ul>
                        </div>
                    </div>

                    <div class="mission-item">
                        <div class="mission-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <polyline points="22 12 18 12 15 21 9 3 6 12 2 12"></polyline>
                            </svg>
                        </div>
                        <div>
                            <h3>Sauvegardes &amp; Supervision</h3>
                            <ul>
                                <li>Suivi quotidien des sauvegardes 3-2-1 (Veeam / Proxmox Backup Server) et tests de restauration.</li>
                                <li>Configuration d'alertes et tableaux de bord sous Zabbix et Grafana.</li>
                                <li>Support technique de niveau 2 et rédaction de procédures d'exploitation claires.</li>
                            </ul>
                        </div>
                    </div>
                </div>
            </article>

            <!-- Profil recherché & Avantages -->
            <div class="two-col-cards">
                <article class="card">
                    <div class="card-header">
                        <span class="section-eyebrow">Votre profil</span>
                        <h2>Profil recherché</h2>
                    </div>
                    <ul class="check-list">
                        <li>Formation en cours <strong><?= e(APP_CONFIG['offer_level']) ?></strong>.</li>
                        <li>Solides bases en réseaux TCP/IP (adressage, sous-réseaux, VLAN, routage, DNS/DHCP).</li>
                        <li>Aisance en ligne de commande Linux et notions en administration Windows Server / AD.</li>
                        <li>Première approche de la virtualisation (Proxmox, VMware) et d'un pare-feu (pfSense/OPNsense).</li>
                        <li>Rigueur, curiosité technique, esprit d'analyse et envie d'apprendre en équipe.</li>
                    </ul>
                </article>

                <article class="card">
                    <div class="card-header">
                        <span class="section-eyebrow">Ce que nous offrons</span>
                        <h2>Conditions &amp; Avantages</h2>
                    </div>
                    <ul class="check-list">
                        <li><strong>Gratification attractive :</strong> <?= e(APP_CONFIG['offer_salary']) ?> (au-dessus du minimum légal).</li>
                        <li><strong>Durée :</strong> <?= e(APP_CONFIG['offer_duration']) ?> — <?= e(APP_CONFIG['offer_contract']) ?> (<?= e(APP_CONFIG['offer_start_period']) ?>).</li>
                        <li><strong>Encadrement dédié :</strong> suivi hebdomadaire par un ingénieur réseaux &amp; systèmes senior.</li>
                        <li><strong>Avantages :</strong> titres-restaurant, remboursement transport 50 %, matériel pro fourni.</li>
                        <li><strong>Perspectives :</strong> possibilité de poursuite en alternance ou d'embauche en fin d'études.</li>
                    </ul>
                </article>
            </div>
        </section>

        <!-- Section Candidature ou Page de clôture / maintenance -->
        <section id="candidature" class="application-section">
            <?php if (!$portalOpen): ?>
                <!-- Mode Candidatures fermées / Site en maintenance -->
                <div class="card closed-card" role="status" aria-live="polite">
                    <div class="closed-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="38" height="38" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="10"></circle>
                            <line x1="12" y1="8" x2="12" y2="12"></line>
                            <line x1="12" y1="16" x2="12.01" y2="16"></line>
                        </svg>
                    </div>
                    <span class="badge badge-danger">Portail indisponible</span>
                    <h2><?= e($settings['closed_title']) ?></h2>
                    <p class="closed-message"><?= nl2br(e($settings['closed_message'])) ?></p>
                    <div class="closed-meta">
                        <span>Dernière mise à jour : <?= e(format_date_fr($settings['updated_at'])) ?></span>
                        <span>&middot;</span>
                        <span>Contact RH : <a href="mailto:<?= e(APP_CONFIG['company_email']) ?>"><?= e(APP_CONFIG['company_email']) ?></a></span>
                    </div>
                    <div class="closed-actions">
                        <a href="admin.php" class="btn btn-secondary">Accéder à l'Espace Recruteur</a>
                    </div>
                </div>
            <?php else: ?>
                <!-- Formulaire de candidature complet -->
                <div class="card form-card">
                    <div class="form-card-header">
                        <div>
                            <span class="section-eyebrow">Candidature en ligne</span>
                            <h2>Déposer votre candidature</h2>
                            <p class="muted-text">
                                Poste : <strong><?= e(APP_CONFIG['offer_title']) ?></strong> &middot;
                                Réponse assurée sous 5 jours ouvrés.
                            </p>
                        </div>
                        <div class="counter-pill-box">
                            <span class="counter-number"><?= $candidaturesCount ?></span>
                            <span class="counter-caption"><?= $candidaturesCount > 1 ? 'candidatures reçues' : 'candidature reçue' ?></span>
                        </div>
                    </div>

                    <?php if ($dbError !== ''): ?>
                        <div class="alert alert-error" role="alert">
                            <strong>Base de données indisponible :</strong>
                            <?= e($dbError) ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($flash !== null): ?>
                        <div class="alert alert-<?= e($flash['type']) ?>" role="alert">
                            <strong><?= $flash['type'] === 'success' ? 'Candidature enregistrée :' : 'Information :' ?></strong>
                            <?= e($flash['message']) ?>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($errors)): ?>
                        <div class="alert alert-error" role="alert">
                            <strong>Veuillez corriger les points suivants :</strong>
                            <ul class="alert-list">
                                <?php foreach ($errors as $error): ?>
                                    <li><?= e($error) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>

                    <form
                        action="index.php#candidature"
                        method="post"
                        enctype="multipart/form-data"
                        class="application-form"
                        id="application-form"
                        novalidate
                    >
                        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">

                        <div class="form-grid">
                            <div class="form-group">
                                <label for="prenom">Prénom <span class="required">*</span></label>
                                <input
                                    type="text"
                                    id="prenom"
                                    name="prenom"
                                    value="<?= e($old['prenom']) ?>"
                                    placeholder="Ex. Thomas"
                                    maxlength="80"
                                    autocomplete="given-name"
                                    required
                                >
                            </div>

                            <div class="form-group">
                                <label for="nom">Nom <span class="required">*</span></label>
                                <input
                                    type="text"
                                    id="nom"
                                    name="nom"
                                    value="<?= e($old['nom']) ?>"
                                    placeholder="Ex. Lefèvre"
                                    maxlength="80"
                                    autocomplete="family-name"
                                    required
                                >
                            </div>

                            <div class="form-group">
                                <label for="email">Adresse e-mail <span class="required">*</span></label>
                                <input
                                    type="email"
                                    id="email"
                                    name="email"
                                    value="<?= e($old['email']) ?>"
                                    placeholder="prenom.nom@exemple.fr"
                                    maxlength="160"
                                    autocomplete="email"
                                    required
                                >
                            </div>

                            <div class="form-group">
                                <label for="telephone">Téléphone <span class="required">*</span></label>
                                <input
                                    type="tel"
                                    id="telephone"
                                    name="telephone"
                                    value="<?= e($old['telephone']) ?>"
                                    placeholder="06 12 34 56 78"
                                    maxlength="25"
                                    autocomplete="tel"
                                    required
                                >
                            </div>
                        </div>

                        <div class="form-group">
                            <label for="formation">Formation actuelle <span class="required">*</span></label>
                            <input
                                type="text"
                                id="formation"
                                name="formation"
                                list="formations-suggestions"
                                value="<?= e($old['formation']) ?>"
                                placeholder="Ex. BUT Réseaux & Télécommunications (3e année)"
                                maxlength="150"
                                required
                            >
                            <datalist id="formations-suggestions">
                                <option value="BUT Réseaux & Télécommunications (2e année)"></option>
                                <option value="BUT Réseaux & Télécommunications (3e année)"></option>
                                <option value="Licence Pro Administration et Sécurité des Systèmes et Réseaux"></option>
                                <option value="BTS SIO option SISR (2e année)"></option>
                                <option value="Bachelor Administrateur Systèmes, Réseaux & Sécurité"></option>
                            </datalist>
                        </div>

                        <div class="form-group">
                            <div class="label-row">
                                <label for="motivation">Lettre de motivation <span class="required">*</span></label>
                                <span class="char-counter" id="motivation-counter">0 / 5 000 caractères</span>
                            </div>
                            <textarea
                                id="motivation"
                                name="motivation"
                                rows="6"
                                maxlength="5000"
                                placeholder="Présentez votre parcours, vos compétences réseaux/systèmes, vos projets techniques ou homelab et ce qui vous motive à rejoindre NexaNet IT..."
                                required
                            ><?= e($old['motivation']) ?></textarea>
                        </div>

                        <div class="form-group">
                            <label for="cv">CV / Document complémentaire <span class="required">*</span></label>
                            <div class="file-dropzone" id="cv-dropzone">
                                <input
                                    type="file"
                                    id="cv"
                                    name="cv"
                                    required
                                >
                                <div class="file-dropzone-content">
                                    <svg viewBox="0 0 24 24" width="28" height="28" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                                        <polyline points="17 8 12 3 7 8"></polyline>
                                        <line x1="12" y1="3" x2="12" y2="15"></line>
                                    </svg>
                                    <p class="file-dropzone-title" id="cv-filename-label">
                                        Cliquez pour importer votre CV ou glissez-déposez le fichier ici
                                    </p>
                                    <p class="file-dropzone-hint">
                                        Format recommandé : PDF &middot; Taille max : <?= e(format_file_size(APP_CONFIG['max_upload_size'])) ?>
                                    </p>
                                </div>
                            </div>
                        </div>

                        <div class="form-footer">
                            <p class="form-disclaimer">
                                Les champs marqués d'un <span class="required">*</span> sont obligatoires.
                                Vos données sont uniquement utilisées par l'équipe RH de <?= e(APP_CONFIG['company_name']) ?> dans le cadre de ce recrutement.
                            </p>
                            <button type="submit" class="btn btn-primary btn-lg" id="submit-btn">
                                Envoyer ma candidature
                            </button>
                        </div>
                    </form>
                </div>
            <?php endif; ?>
        </section>

        <?= render_sql_debug_panel('index.php') ?>
    </main>

    <!-- Pied de page -->
    <footer class="site-footer">
        <div class="container footer-inner">
            <div>
                <strong><?= e(APP_CONFIG['company_name']) ?></strong> — <?= e(APP_CONFIG['company_tagline']) ?>
                <p class="footer-sub">
                    <?= e(APP_CONFIG['company_location']) ?> &middot;
                    <a href="mailto:<?= e(APP_CONFIG['company_email']) ?>"><?= e(APP_CONFIG['company_email']) ?></a>
                </p>
            </div>
            <div class="footer-links">
                <a href="#offre">Offre de stage</a>
                <a href="admin.php">Espace Recruteur</a>
            </div>
        </div>
    </footer>

    <script src="assets/js/app.js" defer></script>
</body>
</html>
