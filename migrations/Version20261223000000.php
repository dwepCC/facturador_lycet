<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Conexión de un sistema sin copiar tokens a mano:
 *  - api_client: código de enlace de un solo uso (solo su hash) y vencimiento.
 *  - empresa: solicitud de traspaso cuando otro sistema pide un RUC que ya tiene dueño.
 */
final class Version20261223000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Código de enlace en api_client y solicitud de traspaso en empresa';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE api_client ADD pairing_hash VARCHAR(64) DEFAULT NULL, ADD pairing_expires_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\'');
        $this->addSql('CREATE INDEX idx_api_client_pairing_hash ON api_client (pairing_hash)');
        $this->addSql('ALTER TABLE empresa ADD transfer_requested_by VARCHAR(50) DEFAULT NULL, ADD transfer_requested_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\'');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE empresa DROP transfer_requested_by, DROP transfer_requested_at');
        $this->addSql('DROP INDEX idx_api_client_pairing_hash ON api_client');
        $this->addSql('ALTER TABLE api_client DROP pairing_hash, DROP pairing_expires_at');
    }
}
