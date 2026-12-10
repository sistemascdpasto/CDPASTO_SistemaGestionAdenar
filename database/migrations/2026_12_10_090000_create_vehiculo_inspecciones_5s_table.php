<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehiculo_inspecciones_5s', function (Blueprint $table) {
            $table->id();

            // ── Origen desde la planeación ────────────────────────────────────
            $table->unsignedBigInteger('modulacion_id');
            $table->foreign('modulacion_id')->references('id')->on('modulaciones')->restrictOnDelete();

            $table->unsignedBigInteger('modulacion_item_id');
            $table->foreign('modulacion_item_id')->references('id')->on('modulacion_items')->restrictOnDelete();

            // ── Vehículo y fecha de la jornada ───────────────────────────────
            $table->string('placa', 20);
            $table->date('fecha');
            $table->string('centro', 10);

            // ── Colaborador que diligenció la inspección ─────────────────────
            $table->unsignedBigInteger('colaborador_id')->nullable();
            $table->foreign('colaborador_id')->references('id')->on('colaboradores')->nullOnDelete();
            $table->string('colaborador_nombres', 255);   // snapshot
            $table->string('colaborador_cedula', 50)->nullable();

            // ── 5S: Clasificar (Seiri) ────────────────────────────────────────
            // ¿El vehículo contiene únicamente los elementos necesarios para la jornada?
            $table->boolean('seiri_ok')->default(false);
            $table->string('seiri_observacion', 500)->nullable();

            // ── 5S: Ordenar (Seiton) ──────────────────────────────────────────
            // ¿Cada elemento tiene un lugar definido y está en su lugar?
            $table->boolean('seiton_ok')->default(false);
            $table->string('seiton_observacion', 500)->nullable();

            // ── 5S: Limpiar (Seiso) ───────────────────────────────────────────
            // ¿El vehículo se encuentra limpio por dentro y por fuera?
            $table->boolean('seiso_ok')->default(false);
            $table->string('seiso_observacion', 500)->nullable();

            // ── 5S: Estandarizar (Seiketsu) ──────────────────────────────────
            // ¿Se mantienen los estándares de señalización, EPP y dotación requeridos?
            $table->boolean('seiketsu_ok')->default(false);
            $table->string('seiketsu_observacion', 500)->nullable();

            // ── 5S: Sostener (Shitsuke) ───────────────────────────────────────
            // ¿El colaborador conoce y aplica los estándares de forma autónoma?
            $table->boolean('shitsuke_ok')->default(false);
            $table->string('shitsuke_observacion', 500)->nullable();

            // ── Observación general ───────────────────────────────────────────
            $table->text('observaciones_generales')->nullable();

            // ── Evidencias fotográficas (array JSON de paths) ─────────────────
            $table->json('evidencias')->nullable();

            $table->timestamps();

            // Una sola inspección 5S por vehículo, fecha y centro (una por jornada)
            $table->unique(['placa', 'fecha', 'centro'], 'inspeccion_5s_jornada_unique');

            $table->index(['fecha', 'centro']);
            $table->index('colaborador_id');
            $table->index('modulacion_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehiculo_inspecciones_5s');
    }
};
