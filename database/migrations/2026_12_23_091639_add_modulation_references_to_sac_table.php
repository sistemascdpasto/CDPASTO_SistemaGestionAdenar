<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('sac')) {
            return;
        }

        $agregarModulacion = ! Schema::hasColumn('sac', 'modulacion_id');
        $agregarItem = ! Schema::hasColumn('sac', 'modulacion_item_id');

        if ($agregarModulacion || $agregarItem) {
            Schema::table('sac', function (Blueprint $table) use ($agregarModulacion, $agregarItem): void {
                if ($agregarModulacion) {
                    $table->foreignId('modulacion_id')
                        ->nullable()
                        ->after('documento_transporte')
                        ->constrained('modulaciones')
                        ->restrictOnDelete();
                }

                if ($agregarItem) {
                    $table->foreignId('modulacion_item_id')
                        ->nullable()
                        ->after('modulacion_id')
                        ->constrained('modulacion_items')
                        ->nullOnDelete();
                }
            });
        }

        if (! Schema::hasIndex('sac', ['modulacion_id', 'documento_transporte'])) {
            Schema::table('sac', function (Blueprint $table): void {
                $table->index(['modulacion_id', 'documento_transporte']);
            });
        }
    }

    /**
     * Keep these columns because they are part of the original SAC schema on fresh installations.
     */
    public function down(): void
    {
    }
};
