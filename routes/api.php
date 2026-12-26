<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\PersonController;
use App\Http\Controllers\Api\V1\GeoController;
use App\Http\Controllers\Api\V1\IntegrationController;
use App\Http\Controllers\Api\V1\ChangelogController;
use App\Http\Controllers\Api\V1\PersonGroupController;
use App\Http\Controllers\Api\V1\CnaeController;
use App\Http\Controllers\Api\V1\NeighborhoodController;
use App\Http\Controllers\Api\V1\DeveloperController;
use App\Http\Controllers\Api\V1\ClusterController;
use App\Http\Controllers\Api\V1\DepotTypeController;
use App\Http\Controllers\Api\V1\DepotController;
use App\Http\Controllers\Api\V1\MaterialCategoryController;
use App\Http\Controllers\Api\V1\UnitController;
use App\Http\Controllers\Api\V1\MaterialOwnerController;
use App\Http\Controllers\Api\V1\OwnerMaterialController;
use App\Http\Controllers\Api\V1\MaterialController;
use App\Http\Controllers\Api\V1\StockController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\RoleController;
use App\Http\Controllers\Api\V1\PermissionController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\OpenApiController;

// Únicas rotas públicas da API
Route::prefix('v1/auth')->group(function () {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('logout', [AuthController::class, 'logout']);
});

