<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // One atomic MariaDB DDL statement. A collision stops the migration.
        DB::statement(<<<'SQL'
            CREATE TABLE category_entry_withdrawal_confirmation_versions (
                withdrawal_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
                confirmation_version SMALLINT UNSIGNED NOT NULL,
                CONSTRAINT fk_cewcv_withdrawal FOREIGN KEY (withdrawal_id)
                    REFERENCES category_entry_withdrawals (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT ck_cewcv_version CHECK (confirmation_version = 3)
            ) ENGINE=InnoDB COMMENT='galotxas:g03-b2c3:withdrawal-confirmation-versions'
            SQL);
    }

    public function down(): void
    {
        throw new LogicException('La versión de confirmación de una retirada forma parte de su evidencia permanente.');
    }
};
