<?php

declare(strict_types=1);

/*
 * This file is part of LeaveFlow.
 *
 * (c) Markus Michalski <ich@markus-michalski.net>
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Optimistic-lock version columns on leave_requests and leave_entitlements';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE leave_requests ADD version INT DEFAULT 1 NOT NULL');
        $this->addSql('ALTER TABLE leave_entitlements ADD version INT DEFAULT 1 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE leave_requests DROP version');
        $this->addSql('ALTER TABLE leave_entitlements DROP version');
    }
}
