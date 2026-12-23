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
        Schema::dropIfExists('dpo_academy');
    }

    /**
     * DPO Academy records are intentionally deleted and cannot be restored.
     */
    public function down(): void
    {
        throw new RuntimeException('DPO Academy data was permanently deleted and cannot be restored.');
    }
};
