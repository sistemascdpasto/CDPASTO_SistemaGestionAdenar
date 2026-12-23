<?php

namespace Tests\Feature\Gente;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ContratoProrrogasForeignKeyMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_adds_the_contrato_foreign_key_when_it_is_missing(): void
    {
        $foreignKey = $this->contratoForeignKey();
        $this->assertNotNull($foreignKey);

        Schema::table('contrato_prorrogas', function (Blueprint $table) use ($foreignKey): void {
            $table->dropForeign($foreignKey['columns']);
        });

        $this->assertNull($this->contratoForeignKey());

        $this->migration()->up();

        $this->assertSame(
            'colaborador_contratos',
            $this->contratoForeignKey()['foreign_table'] ?? null,
        );
    }

    public function test_it_replaces_an_existing_contrato_foreign_key(): void
    {
        $this->assertNotNull($this->contratoForeignKey());

        $this->migration()->up();

        $foreignKeys = collect(Schema::getForeignKeys('contrato_prorrogas'))
            ->filter(fn (array $foreignKey): bool => ($foreignKey['columns'] ?? []) === ['contrato_id']);

        $this->assertCount(1, $foreignKeys);
        $this->assertSame('colaborador_contratos', $foreignKeys->first()['foreign_table']);
    }

    public function test_down_restores_the_nullable_foreign_key_when_it_is_missing(): void
    {
        $foreignKey = $this->contratoForeignKey();
        $this->assertNotNull($foreignKey);

        Schema::table('contrato_prorrogas', function (Blueprint $table) use ($foreignKey): void {
            $table->dropForeign($foreignKey['columns']);
        });

        $this->migration()->down();

        $this->assertSame(
            'colaborador_contratos',
            $this->contratoForeignKey()['foreign_table'] ?? null,
        );

        $contratoId = collect(Schema::getColumns('contrato_prorrogas'))
            ->first(fn (array $column): bool => $column['name'] === 'contrato_id');

        $this->assertTrue($contratoId['nullable']);
    }

    private function contratoForeignKey(): ?array
    {
        return collect(Schema::getForeignKeys('contrato_prorrogas'))
            ->first(fn (array $foreignKey): bool => ($foreignKey['columns'] ?? []) === ['contrato_id']);
    }

    private function migration(): object
    {
        return require database_path(
            'migrations/2026_12_04_160100_make_contrato_id_required_on_contrato_prorrogas_table.php',
        );
    }
}
