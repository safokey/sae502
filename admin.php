<?php
/**
 * ============================================================================
 * Espace Recruteur / Administrateur — NexaNet IT
 * ============================================================================
 *
 * Fonctionnalités :
 *  - Authentification sécurisée par session PHP (identifiants dans config.php)
 *  - Tableau de bord avec statistiques et état du portail public
 *  - Activation / désactivation de l'accessibilité publique du portail
 *    (stocké dans la table SQL `settings`)
 *  - Consultation complète des candidatures, visualisation/téléchargement
 *    des pièces jointes stockées en base (BLOB) et suppression SQL
 */

declare(strict_types=1);

define('APP_BOOTSTRAPPED', true);
require_once __DIR__ . '/config.php';

init_session();
send_security_headers();

// ============================================================================
// 1. GESTION DE LA CONSULTATION / TÉLÉCHARGEMENT DES CV (GET AUTHENTIFIÉ)
// ============================================================================

if (
    $_SERVER['REQUEST_METHOD'] === 'GET'
    && isset($_GET['action'], $_GET['id'])
    && in_array($_GET['action'], ['view', 'download'], true)
) {
    if (!is_admin_authenticated()) {
        header('Location: admin.php');
        exit;
    }

    $targetId = (string) $_GET['id'];

    try {
        $found = find_candidature_with_cv($targetId);
    } catch (Throwable $e) {
        error_log('[NexaNet][admin.php] Erreur lecture CV en BDD : ' . $e->getMessage());
        http_response_code(503);
        $msg = 'Base de données indisponible.';
        if (is_db_debug_enabled()) {
            $msg .= ' Détail SQL : ' . format_db_exception($e);
        }
        exit($msg);
    }

    if ($found === null) {
        http_response_code(404);
        exit('Document CV introuvable.');
    }

    $rawContent = $found['cv_content'] ?? '';
    $cvContent  = is_resource($rawContent) ? (string) stream_get_contents($rawContent) : (string) $rawContent;

    if ($cvContent === '') {
        http_response_code(404);
        exit('Le contenu du fichier est vide ou introuvable en base de données.');
    }

    $downloadName = basename((string) ($found['cv_original_name'] ?? $found['cv_filename'] ?? 'document'));
    $downloadName = preg_replace('/[^a-zA-Z0-9._\-]/', '_', $downloadName) ?: 'document';
    $extension    = strtolower((string) pathinfo($downloadName, PATHINFO_EXTENSION));

    // Types autorisés en aperçu inline ; tous les autres fichiers sont forcés en téléchargement binaire
    $inlineMimeMap = [
        'pdf'  => 'application/pdf',
        'txt'  => 'text/plain; charset=UTF-8',
        'png'  => 'image/png',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
    ];

    if ($_GET['action'] === 'view' && isset($inlineMimeMap[$extension])) {
        $contentType = $inlineMimeMap[$extension];
        $disposition = 'inline';
    } else {
        $contentType = 'application/octet-stream';
        $disposition = 'attachment';
    }

    header('Content-Type: ' . $contentType);
    header('Content-Disposition: ' . $disposition . '; filename="' . $downloadName . '"');
    header('Content-Length: ' . (string) strlen($cvContent));
    header('Cache-Control: private, no-store, max-age=0');

    echo $cvContent;
    exit;
}

// ============================================================================
// 2. TRAITEMENT DES ACTIONS POST (CONNEXION, DÉCONNEXION, PORTAIL, SUPPRESSION)
// ============================================================================

