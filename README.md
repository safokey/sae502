# Portail de recrutement — NexaNet IT

Portail web de recrutement autonome en **PHP 8+ natif**, **HTML5**, **CSS3 local** (sans aucun CDN externe) et **JavaScript vanilla léger**, conçu pour être déployé immédiatement après un simple `git clone` sur un serveur Linux Ubuntu exécutant **Nginx + PHP-FPM**.

Aucune base de données (MySQL/PostgreSQL), aucun framework et aucune étape de build (Node.js/npm) ne sont nécessaires : les données sont stockées localement en JSON dans `data/` et les CV dans `uploads/`.

## Fonctionnalités

- **Portail public (`index.php`)** :
  - Présentation de l'offre unique : *Stagiaire Administrateur Réseaux & Systèmes (H/F)* — 4 mois — 950 € / mois.
  - Compteur dynamique de candidatures reçues (3 candidatures réalistes pré-remplies avec leurs CV PDF).
  - Formulaire complet de candidature avec import de CV (`uploads/`) et enregistrement dans `data/candidatures.json`.
  - Affichage automatique d'une page de clôture / maintenance lorsque le portail est désactivé depuis l'espace admin.
- **Espace Recruteur (`admin.php`)** :
  - Connexion par session PHP (identifiants centralisés dans `config.php`).
  - Tableau de bord avec statistiques, liste complète des candidats, consultation/téléchargement des CV et suppression (JSON + fichier sur disque).
  - Interrupteur pour ouvrir ou fermer publiquement le portail de candidature (`data/settings.json`) et personnaliser le message de clôture.

## Identifiants par défaut

Configurés dans `config.php` :

- **Identifiant :** `admin`
- **Mot de passe :** `NexaRH2026!`

> Pensez à modifier le nom de l'entreprise, les détails de l'offre et les identifiants dans `config.php` selon vos besoins.

## Structure du projet

```text
.
├── index.php                     # Page publique (offre + formulaire ou page fermée)
├── admin.php                     # Espace recruteur (connexion, gestion CV, ouverture/fermeture)
├── config.php                    # Configuration centralisée et fonctions utilitaires
├── assets/
│   ├── css/style.css             # Feuille de styles corporate 100 % locale
│   └── js/app.js                 # Interactions vanilla JS légères
├── data/
│   ├── candidatures.json         # 3 candidatures initiales (BUT R&T, Licence Pro, BTS SIO SISR)
│   └── settings.json             # État du portail (ouvert / fermé) et message de clôture
├── uploads/
│   ├── cv_lucas_bernard.pdf
│   ├── cv_camille_moreau.pdf
│   └── cv_yassine_benali.pdf
├── deploy/
│   ├── nginx.conf.example        # Exemple de VirtualHost Nginx HTTPS + PHP-FPM
│   └── setup-permissions.sh      # Script de mise en place des permissions www-data
├── .gitignore
└── README.md
```

## Déploiement rapide sur Ubuntu (Nginx + PHP-FPM)

### 1. Installer les paquets nécessaires

```bash
sudo apt update
sudo apt install -y git nginx php-fpm php-mbstring
```

### 2. Cloner le dépôt dans `/var/www/`

```bash
sudo git clone <URL_DE_VOTRE_DEPOT_GITHUB> /var/www/nexanet-recrutement
cd /var/www/nexanet-recrutement
```

### 3. Appliquer les permissions sur `data/` et `uploads/`

```bash
sudo bash deploy/setup-permissions.sh
```

### 4. Générer un certificat TLS (pour un lab local) ou utiliser Certbot

Exemple rapide pour un laboratoire isolé sans Internet :

```bash
sudo openssl req -x509 -nodes -days 365 -newkey rsa:2048 \
  -keyout /etc/ssl/private/nexanet-recrutement.key \
  -out /etc/ssl/certs/nexanet-recrutement.crt \
  -subj "/CN=recrutement.nexanet-it.local"
```

### 5. Configurer Nginx

```bash
sudo cp deploy/nginx.conf.example /etc/nginx/sites-available/nexanet-recrutement
sudo nano /etc/nginx/sites-available/nexanet-recrutement
```

Vérifiez en particulier le nom de domaine (`server_name`) et le socket PHP-FPM installé sur votre serveur (`ls /run/php/`, ex. `php8.3-fpm.sock` sur Ubuntu 24.04 ou `php8.1-fpm.sock` sur Ubuntu 22.04), puis activez la configuration :

```bash
sudo ln -s /etc/nginx/sites-available/nexanet-recrutement /etc/nginx/sites-enabled/
sudo nginx -t
sudo systemctl reload nginx
```

## Test rapide en local (sans Nginx)

Pour tester immédiatement l'application en local avec le serveur PHP intégré :

```bash
php -S 127.0.0.1:8080
```

Ouvrez ensuite :
- Portail public : `http://127.0.0.1:8080/`
- Espace Recruteur : `http://127.0.0.1:8080/admin.php`
