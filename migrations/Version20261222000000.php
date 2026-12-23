<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Varios sistemas sobre el mismo facturador: tabla api_client (un token por sistema) y columna
 * empresa.consumer (a qué sistema pertenece cada empresa). Todo lo que ya existe es de Tukifac.
 */
final class Version20261222000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Agrega api_client y empresa.consumer (por defecto tukifac)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE api_client (
            id INT AUTO_INCREMENT NOT NULL,
            slug VARCHAR(50) NOT NULL,
            name VARCHAR(100) NOT NULL,
            token_hash VARCHAR(64) NOT NULL,
            enabled TINYINT(1) DEFAULT 1 NOT NULL,
            webhook_url VARCHAR(500) DEFAULT NULL,
            webhook_key VARCHAR(255) DEFAULT NULL,
            created_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\',
            last_used_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\',
            UNIQUE INDEX uniq_api_client_slug (slug),
            UNIQUE INDEX uniq_api_client_token_hash (token_hash),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql("ALTER TABLE empresa ADD consumer VARCHAR(50) DEFAULT 'tukifac' NOT NULL");
        $this->addSql('CREATE INDEX idx_empresa_consumer ON empresa (consumer)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_empresa_consumer ON empresa');
        $this->addSql('ALTER TABLE empresa DROP consumer');
        $this->addSql('DROP TABLE api_client');
    }
}