$loginError    = '';
$submittedUser = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');

    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        set_flash('error', 'Jeton de sécurité invalide ou expiré. Veuillez réessayer.');
        header('Location: admin.php');
        exit;
    }

    // --- Connexion administrateur ---
    if ($action === 'login') {
        $submittedUser = trim((string) ($_POST['username'] ?? ''));
        $submittedPass = (string) ($_POST['password'] ?? '');

        $validUser = hash_equals(APP_CONFIG['admin_username'], $submittedUser);
        $validPass = hash_equals(APP_CONFIG['admin_password'], $submittedPass);

        if ($validUser && $validPass) {
            session_regenerate_id(true);
            $_SESSION['admin_authenticated'] = true;
            $_SESSION['admin_username']      = $submittedUser;
            $_SESSION['admin_login_at']      = date('Y-m-d H:i:s');
            // Renouvellement du jeton CSRF après élévation de privilège
            $_SESSION['csrf_token']          = bin2hex(random_bytes(32));

            set_flash('success', 'Connexion réussie. Bienvenue dans l\'espace recruteur.');
            header('Location: admin.php');
            exit;
        }

        $loginError = 'Identifiant ou mot de passe incorrect.';
    }

    // --- Actions réservées aux administrateurs connectés ---
    elseif (is_admin_authenticated()) {
        // Déconnexion propre
        if ($action === 'logout') {
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $params = session_get_cookie_params();
                setcookie(
                    session_name(),
                    '',
                    time() - 42000,
                    $params['path'],
                    $params['domain'],
                    (bool) $params['secure'],
                    (bool) $params['httponly']
                );
            }
            session_destroy();

            header('Location: admin.php?logged_out=1');
            exit;
        }

        // Bascule de l'état du portail (Ouvert / Fermé) et mise à jour du message
        if ($action === 'update_portal') {
            try {
                $settings = load_settings();

                if (isset($_POST['toggle_mode'])) {
                    $settings['portal_open'] = !$settings['portal_open'];
                } else {
                    $settings['portal_open'] = isset($_POST['portal_open']) && $_POST['portal_open'] === '1';
                }

                if (isset($_POST['closed_title'])) {
                    $title = trim((string) $_POST['closed_title']);
                    if ($title !== '') {
                        $settings['closed_title'] = text_substr($title, 0, 140);
                    }
                }
                if (isset($_POST['closed_message'])) {
                    $message = trim((string) $_POST['closed_message']);
                    if ($message !== '') {
                        $settings['closed_message'] = text_substr($message, 0, 1000);
                    }
                }

                $settings['updated_at'] = date('Y-m-d H:i:s');

                if (save_settings($settings)) {
                    $statusLabel = $settings['portal_open']
                        ? 'Le portail public de candidature est désormais OUVERT.'
                        : 'Le portail public de candidature est désormais FERMÉ (mode indisponibilité actif).';
                    set_flash('success', $statusLabel);
                } else {
                    set_flash('error', 'Impossible de mettre à jour les paramètres dans la base de données.');
                }
            } catch (Throwable $e) {
                error_log('[NexaNet][admin.php] Erreur update_portal : ' . $e->getMessage());
                $msg = 'Erreur lors de la mise à jour de la table `settings` sur la base du LAN.';
                if (is_db_debug_enabled()) {
                    $msg .= ' Détail SQL : ' . format_db_exception($e);
                }
                set_flash('error', $msg);
            }

            stash_sql_debug_for_redirect();
            header('Location: admin.php');
            exit;
        }

        // Suppression d'une candidature en base de données (métadonnées + pièce jointe BLOB)
        if ($action === 'delete_candidature') {
            $targetId = trim((string) ($_POST['id'] ?? ''));

            try {
                $removed = delete_candidature($targetId);
                if ($removed === null) {
                    set_flash('error', 'Candidature introuvable ou déjà supprimée.');
                } else {
                    $fullName = trim((string) ($removed['prenom'] ?? '') . ' ' . (string) ($removed['nom'] ?? ''));
                    set_flash('success', 'La candidature de ' . $fullName . ' et sa pièce jointe ont été supprimées de la base de données.');
                }
            } catch (Throwable $e) {
                error_log('[NexaNet][admin.php] Erreur delete_candidature : ' . $e->getMessage());
                $msg = 'Erreur lors de la suppression en base de données.';
                if (is_db_debug_enabled()) {
                    $msg .= ' Détail SQL : ' . format_db_exception($e);
                }
                set_flash('error', $msg);
            }

            stash_sql_debug_for_redirect();
            header('Location: admin.php');
            exit;
        }
    } else {
        header('Location: admin.php');
        exit;
    }
}

$isAuthenticated = is_admin_authenticated();
$csrfToken       = get_csrf_token();
$flash           = get_flash();
if (!$isAuthenticated && $flash === null && isset($_GET['logged_out']) && $_GET['logged_out'] === '1') {
    $flash = [
        'type'    => 'info',
        'message' => 'Vous avez été déconnecté de l\'espace recruteur.',
    ];
}
$dbError      = '';
$settings     = default_settings();
$candidatures = [];

if ($isAuthenticated) {
    try {
        $settings     = load_settings();
        $candidatures = load_candidatures();
    } catch (Throwable $e) {
        error_log('[NexaNet][admin.php] Erreur lecture BDD : ' . $e->getMessage());
        $dbError = 'Impossible de joindre la base de données du LAN (' . get_db_config()['host'] . '). Vérifiez `.env`, le pare-feu et le service MariaDB.';
        if (is_db_debug_enabled()) {
            $dbError .= ' Détail SQL : ' . format_db_exception($e);
        }
    }
}