// Todas as demais rotas exigem sessão autenticada
Route::prefix('v1')->middleware('auth')->group(function () {
    Route::get('auth/me', [AuthController::class, 'me']);

    // APIs e Integrações (CNPJá, ViaCEP, Catálogo de Serviços)
    Route::get('integrations/list', [IntegrationController::class, 'list'])->middleware('permission:integrations.view');
    Route::get('integrations/cnpj/{tax_id}', [IntegrationController::class, 'cnpj'])->middleware('permission:integrations.execute');

    // Geografia e Referências Canônicas (leitura livre: alimenta os seletores dos formulários)
    Route::get('states', [GeoController::class, 'states']);
    Route::post('states', [GeoController::class, 'storeState'])->middleware('permission:basics.geo');
    Route::put('states/{state}', [GeoController::class, 'updateState'])->middleware('permission:basics.geo');
    Route::delete('states/{state}', [GeoController::class, 'destroyState'])->middleware('permission:basics.geo');

    Route::get('cities', [GeoController::class, 'cities']);
    Route::post('cities', [GeoController::class, 'storeCity'])->middleware('permission:basics.geo');
    Route::put('cities/{city}', [GeoController::class, 'updateCity'])->middleware('permission:basics.geo');
    Route::delete('cities/{city}', [GeoController::class, 'destroyCity'])->middleware('permission:basics.geo');
    Route::get('genders', [GeoController::class, 'genders']);
    Route::get('cep/{postal_code}', [GeoController::class, 'cep'])->middleware('permission:integrations.execute');

    // Cadastros Básicos
    Route::apiResource('person-groups', PersonGroupController::class)
        ->middlewareFor(['store', 'update', 'destroy'], 'permission:basics.groups');
    Route::apiResource('cnaes', CnaeController::class)
        ->middlewareFor(['store', 'update', 'destroy'], 'permission:basics.cnae');
    Route::apiResource('neighborhoods', NeighborhoodController::class)
        ->middlewareFor(['store', 'update', 'destroy'], 'permission:basics.geo');

    // Pessoas
    Route::apiResource('people', PersonController::class)
        ->middlewareFor(['index', 'show'], 'permission:people.view')
        ->middlewareFor('store', 'permission:people.create')
        ->middlewareFor('update', 'permission:people.edit')
        ->middlewareFor('destroy', 'permission:people.delete');
    Route::patch('people/{person}/toggle-status', [PersonController::class, 'toggleStatus'])->middleware('permission:people.edit');

    // Gestão de Usuários, Papéis de Usuários e Permissões
    Route::middleware('can:admin')->group(function () {
        Route::apiResource('users', UserController::class);
        Route::patch('users/{user}/toggle-status', [UserController::class, 'toggleStatus']);
        Route::apiResource('roles', RoleController::class);
        Route::get('permissions', [PermissionController::class, 'index']);
    });

    // Suprimentos, Depósitos Físicos & Clusters Regionais (Sprint 2 - WMS)
    Route::apiResource('clusters', ClusterController::class)
        ->middlewareFor(['index', 'show'], 'permission:supplies.view')
        ->middlewareFor(['store', 'update', 'destroy'], 'permission:supplies.clusters.manage');
    Route::apiResource('depot-types', DepotTypeController::class)
        ->middlewareFor(['index', 'show'], 'permission:supplies.view')
        ->middlewareFor(['store', 'update', 'destroy'], 'permission:supplies.depots.manage');
    Route::apiResource('depots', DepotController::class)
        ->middlewareFor(['index', 'show'], 'permission:supplies.view')
        ->middlewareFor(['store', 'update', 'destroy'], 'permission:supplies.depots.manage');
    Route::apiResource('units', UnitController::class)
        ->middlewareFor(['index', 'show'], 'permission:supplies.view')
        ->middlewareFor(['store', 'update', 'destroy'], 'permission:supplies.materials.manage');
    Route::apiResource('material-categories', MaterialCategoryController::class)
        ->middlewareFor(['index', 'show'], 'permission:supplies.view')
        ->middlewareFor(['store', 'update', 'destroy'], 'permission:supplies.materials.manage');
    Route::apiResource('material-owners', MaterialOwnerController::class)
        ->middlewareFor(['index', 'show'], 'permission:supplies.view')
        ->middlewareFor(['store', 'update', 'destroy'], 'permission:supplies.owners.manage');
    Route::get('material-owners/{materialOwner}/materials/template', [OwnerMaterialController::class, 'template'])->middleware('permission:supplies.view');
    Route::post('material-owners/{materialOwner}/materials/preview', [OwnerMaterialController::class, 'preview'])->middleware('permission:supplies.owners.manage');
    Route::post('material-owners/{materialOwner}/materials/import', [OwnerMaterialController::class, 'import'])->middleware('permission:supplies.owners.manage');
    Route::apiResource('material-owners.materials', OwnerMaterialController::class)->parameters([
        'material-owners' => 'materialOwner',
        'materials' => 'ownerMaterial',
    ])
        ->middlewareFor(['index', 'show'], 'permission:supplies.view')
        ->middlewareFor(['store', 'update', 'destroy'], 'permission:supplies.owners.manage');
    Route::get('materials/units', [MaterialController::class, 'units'])->middleware('permission:supplies.view');
    Route::get('materials/import-template', [MaterialController::class, 'downloadTemplate'])->middleware('permission:supplies.view');
    Route::post('materials/import', [MaterialController::class, 'import'])->middleware('permission:supplies.materials.manage');
    Route::apiResource('materials', MaterialController::class)
        ->middlewareFor(['index', 'show'], 'permission:supplies.view')
        ->middlewareFor(['store', 'update', 'destroy'], 'permission:supplies.materials.manage');

    // Operações e Posição Regional de Estoque
    Route::prefix('stock')->group(function () {
        Route::get('regional-position', [StockController::class, 'regionalPosition'])->middleware('permission:supplies.view');
        Route::get('balances', [StockController::class, 'balances'])->middleware('permission:supplies.view');
        Route::get('serials', [StockController::class, 'serials'])->middleware('permission:supplies.view');
        Route::post('movement', [StockController::class, 'movement'])->middleware('permission:supplies.movements.create,supplies.transfers.create');
        Route::post('transfer', [StockController::class, 'transfer'])->middleware('permission:supplies.transfers.create');
        Route::post('entry', [StockController::class, 'entry'])->middleware('permission:supplies.movements.create');
        Route::post('attachments', [StockController::class, 'uploadAttachment'])->middleware('permission:supplies.movements.create,supplies.transfers.create');
        Route::get('movements', [StockController::class, 'movements'])->middleware('permission:supplies.view');
        Route::get('documents', [StockController::class, 'documents'])->middleware('permission:supplies.view');
        Route::get('documents/{protocol}', [StockController::class, 'documentDetail'])->middleware('permission:supplies.view');
    });

    // Funil Operacional (Tarefas -> Chamados -> Acionamentos)
    Route::prefix('operations')->middleware('permission:operations.view')->group(function () {
        Route::get('catalogs', [\App\Http\Controllers\Api\V1\Operations\OperationsCatalogController::class, 'index']);

        // Tarefas (Inbox Universal & Kanban)
        Route::get('tasks/{id}/comments', [\App\Http\Controllers\Api\V1\Operations\TaskController::class, 'comments']);
        Route::post('tasks/{id}/comments', [\App\Http\Controllers\Api\V1\Operations\TaskController::class, 'addComment'])->middleware('permission:operations.manage');
        Route::patch('tasks/{id}/assign', [\App\Http\Controllers\Api\V1\Operations\TaskController::class, 'assign'])->middleware('permission:operations.manage');
        Route::patch('tasks/{id}/status', [\App\Http\Controllers\Api\V1\Operations\TaskController::class, 'updateStatus'])->middleware('permission:operations.manage');
        Route::post('tasks/{id}/promote', [\App\Http\Controllers\Api\V1\Operations\TaskController::class, 'promote'])->middleware('permission:operations.manage');
        Route::apiResource('tasks', \App\Http\Controllers\Api\V1\Operations\TaskController::class)
            ->middlewareFor(['store', 'update'], 'permission:operations.manage')
            ->middlewareFor('destroy', 'permission:operations.delete');

        // Chamados (Tickets & SLA)
        Route::post('tickets/{id}/dispatch', [\App\Http\Controllers\Api\V1\Operations\TicketController::class, 'dispatch'])->middleware('permission:operations.manage');
        Route::apiResource('tickets', \App\Http\Controllers\Api\V1\Operations\TicketController::class)
            ->middlewareFor(['store', 'update'], 'permission:operations.manage')
            ->middlewareFor('destroy', 'permission:operations.delete');

        // Acionamentos de Campo (Dispatches & FSM)
        Route::patch('dispatches/{id}/advance-status', [\App\Http\Controllers\Api\V1\Operations\DispatchController::class, 'advanceStatus'])->middleware('permission:operations.manage');
        Route::apiResource('dispatches', \App\Http\Controllers\Api\V1\Operations\DispatchController::class)->except(['update'])
            ->middlewareFor('store', 'permission:operations.manage')
            ->middlewareFor('destroy', 'permission:operations.delete');
    });

    // Change-log Vivo
    Route::get('changelog', [ChangelogController::class, 'index'])->middleware('permission:changelog.view');

    // Documentação da API (OpenAPI 3.1)
    Route::get('docs/openapi.json', [OpenApiController::class, 'spec'])->middleware('permission:developer.access');

    // Configurações do Sistema (Meu Perfil & Negócio / Tenant)
    Route::prefix('settings')->group(function () {
        // Perfil do Usuário Autenticado
        Route::get('profile', [\App\Http\Controllers\Api\V1\Settings\ProfileController::class, 'show']);
        Route::put('profile', [\App\Http\Controllers\Api\V1\Settings\ProfileController::class, 'update']);
        Route::put('profile/password', [\App\Http\Controllers\Api\V1\Settings\ProfileController::class, 'updatePassword']);
        Route::post('profile/avatar', [\App\Http\Controllers\Api\V1\Settings\ProfileController::class, 'uploadAvatar']);
        Route::delete('profile/avatar', [\App\Http\Controllers\Api\V1\Settings\ProfileController::class, 'removeAvatar']);

        // Negócio / Tenant (Empresa)
        Route::get('tenant', [\App\Http\Controllers\Api\V1\Settings\TenantSettingsController::class, 'show']);
        Route::put('tenant', [\App\Http\Controllers\Api\V1\Settings\TenantSettingsController::class, 'update']);
        Route::post('tenant/logo', [\App\Http\Controllers\Api\V1\Settings\TenantSettingsController::class, 'uploadLogo']);
        Route::delete('tenant/logo', [\App\Http\Controllers\Api\V1\Settings\TenantSettingsController::class, 'removeLogo']);
        Route::post('tenant/favicon', [\App\Http\Controllers\Api\V1\Settings\TenantSettingsController::class, 'uploadFavicon']);
        Route::delete('tenant/favicon', [\App\Http\Controllers\Api\V1\Settings\TenantSettingsController::class, 'removeFavicon']);
    });

    // Ferramentas de Desenvolvedor / Sandbox
    Route::prefix('dev')->middleware('can:admin')->group(function () {
        Route::get('stats', [DeveloperController::class, 'stats']);
        Route::post('reset', [DeveloperController::class, 'reset']);
        Route::post('populate-people', [DeveloperController::class, 'populatePeople']);
    });
});
