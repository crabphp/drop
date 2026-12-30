<?php

declare(strict_types=1);

use Crab\Contracts\Database\Migration;
use Crab\Contracts\Database\Schema;
use Crab\Contracts\Database\Table;

return new class implements Migration {
    public function up(Schema $schema): void
    {
        // Both stay null for files sent with a single PUT, which includes every file from before.
        $schema->table('files', static function (Table $table): void {
            $table->text('upload_id')->nullable();
            $table->bigInteger('part_size')->nullable();
        });
    }

    public function down(Schema $schema): void
    {
        $schema->table('files', static function (Table $table): void {
            $table->dropColumn('upload_id', 'part_size');
        });
    }
};
