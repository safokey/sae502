-- ============================================================================
-- Script d'initialisation de la base de données MariaDB / MySQL (LAN)
-- Portail de recrutement — NexaNet IT
-- ============================================================================
-- Serveur BDD (LAN)  : 10.42.5.207
-- Serveur Web (Nginx): 10.43.5.200
--
-- Exécution directe sur le serveur BDD :
--   sudo mariadb < deploy/init-db.sql
-- Ou automatiquement via :
--   sudo bash deploy/setup-db.sh
-- ============================================================================

CREATE DATABASE IF NOT EXISTS `nexanet_recrutement`
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE `nexanet_recrutement`;

-- ----------------------------------------------------------------------------
-- Table des candidatures (métadonnées + pièce jointe binaire en MEDIUMBLOB)
-- ----------------------------------------------------------------------------
-- Note : aucune contrainte SQL n'impose le format PDF sur cv_filename,
-- cv_mime_type ou cv_content ; tout fichier (jusqu'à 16 Mo) est accepté.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `candidatures` (
    `id`               VARCHAR(40)  NOT NULL,
    `prenom`           VARCHAR(80)  NOT NULL,
    `nom`              VARCHAR(80)  NOT NULL,
    `email`            VARCHAR(160) NOT NULL,
    `telephone`        VARCHAR(25)  NOT NULL,
    `formation`        VARCHAR(150) NOT NULL,
    `motivation`       TEXT         NOT NULL,
    `cv_filename`      VARCHAR(255) NOT NULL,
    `cv_original_name` VARCHAR(255) NOT NULL,
    `cv_mime_type`     VARCHAR(120) NOT NULL DEFAULT 'application/octet-stream',
    `cv_size`          INT UNSIGNED NOT NULL,
    `cv_content`       MEDIUMBLOB   NOT NULL,
    `submitted_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    INDEX `idx_candidatures_submitted_at` (`submitted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Table des paramètres globaux du portail (ouvert / fermé)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `settings` (
    `id`             TINYINT UNSIGNED NOT NULL,
    `portal_open`    TINYINT(1)       NOT NULL DEFAULT 1,
    `closed_title`   VARCHAR(140)     NOT NULL,
    `closed_message` TEXT             NOT NULL,
    `updated_at`     DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `settings` (`id`, `portal_open`, `closed_title`, `closed_message`, `updated_at`)
VALUES (
    1,
    1,
    'Campagne de candidature clôturée',
    'Le portail de dépôt des candidatures pour le poste de Stagiaire Administrateur Réseaux & Systèmes (H/F) est actuellement fermé ou en maintenance. Merci pour votre intérêt envers NexaNet IT.',
    NOW()
)
ON DUPLICATE KEY UPDATE `id` = `id`;

-- ----------------------------------------------------------------------------
-- Utilisateur SQL dédié limité à l'IP du serveur Web Nginx (10.43.5.200)
-- ----------------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'nexanet_web'@'10.43.5.200' IDENTIFIED BY 'NexaDB_2026!';
GRANT SELECT, INSERT, UPDATE, DELETE ON `nexanet_recrutement`.* TO 'nexanet_web'@'10.43.5.200';
FLUSH PRIVILEGES;
