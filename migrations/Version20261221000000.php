<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Catalogue des fichiers de référence et suivi de leur distribution par worker.
 *
 * - reference_file : un enregistrement par fichier de référence (image QEMU, ISO,
 *   template LXC) avec révision et date de purge du staging front ;
 * - worker_file : un enregistrement par couple (reference_file, config_worker)
 *   décrivant l'état de la copie sur chaque worker.
 */
final class Version20261221000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create reference_file and worker_file tables for distributed reference files';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'CREATE TABLE reference_file (
                id INT AUTO_INCREMENT NOT NULL,
                file_type VARCHAR(16) NOT NULL,
                filename VARCHAR(255) NOT NULL,
                size_bytes BIGINT DEFAULT NULL,
                sha256 CHAR(64) DEFAULT NULL,
                origin VARCHAR(32) NOT NULL,
                source_worker_ip VARCHAR(64) DEFAULT NULL,
                revision CHAR(36) NOT NULL,
                front_purged_at DATETIME DEFAULT NULL,
                status VARCHAR(24) NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                INDEX idx_reference_file_type_filename (file_type, filename),
                UNIQUE INDEX uniq_reference_file_type_filename (file_type, filename),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB'
        );

        $this->addSql(
            'CREATE TABLE worker_file (
                id INT AUTO_INCREMENT NOT NULL,
                reference_file_id INT NOT NULL,
                worker_id INT NOT NULL,
                status VARCHAR(16) NOT NULL,
                source VARCHAR(32) DEFAULT NULL,
                observed_size BIGINT DEFAULT NULL,
                observed_sha256 CHAR(64) DEFAULT NULL,
                attempts INT DEFAULT 0 NOT NULL,
                last_error LONGTEXT DEFAULT NULL,
                copied_at DATETIME DEFAULT NULL,
                last_verified_at DATETIME DEFAULT NULL,
                INDEX idx_worker_file_worker_status (worker_id, status),
                UNIQUE INDEX uniq_worker_file_reference_worker (reference_file_id, worker_id),
                PRIMARY KEY(id),
                CONSTRAINT FK_worker_file_reference_file FOREIGN KEY (reference_file_id) REFERENCES reference_file (id) ON DELETE CASCADE,
                CONSTRAINT FK_worker_file_worker FOREIGN KEY (worker_id) REFERENCES config_worker (id) ON DELETE CASCADE
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB'
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE worker_file');
        $this->addSql('DROP TABLE reference_file');
    }
}
