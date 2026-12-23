<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::dropIfExists('correcciones_marcaciones');
    }

    /**
     * The imported correction history is intentionally deleted and cannot be restored.
     */
    public function down(): void
    {
        throw new RuntimeException('Corrección de Marcaciones data was permanently deleted and cannot be restored.');
    }
};