$candidaturesCount = count($candidatures);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Espace Recruteur — <?= e(APP_CONFIG['company_name']) ?></title>
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body class="<?= $isAuthenticated ? 'admin-body' : 'login-body' ?>">

<?php if (!$isAuthenticated): ?>
    <!-- ====================================================================
         ÉCRAN DE CONNEXION ADMINISTRATEUR
         ==================================================================== -->
    <main class="login-wrapper">
        <div class="login-card card">
            <div class="login-header">
                <a href="index.php" class="brand brand-centered">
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
                        <small>Espace Recruteur</small>
                    </span>
                </a>
                <h1>Connexion sécurisée</h1>
                <p class="muted-text">Authentifiez-vous pour consulter les candidatures et gérer l'ouverture du portail.</p>
            </div>

            <?php if ($flash !== null): ?>
                <div class="alert alert-<?= e($flash['type']) ?>" role="alert">
                    <?= e($flash['message']) ?>
                </div>
            <?php endif; ?>

            <?php if ($loginError !== ''): ?>
                <div class="alert alert-error" role="alert">
                    <?= e($loginError) ?>
                </div>
            <?php endif; ?>

            <form action="admin.php" method="post" class="login-form">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="action" value="login">

                <div class="form-group">
                    <label for="username">Identifiant</label>
                    <input
                        type="text"
                        id="username"
                        name="username"
                        value="<?= e($submittedUser) ?>"
                        placeholder="admin"
                        autocomplete="username"
                        required
                        autofocus
                    >
                </div>

                <div class="form-group">
                    <label for="password">Mot de passe</label>
                    <div class="password-field">
                        <input
                            type="password"
                            id="password"
                            name="password"
                            placeholder="••••••••••••"
                            autocomplete="current-password"
                            required
                        >
                        <button
                            type="button"
                            class="password-toggle"
                            data-toggle-password="password"
                            aria-label="Afficher ou masquer le mot de passe"
                        >
                            Afficher
                        </button>
                    </div>
                </div>

                <button type="submit" class="btn btn-primary btn-block btn-lg">
                    Se connecter
                </button>
            </form>

            <div class="login-footer">
                <a href="index.php" class="back-link">&larr; Retour à l'offre publique</a>
            </div>
        </div>
    </main>

