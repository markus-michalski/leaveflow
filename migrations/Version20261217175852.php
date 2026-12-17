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

final class Version20261217175852 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Composite indexes on leave_requests for status/date and employee/status/date filters';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX idx_leave_requests_status_dates ON leave_requests (status, end_date, start_date)');
        $this->addSql('CREATE INDEX idx_leave_requests_employee_status_start ON leave_requests (employee_id, status, start_date)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_leave_requests_status_dates ON leave_requests');
        $this->addSql('DROP INDEX idx_leave_requests_employee_status_start ON leave_requests');
    }
}
