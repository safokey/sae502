# Portail de recrutement — NexaNet IT

Portail web de recrutement en **PHP 8+ natif (PDO)**, **HTML5**, **CSS3 local** (sans aucun CDN externe) et **JavaScript vanilla léger**, préconfiguré pour un déploiement immédiat après `git clone` sur :

- **Serveur Web (Nginx + PHP-FPM)** : `10.43.5.200`
- **Serveur Base de données (MariaDB LAN)** : `10.42.5.207`

Toutes les candidatures et leurs pièces jointes (`MEDIUMBLOB`) sont transmises directement vers la base MariaDB du LAN (aucun fichier candidat n'est stocké localement sur le serveur web).

## Identifiants par défaut

- **Espace Recruteur (`admin.php`)** : `admin` / `NexaRH2026!` (modifiable dans `config.php`)
- **Compte SQL (`nexanet_recrutement`)** : `nexanet_web` / `NexaDB_2026!` (limité à `10.43.5.200`, surchargeable via `DB_PASS=...`)

## Structure du projet

```text
.
├── index.php                     # Page publique (offre + formulaire ou page fermée)
├── admin.php                     # Espace recruteur (connexion, gestion dossiers, ouverture/fermeture)
├── config.php                    # Configuration centralisée, chargement .env et accès PDO MariaDB
├── .env.example                  # Modèle de configuration BDD (10.42.5.207)
├── assets/
│   ├── css/style.css             # Feuille de styles corporate 100 % locale
│   └── js/app.js                 # Interactions vanilla JS légères
├── data/
│   ├── candidatures.json         # 3 candidatures initiales (pour import en BDD)
│   └── settings.json             # Paramètres initiaux du portail
├── uploads/
│   ├── cv_lucas_bernard.pdf      # CV de démonstration (pour import en BDD)
│   ├── cv_camille_moreau.pdf
│   └── cv_yassine_benali.pdf
├── deploy/
│   ├── setup-db.sh               # Installation & config auto MariaDB sur 10.42.5.207
│   ├── setup-web.sh              # Installation & config auto Nginx + PHP-FPM + TLS sur 10.43.5.200
│   ├── init-db.sql               # Schéma SQL MariaDB (tables candidatures, settings + user)
│   ├── mariadb-lan.cnf           # Config écoute LAN MariaDB (10.42.5.207, max_allowed_packet 32M)
│   ├── nginx.conf                # VirtualHost Nginx HTTPS prêt à l'emploi (10.43.5.200)
│   ├── php-uploads.ini           # Relèvement upload_max_filesize=10M / post_max_size=12M
│   ├── seed-demo-data.php        # Import CLI des 3 candidatures de démo en BDD
│   └── setup-permissions.sh      # Permissions www-data & protection .env
├── .gitignore
└── README.md
```

## Déploiement rapide depuis GitHub

### 1. Sur le serveur Base de données (`10.42.5.207`)

```bash
sudo apt update && sudo apt install -y git
sudo git clone <URL_DE_VOTRE_DEPOT_GITHUB> /opt/nexanet-recrutement
cd /opt/nexanet-recrutement
sudo bash deploy/setup-db.sh
```

Ce script installe MariaDB, configure l'écoute sur `10.42.5.207:3306` (`max_allowed_packet = 32M`), crée la base `nexanet_recrutement`, les tables `candidatures` et `settings`, l'utilisateur `'nexanet_web'@'10.43.5.200'` et la règle UFW si UFW est actif.

### 2. Sur votre pare-feu réseau (entre `10.43.5.200` et `10.42.5.207`)

Autorisez uniquement le flux :
- **Source** : `10.43.5.200`
- **Destination** : `10.42.5.207`
- **Port** : `TCP 3306`

### 3. Sur le serveur Web Nginx (`10.43.5.200`)

```bash
sudo apt update && sudo apt install -y git
sudo git clone <URL_DE_VOTRE_DEPOT_GITHUB> /var/www/nexanet-recrutement
cd /var/www/nexanet-recrutement
sudo bash deploy/setup-web.sh
```

Ce script installe Nginx + PHP-FPM + `php-mysql`, génère `.env` et le certificat TLS auto-signé pour `10.43.5.200`, relève les limites d'upload PHP à 10 Mo, active le VirtualHost Nginx, applique les permissions, teste la connexion à `10.42.5.207:3306` et importe automatiquement les 3 candidatures de démonstration.

Accès immédiat :
- **Portail public** : `https://10.43.5.200/`
- **Espace Recruteur** : `https://10.43.5.200/admin.php`

> **Dépôt GitHub public ?** Changez le mot de passe SQL en une commande sur les deux machines sans modifier les fichiers suivis par Git :
> - Sur `10.42.5.207` : `DB_PASS="MonSuperMotDePasse!" sudo -E bash deploy/setup-db.sh`
> - Sur `10.43.5.200` : `DB_PASS="MonSuperMotDePasse!" sudo -E bash deploy/setup-web.sh`