<?php else: ?>
    <!-- ====================================================================
         TABLEAU DE BORD RECRUTEUR / ADMINISTRATEUR
         ==================================================================== -->
    <header class="site-header admin-header">
        <div class="container header-inner">
            <a href="admin.php" class="brand">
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
                    <small>Administration RH</small>
                </span>
            </a>

            <div class="admin-header-actions">
                <span class="admin-user-pill">
                    Connecté : <strong><?= e((string) ($_SESSION['admin_username'] ?? 'admin')) ?></strong>
                </span>
                <a href="index.php" class="btn btn-nav" target="_blank" rel="noopener">
                    Voir le portail public
                </a>
                <form action="admin.php" method="post" class="inline-form">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="action" value="logout">
                    <button type="submit" class="btn btn-danger-outline">Déconnexion</button>
                </form>
            </div>
        </div>
    </header>

    <main class="container admin-main">
        <div class="admin-page-title">
            <div>
                <span class="section-eyebrow">Tableau de bord recrutement</span>
                <h1><?= e(APP_CONFIG['offer_title']) ?></h1>
            </div>
            <span class="badge <?= $settings['portal_open'] ? 'badge-success' : 'badge-danger' ?> badge-lg">
                Portail <?= $settings['portal_open'] ? 'Ouvert' : 'Fermé' ?>
            </span>
        </div>

        <?php if ($dbError !== ''): ?>
            <div class="alert alert-error" role="alert">
                <strong>Erreur base de données :</strong> <?= e($dbError) ?>
            </div>
        <?php endif; ?>

        <?php if ($flash !== null): ?>
            <div class="alert alert-<?= e($flash['type']) ?>" role="alert">
                <?= e($flash['message']) ?>
            </div>
        <?php endif; ?>

        <!-- Cartes de statistiques -->
        <section class="stats-grid" aria-label="Statistiques du portail">
            <div class="card stat-card">
                <span class="stat-label">Candidatures reçues</span>
                <strong class="stat-value"><?= $candidaturesCount ?></strong>
                <span class="stat-sub">Stockées en base LAN (<code><?= e(get_db_config()['name']) ?></code>)</span>
            </div>

            <div class="card stat-card">
                <span class="stat-label">État du portail public</span>
                <strong class="stat-value <?= $settings['portal_open'] ? 'text-success' : 'text-danger' ?>">
                    <?= $settings['portal_open'] ? 'Ouvert' : 'Fermé' ?>
                </strong>
                <span class="stat-sub">Modifié le <?= e(format_date_fr($settings['updated_at'])) ?></span>
            </div>

            <div class="card stat-card">
                <span class="stat-label">Paramètres de l'offre</span>
                <strong class="stat-value stat-value-sm"><?= e(APP_CONFIG['offer_duration']) ?> &middot; <?= e(APP_CONFIG['offer_salary']) ?></strong>
                <span class="stat-sub">Réf. <?= e(APP_CONFIG['offer_reference']) ?></span>
            </div>
        </section>

        <!-- Contrôle d'ouverture / fermeture du portail -->
        <section class="card portal-control-card" aria-label="Gestion de l'accessibilité du portail">
            <div class="portal-control-top">
                <div>
                    <span class="section-eyebrow">Accessibilité publique</span>
                    <h2>Mode du portail de candidature</h2>
                    <p class="muted-text">
                        <?php if ($settings['portal_open']): ?>
                            Le formulaire de candidature est actuellement <strong>accessible au public</strong> sur <code>index.php</code>.
                        <?php else: ?>
                            Le formulaire est <strong>masqué</strong> et remplacé par une page d'indisponibilité / clôture sur <code>index.php</code>.
                        <?php endif; ?>
                    </p>
                </div>

                <!-- Interrupteur rapide Ouvrir / Fermer -->
                <form action="admin.php" method="post" class="portal-toggle-form">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="action" value="update_portal">
                    <input type="hidden" name="toggle_mode" value="1">
                    <button
                        type="submit"
                        class="toggle-switch-btn <?= $settings['portal_open'] ? 'is-on' : 'is-off' ?>"
                        aria-pressed="<?= $settings['portal_open'] ? 'true' : 'false' ?>"
                    >
                        <span class="toggle-track" aria-hidden="true">
                            <span class="toggle-thumb"></span>
                        </span>
                        <span class="toggle-label">
                            <?= $settings['portal_open'] ? 'Désactiver le portail (Fermer)' : 'Réactiver le portail (Ouvrir)' ?>
                        </span>
                    </button>
                </form>
            </div>

            <!-- Personnalisation du message de clôture/maintenance -->
            <details class="portal-message-details">
                <summary>Personnaliser le message affiché lorsque le portail est fermé</summary>
                <form action="admin.php" method="post" class="portal-message-form">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="action" value="update_portal">
                    <input type="hidden" name="portal_open" value="<?= $settings['portal_open'] ? '1' : '0' ?>">

                    <div class="form-group">
                        <label for="closed_title">Titre affiché en mode fermé</label>
                        <input
                            type="text"
                            id="closed_title"
                            name="closed_title"
                            value="<?= e($settings['closed_title']) ?>"
                            maxlength="140"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label for="closed_message">Message de clôture ou de maintenance</label>
                        <textarea
                            id="closed_message"
                            name="closed_message"
                            rows="3"
                            maxlength="1000"
                            required
                        ><?= e($settings['closed_message']) ?></textarea>
                    </div>

                    <button type="submit" class="btn btn-secondary">Enregistrer le message</button>
                </form>
            </details>
        </section>

        <!-- Liste complète des candidatures -->
        <section class="candidates-section" aria-label="Liste des candidatures">
            <div class="candidates-toolbar">
                <div>
                    <h2>Candidatures reçues (<?= $candidaturesCount ?>)</h2>
                    <p class="muted-text">Triées de la plus récente à la plus ancienne.</p>
                </div>

                <?php if ($candidaturesCount > 0): ?>
                    <div class="search-box">
                        <label for="candidate-search" class="sr-only">Rechercher un candidat</label>
                        <input
                            type="search"
                            id="candidate-search"
                            placeholder="Filtrer par nom, formation, e-mail..."
                            autocomplete="off"
                        >
                    </div>
                <?php endif; ?>
            </div>

            <?php if ($candidaturesCount === 0): ?>
                <div class="card empty-state">
                    <h3>Aucune candidature enregistrée</h3>
                    <p class="muted-text">Les nouvelles candidatures soumises depuis le portail public apparaîtront ici automatiquement.</p>
                </div>
            <?php else: ?>
                <div class="candidates-list" id="candidates-list">
                    <?php foreach ($candidatures as $cand): ?>
                        <?php
                            $id           = (string) ($cand['id'] ?? '');
                            $prenom       = (string) ($cand['prenom'] ?? '');
                            $nom          = (string) ($cand['nom'] ?? '');
                            $fullName     = trim($prenom . ' ' . $nom);
                            $initials     = strtoupper(text_substr($prenom, 0, 1) . text_substr($nom, 0, 1));
                            $email        = (string) ($cand['email'] ?? '');
                            $telephone    = (string) ($cand['telephone'] ?? '');
                            $formation    = (string) ($cand['formation'] ?? '');
                            $motivation   = (string) ($cand['motivation'] ?? '');
                            $cvFilename   = (string) ($cand['cv_filename'] ?? '');
                            $cvOriginal   = (string) ($cand['cv_original_name'] ?? $cvFilename);
                            $cvMime       = (string) ($cand['cv_mime_type'] ?? 'application/octet-stream');
                            $cvSize       = (int) ($cand['cv_size'] ?? 0);
                            $submittedAt  = (string) ($cand['submitted_at'] ?? '');
                            $cvExists     = $cvSize > 0;
                            $searchIndex  = text_lower($fullName . ' ' . $email . ' ' . $telephone . ' ' . $formation . ' ' . $cvOriginal . ' ' . $cvMime);
                        ?>
                        <article class="card candidate-card" data-search="<?= e($searchIndex) ?>">
                            <div class="candidate-header">
                                <div class="candidate-identity">
                                    <span class="avatar" aria-hidden="true"><?= e($initials ?: '?') ?></span>
                                    <div>
                                        <h3><?= e($fullName) ?></h3>
                                        <span class="badge badge-info"><?= e($formation) ?></span>
                                    </div>
                                </div>
                                <div class="candidate-meta-right">
                                    <span class="candidate-date">Reçue le <?= e(format_date_fr($submittedAt)) ?></span>
                                    <code class="candidate-id"><?= e($id) ?></code>
                                </div>
                            </div>

                            <div class="candidate-details-grid">
                                <div class="detail-item">
                                    <span class="detail-label">Adresse e-mail</span>
                                    <a href="mailto:<?= e($email) ?>"><?= e($email) ?></a>
                                </div>
                                <div class="detail-item">
                                    <span class="detail-label">Téléphone</span>
                                    <a href="tel:<?= e(preg_replace('/\s+/', '', $telephone) ?? $telephone) ?>"><?= e($telephone) ?></a>
                                </div>
                                <div class="detail-item">
                                    <span class="detail-label">Pièce jointe (CV)</span>
                                    <?php if ($cvExists): ?>
                                        <span>
                                            <?= e($cvOriginal) ?>
                                            <small class="muted-text">(<?= e(format_file_size($cvSize)) ?> &middot; <?= e($cvMime) ?>)</small>
                                        </span>
                                    <?php else: ?>
                                        <span class="text-danger">Pièce jointe absente en base</span>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <div class="candidate-motivation">
                                <span class="detail-label">Lettre de motivation</span>
                                <div class="motivation-box">
                                    <?= nl2br(e($motivation)) ?>
                                </div>
                            </div>

                            <div class="candidate-actions">
                                <div class="cv-actions">
                                    <?php if ($cvExists): ?>
                                        <a
                                            href="admin.php?action=view&amp;id=<?= rawurlencode($id) ?>"
                                            target="_blank"
                                            rel="noopener"
                                            class="btn btn-primary btn-sm"
                                        >
                                            Consulter le CV
                                        </a>
                                        <a
                                            href="admin.php?action=download&amp;id=<?= rawurlencode($id) ?>"
                                            class="btn btn-secondary btn-sm"
                                        >
                                            Télécharger
                                        </a>
                                    <?php else: ?>
                                        <span class="btn btn-secondary btn-sm is-disabled" aria-disabled="true">CV indisponible</span>
                                    <?php endif; ?>
                                </div>

                                <form
                                    action="admin.php"
                                    method="post"
                                    class="inline-form"
                                    data-confirm="Confirmer la suppression définitive de la candidature de <?= e($fullName) ?> ainsi que de son fichier CV ?"
                                >
                                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                    <input type="hidden" name="action" value="delete_candidature">
                                    <input type="hidden" name="id" value="<?= e($id) ?>">
                                    <button type="submit" class="btn btn-danger-outline btn-sm">
                                        Supprimer
                                    </button>
                                </form>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>

                <div class="card empty-state is-hidden" id="no-search-results">
                    <h3>Aucun candidat ne correspond à votre filtre</h3>
                    <p class="muted-text">Essayez avec un autre nom, prénom ou intitulé de formation.</p>
                </div>
            <?php endif; ?>
        </section>

        <?= render_sql_debug_panel('admin.php') ?>
    </main>
<?php endif; ?>

    <script src="assets/js/app.js" defer></script>
</body>
</html>
