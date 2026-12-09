<?php

namespace App\Providers;

use App\Enums\Role;
use App\Models\Gente\ColaboradorContrato;
use App\Models\Gente\ContratoProrroga;
use App\Models\Gente\Preaviso;
use App\Models\Seguridad\Colaborador;
use App\Models\Seguridad\ColaboradorDocumento;
use App\Models\Seguridad\CondicionSalud;
use App\Models\Seguridad\PruebaAlcoholemia;
use App\Observers\Gente\ContratoAuditoriaObserver;
use App\Policies\Gente\ColaboradorContratoPolicy;
use App\Observers\Seguridad\ColaboradorExamenObserver;
use App\Observers\Seguridad\CondicionSaludObserver;
use App\Observers\Seguridad\PruebaAlcoholemiaObserver;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Administrador has unrestricted access to every ability, including
        // ones added in the future, without needing explicit permissions.
        Gate::before(fn ($user, string $ability) => in_array($ability, [
            'viewAnyContracts',
            'viewContract',
            'manageContractFiles',
            'updateContract',
            'deleteContract',
            'deleteContractHistory',
            'finalizeContract',
            'reenterContract',
            'updateContractCargo',
            'deleteContractCargo',
        ], true) ? null : ($user->hasRole(Role::Administrador->value) ? true : null));
        Gate::policy(Colaborador::class, ColaboradorContratoPolicy::class);

        PruebaAlcoholemia::observe(PruebaAlcoholemiaObserver::class);
        CondicionSalud::observe(CondicionSaludObserver::class);
        Colaborador::observe(ColaboradorExamenObserver::class);
        ColaboradorContrato::observe(ContratoAuditoriaObserver::class);
        ContratoProrroga::observe(ContratoAuditoriaObserver::class);
        Preaviso::observe(ContratoAuditoriaObserver::class);
        ColaboradorDocumento::observe(ContratoAuditoriaObserver::class);
    }
}
