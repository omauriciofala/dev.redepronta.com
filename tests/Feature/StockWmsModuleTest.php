<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Depot;
use App\Models\DepotCluster;
use App\Models\Material;
use App\Models\MaterialOwner;
use App\Models\Person;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\StockSerial;
use App\Models\Unit;
use App\Services\Stock\ClusterStockService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class StockWmsModuleTest extends TestCase
{
    use RefreshDatabase;

    protected Account $account;
    protected Person $requesterPerson;
    protected MaterialOwner $owner;
    protected Unit $unitUnd;
    protected Unit $unitMt;
    protected DepotCluster $cluster;
    protected Depot $centralDepot;
    protected Depot $baseDepot;
    protected Depot $secondaryDepot;
    protected Material $materialOnu;
    protected Material $materialCable;

    protected function setUp(): void
    {
        parent::setUp();

        // Garante suporte a foreign keys no SQLite em memória
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('PRAGMA foreign_keys = ON;');
        }

        $this->account = Account::create([
            'name' => 'Rede Pronta Matriz',
            'subdomain' => 'matriz',
            'document' => '12.345.678/0001-90',
            'status' => 'active',
        ]);
        $this->signIn($this->account);

        $this->unitUnd = Unit::firstOrCreate(['code' => 'UND'], ['name' => 'Unidade']);
        $this->unitMt = Unit::firstOrCreate(['code' => 'MT'], ['name' => 'Metro']);

        // Tipos de Depósito Padrão
        \App\Models\DepotType::create([
            'account_id' => $this->account->id,
            'code' => 'CENTRAL',
            'name' => 'Almoxarifado Central',
            'description' => 'Depósito principal',
            'is_active' => true,
        ]);
        \App\Models\DepotType::create([
            'account_id' => $this->account->id,
            'code' => 'REGIONAL_BASE',
            'name' => 'Base Regional',
            'description' => 'Base operacional regional',
            'is_active' => true,
        ]);
        \App\Models\DepotType::create([
            'account_id' => $this->account->id,
            'code' => 'LAB_REPAIR',
            'name' => 'Laboratório de Reparo',
            'description' => 'Laboratório de manutenção',
            'is_active' => true,
        ]);

        // Categorias de Material Padrão
        \App\Models\MaterialCategory::create([
            'account_id' => $this->account->id,
            'name' => 'Ativos de Rede',
            'code' => 'ATIVOS',
            'color' => '#3B82F6',
            'is_active' => true,
        ]);
        \App\Models\MaterialCategory::create([
            'account_id' => $this->account->id,
            'name' => 'Cabos & Fibras',
            'code' => 'CABOS',
            'color' => '#FC6714',
            'is_active' => true,
        ]);

        // Proprietário Padrão Regional (vínculo obrigatório da Posição Regional)
        $this->requesterPerson = Person::create([
            'account_id' => $this->account->id,
            'name' => 'Operadora Parceira Telecom',
            'document_number' => '11.222.333/0001-44',
            'status' => 'active',
            'is_requester' => true,
        ]);

        $this->owner = MaterialOwner::create([
            'account_id' => $this->account->id,
            'person_id' => $this->requesterPerson->id,
            'code' => 'PROP-PADRAO',
            'name' => 'Proprietário Padrão Regional',
            'is_active' => true,
        ]);

        // 1. Posição Regional
        $this->cluster = DepotCluster::create([
            'account_id' => $this->account->id,
            'owner_id' => $this->owner->id,
            'code' => 'REG-CAMPINAS',
            'name' => 'Posição Regional Campinas',
            'description' => 'Região Metropolitana de Campinas e RMC',
            'color' => '#FC6714',
            'is_active' => true,
        ]);

        // 2. Depósitos físicos: Central, Base Regional e Depósito Avançado
        $this->centralDepot = Depot::create([
            'account_id' => $this->account->id,
            'cluster_id' => $this->cluster->id,
            'code' => 'ALMOX-CENTRAL',
            'name' => 'Almoxarifado Central Matriz',
            'type' => 'CENTRAL',
            'is_active' => true,
        ]);

        $this->baseDepot = Depot::create([
            'account_id' => $this->account->id,
            'cluster_id' => $this->cluster->id,
            'code' => 'BASE-CPS',
            'name' => 'Base Operacional Campinas',
            'type' => 'REGIONAL_BASE',
            'is_active' => true,
        ]);

        $this->secondaryDepot = Depot::create([
            'account_id' => $this->account->id,
            'cluster_id' => $this->cluster->id,
            'code' => 'DEP-SUMARE',
            'name' => 'Depósito Avançado Sumaré',
            'type' => 'REGIONAL_BASE',
            'is_active' => true,
        ]);

        // 3. Materiais: ONU (com serial) e Cabo Drop (sem serial)
        $this->materialOnu = Material::create([
            'account_id' => $this->account->id,
            'unit_id' => $this->unitUnd->id,
            'code' => 'ONU-XPON-GIGA',
            'name' => 'ONU XPON Bridge / Router Gigabit',
            'category' => 'Ativos de Rede',
            'has_serial' => true,
            'unit_cost' => 125.00,
            'min_stock' => 10,
            'is_active' => true,
        ]);

        $this->materialCable = Material::create([
            'account_id' => $this->account->id,
            'unit_id' => $this->unitMt->id,
            'code' => 'CABO-DROP-1FO',
            'name' => 'Cabo Óptico Drop 1FO Compacto',
            'category' => 'Cabos',
            'has_serial' => false,
            'unit_cost' => 0.85,
            'min_stock' => 500,
            'is_active' => true,
        ]);
    }

    /**
     * Testa o cálculo em tempo real do Saldo da Posição Regional.
     */
    public function test_cluster_stock_service_calculates_regional_position_balance(): void
    {
        $service = app(ClusterStockService::class);

        // Insere 2000 metros de cabo na Base Regional
        StockBalance::create([
            'account_id' => $this->account->id,
            'depot_id' => $this->baseDepot->id,
            'material_id' => $this->materialCable->id,
            'quantity' => 2000,
            'reserved_quantity' => 100,
        ]);

        // Insere 300 metros de cabo no Depósito Avançado
        StockBalance::create([
            'account_id' => $this->account->id,
            'depot_id' => $this->secondaryDepot->id,
            'material_id' => $this->materialCable->id,
            'quantity' => 300,
            'reserved_quantity' => 0,
        ]);

        // Insere itens serializados na Base
        StockBalance::create([
            'account_id' => $this->account->id,
            'depot_id' => $this->baseDepot->id,
            'material_id' => $this->materialOnu->id,
            'quantity' => 5,
            'reserved_quantity' => 0,
        ]);

        StockSerial::create([
            'account_id' => $this->account->id,
            'material_id' => $this->materialOnu->id,
            'current_depot_id' => $this->baseDepot->id,
            'serial_number' => 'ALCLB001',
            'status' => 'IN_STOCK',
        ]);
        StockSerial::create([
            'account_id' => $this->account->id,
            'material_id' => $this->materialOnu->id,
            'current_depot_id' => $this->baseDepot->id,
            'serial_number' => 'ALCLB002',
            'status' => 'IN_STOCK',
        ]);

        // Insere itens serializados no Depósito Avançado
        StockBalance::create([
            'account_id' => $this->account->id,
            'depot_id' => $this->secondaryDepot->id,
            'material_id' => $this->materialOnu->id,
            'quantity' => 2,
            'reserved_quantity' => 0,
        ]);
        StockSerial::create([
            'account_id' => $this->account->id,
            'material_id' => $this->materialOnu->id,
            'current_depot_id' => $this->secondaryDepot->id,
            'serial_number' => 'ALCLB003',
            'status' => 'IN_STOCK',
        ]);

        $result = $service->calculateClusterStock($this->cluster->id, $this->account->id);

        $this->assertEquals('Posição Regional Campinas', $result['cluster']['name']);
        $this->assertEquals(2, $result['summary']['total_materials']);
        $this->assertEquals(3, $result['summary']['depots_count']);

        // Encontra o cabo
        $cableData = collect($result['materials'])->firstWhere('material_id', $this->materialCable->id);
        $this->assertNotNull($cableData);
        $this->assertEquals(2300, $cableData['total_quantity']);
        $this->assertEquals(2200, $cableData['available_quantity']); // 2300 - 100 reservado

        // Encontra o equipamento serializado
        $onuData = collect($result['materials'])->firstWhere('material_id', $this->materialOnu->id);
        $this->assertNotNull($onuData);
        $this->assertEquals(7, $onuData['total_quantity']);
        $this->assertEquals(3, $onuData['serials_in_stock']); // 2 na base + 1 no depósito avançado
    }

    /**
     * Testa transferência atômica de material convencional entre depósitos (Central -> Base).
     */
    public function test_transfer_conventional_material_between_depots(): void
    {
        $service = app(ClusterStockService::class);

        // Prepara saldo inicial na Central
        StockBalance::create([
            'account_id' => $this->account->id,
            'depot_id' => $this->centralDepot->id,
            'material_id' => $this->materialCable->id,
            'quantity' => 5000,
            'reserved_quantity' => 0,
        ]);
        StockBalance::create([
            'account_id' => $this->account->id,
            'depot_id' => $this->baseDepot->id,
            'material_id' => $this->materialCable->id,
            'quantity' => 0,
            'reserved_quantity' => 0,
        ]);

        $movement = $service->transfer([
            'source_depot_id' => $this->centralDepot->id,
            'destination_depot_id' => $this->baseDepot->id,
            'material_id' => $this->materialCable->id,
            'quantity' => 1500,
            'document_ref' => 'REQ-001',
            'notes' => 'Abastecimento da base regional',
        ], $this->account->id);

        $this->assertEquals('TRANSFER', $movement->movement_type);
        $this->assertEquals(1500, $movement->quantity);

        // Checa saldo na Central (deve ter baixado para 3500)
        $sourceBal = StockBalance::where('depot_id', $this->centralDepot->id)
            ->where('material_id', $this->materialCable->id)
            ->first();
        $this->assertEquals(3500, $sourceBal->quantity);

        // Checa saldo na Base (deve ter subido para 1500)
        $destBal = StockBalance::where('depot_id', $this->baseDepot->id)
            ->where('material_id', $this->materialCable->id)
            ->first();
        $this->assertEquals(1500, $destBal->quantity);
    }

    /**
     * Testa que transferência com saldo insuficiente gera exceção e não altera saldo.
     */
    public function test_transfer_fails_when_insufficient_stock(): void
    {
        $service = app(ClusterStockService::class);

        StockBalance::create([
            'account_id' => $this->account->id,
            'depot_id' => $this->centralDepot->id,
            'material_id' => $this->materialCable->id,
            'quantity' => 100,
            'reserved_quantity' => 0,
        ]);

        $this->expectException(ValidationException::class);

        $service->transfer([
            'source_depot_id' => $this->centralDepot->id,
            'destination_depot_id' => $this->baseDepot->id,
            'material_id' => $this->materialCable->id,
            'quantity' => 500, // Maior que 100 disponível
        ], $this->account->id);
    }

    /**
     * Testa transferência de materiais serializados (Central -> Depósito Avançado) atualizando a localização dos números de série.
     */
    public function test_transfer_serialized_materials_updates_serial_location(): void
    {
        $service = app(ClusterStockService::class);

        // Saldo inicial de 3 itens serializados na Central
        StockBalance::create([
            'account_id' => $this->account->id,
            'depot_id' => $this->centralDepot->id,
            'material_id' => $this->materialOnu->id,
            'quantity' => 3,
            'reserved_quantity' => 0,
        ]);
        StockBalance::create([
            'account_id' => $this->account->id,
            'depot_id' => $this->secondaryDepot->id,
            'material_id' => $this->materialOnu->id,
            'quantity' => 0,
            'reserved_quantity' => 0,
        ]);

        $s1 = StockSerial::create([
            'account_id' => $this->account->id,
            'material_id' => $this->materialOnu->id,
            'current_depot_id' => $this->centralDepot->id,
            'serial_number' => 'SERIAL-TEST-001',
            'status' => 'IN_STOCK',
        ]);
        $s2 = StockSerial::create([
            'account_id' => $this->account->id,
            'material_id' => $this->materialOnu->id,
            'current_depot_id' => $this->centralDepot->id,
            'serial_number' => 'SERIAL-TEST-002',
            'status' => 'IN_STOCK',
        ]);

        // Transfere 2 itens serializados para o Depósito Avançado
        $movement = $service->transfer([
            'source_depot_id' => $this->centralDepot->id,
            'destination_depot_id' => $this->secondaryDepot->id,
            'material_id' => $this->materialOnu->id,
            'quantity' => 2,
            'serial_ids' => [$s1->id, $s2->id],
            'notes' => 'Transferência para base avançada',
        ], $this->account->id);

        $this->assertEquals(2, $movement->serials->count());

        // Verifica seriais agora apontando para o depósito de destino
        $s1->refresh();
        $s2->refresh();
        $this->assertEquals($this->secondaryDepot->id, $s1->current_depot_id);
        $this->assertEquals($this->secondaryDepot->id, $s2->current_depot_id);

        // Verifica saldos
        $sourceBal = StockBalance::where('depot_id', $this->centralDepot->id)->where('material_id', $this->materialOnu->id)->first();
        $destBal = StockBalance::where('depot_id', $this->secondaryDepot->id)->where('material_id', $this->materialOnu->id)->first();
        $this->assertEquals(1, $sourceBal->quantity);
        $this->assertEquals(2, $destBal->quantity);
    }

    /**
     * Testa integridade referencial estrita ON DELETE RESTRICT (tentativa de excluir cluster com depósito deve falhar).
     */
    public function test_strict_foreign_key_on_delete_restrict_prevents_cluster_deletion(): void
    {
        $this->expectException(QueryException::class);

        // Tentativa de deletar fisicamente um cluster pai com depósitos filhos vinculados
        DB::table('depot_clusters')->where('id', $this->cluster->id)->delete();
    }

    /**
     * Testa endpoints da API de Estoque.
     */
    public function test_stock_api_endpoints(): void
    {
        // 1. Posição Regional
        $response = $this->getJson('/api/v1/stock/regional-position');
        $response->assertStatus(200);
        $response->assertJsonStructure(['data']);

        // 2. Catálogo de Materiais
        $responseMat = $this->getJson('/api/v1/materials');
        $responseMat->assertStatus(200);
        $responseMat->assertJsonStructure(['data']);

        // 3. Depósitos
        $responseDep = $this->getJson('/api/v1/depots');
        $responseDep->assertStatus(200);
        $responseDep->assertJsonStructure(['data']);

        // 4. Clusters
        $responseCl = $this->getJson('/api/v1/clusters');
        $responseCl->assertStatus(200);
        $responseCl->assertJsonStructure(['data']);

        // 5. Unidades de Medida
        $responseUnits = $this->getJson('/api/v1/materials/units');
        $responseUnits->assertStatus(200);
        $responseUnits->assertJsonStructure(['data']);
    }

    /**
     * Testa criação de depósito com sanitização de campos opcionais vazios.
     */
    public function test_can_create_depot_successfully(): void
    {
        $payload = [
            'cluster_id' => $this->cluster->id,
            'name' => 'Novo Almoxarifado Zona Norte',
            'code' => 'DEP-ZN',
            'type' => 'REGIONAL_BASE',
            'responsible_person_id' => '',
            'city_id' => '',
            'description' => 'Depósito de apoio operacional Zona Norte',
            'is_active' => true,
        ];

        $response = $this->postJson('/api/v1/depots', $payload);

        $response->assertStatus(201);
        $response->assertJsonPath('data.name', 'Novo Almoxarifado Zona Norte');
        $response->assertJsonPath('data.code', 'DEP-ZN');
        $response->assertJsonPath('data.type', 'REGIONAL_BASE');
        $response->assertJsonPath('data.responsible_person_id', null);
        $response->assertJsonPath('data.city_id', null);

        $this->assertDatabaseHas('depots', [
            'name' => 'Novo Almoxarifado Zona Norte',
            'code' => 'DEP-ZN',
            'cluster_id' => $this->cluster->id,
        ]);
    }

    /**
     * Testa atualização de depósito existente.
     */
    public function test_can_update_depot_successfully(): void
    {
        $payload = [
            'cluster_id' => $this->cluster->id,
            'name' => 'Almoxarifado Central Matriz Renovado',
            'code' => 'ALMOX-CENTRAL-MOD',
            'type' => 'CENTRAL',
            'description' => 'Atualizado para testes',
            'is_active' => true,
        ];

        $response = $this->putJson("/api/v1/depots/{$this->centralDepot->id}", $payload);

        $response->assertStatus(200);
        $response->assertJsonPath('data.name', 'Almoxarifado Central Matriz Renovado');
        $response->assertJsonPath('data.code', 'ALMOX-CENTRAL-MOD');

        $this->centralDepot->refresh();
        $this->assertEquals('Almoxarifado Central Matriz Renovado', $this->centralDepot->name);
        $this->assertEquals('ALMOX-CENTRAL-MOD', $this->centralDepot->code);
    }

    /**
     * Testa validação obrigatória ao cadastrar depósito.
     */
    public function test_create_depot_validation_fails_when_fields_missing(): void
    {
        $response = $this->postJson('/api/v1/depots', []);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['cluster_id', 'name', 'code', 'type']);
    }

    /**
     * Testa bloqueio de exclusão de depósito quando houver saldo em estoque.
     */
    public function test_depot_cannot_be_deleted_if_has_stock_balance(): void
    {
        StockBalance::create([
            'account_id' => $this->account->id,
            'depot_id' => $this->secondaryDepot->id,
            'material_id' => $this->materialCable->id,
            'quantity' => 150.00,
        ]);

        $response = $this->deleteJson("/api/v1/depots/{$this->secondaryDepot->id}");

        $response->assertStatus(422);
        $this->assertDatabaseHas('depots', ['id' => $this->secondaryDepot->id]);
    }

    /**
     * Testa listagem de tipos de depósito.
     */
    public function test_can_list_depot_types(): void
    {
        $response = $this->getJson('/api/v1/depot-types');

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'data' => [
                '*' => ['id', 'name', 'code', 'description', 'is_active', 'depots_count'],
            ],
        ]);
    }

    /**
     * Testa criação de um novo tipo de depósito.
     */
    public function test_can_create_depot_type(): void
    {
        $payload = [
            'name' => 'Depósito de Transbordo',
            'code' => 'TRANSBORDO',
            'description' => 'Área de transbordo temporário de cargas',
            'is_active' => true,
        ];

        $response = $this->postJson('/api/v1/depot-types', $payload);

        $response->assertStatus(201);
        $response->assertJsonPath('data.code', 'TRANSBORDO');
        $response->assertJsonPath('data.name', 'Depósito de Transbordo');

        $this->assertDatabaseHas('depot_types', [
            'code' => 'TRANSBORDO',
            'name' => 'Depósito de Transbordo',
        ]);
    }

    /**
     * Testa exclusão de tipo de depósito em uso deve ser bloqueada.
     */
    public function test_cannot_delete_depot_type_in_use(): void
    {
        $type = \App\Models\DepotType::where('code', 'CENTRAL')->first();

        $response = $this->deleteJson("/api/v1/depot-types/{$type->id}");

        $response->assertStatus(422);
        $this->assertDatabaseHas('depot_types', ['id' => $type->id]);
    }

    /**
     * Testa criação de depósito com tipo personalizado e pessoa responsável.
     */
    public function test_can_create_depot_with_custom_type_and_responsible_person(): void
    {
        $person = \App\Models\Person::create([
            'account_id' => $this->account->id,
            'name' => 'Carlos Gestor Almoxarifado',
            'document_number' => '111.222.333-44',
            'status' => 'active',
            'role' => 'Gestor WMS',
        ]);

        $customType = \App\Models\DepotType::create([
            'account_id' => $this->account->id,
            'name' => 'Depósito de Quarentena',
            'code' => 'QUARENTENA',
            'is_active' => true,
        ]);

        $payload = [
            'cluster_id' => $this->cluster->id,
            'name' => 'Galpão de Quarentena RMC',
            'code' => 'GALPAO-QUAR-01',
            'type' => 'QUARENTENA',
            'responsible_person_id' => $person->id,
            'is_active' => true,
        ];

        $response = $this->postJson('/api/v1/depots', $payload);

        $response->assertStatus(201);
        $response->assertJsonPath('data.type', 'QUARENTENA');
        $response->assertJsonPath('data.responsible_person_id', $person->id);
        $response->assertJsonPath('data.responsible_person.name', 'Carlos Gestor Almoxarifado');

        $this->assertDatabaseHas('depots', [
            'code' => 'GALPAO-QUAR-01',
            'type' => 'QUARENTENA',
            'responsible_person_id' => $person->id,
        ]);
    }

    /**
     * Testa listagem de unidades de medida.
     */
    public function test_can_list_units(): void
    {
        $response = $this->getJson('/api/v1/units');

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'data' => [
                '*' => ['id', 'code', 'name', 'is_active', 'materials_count'],
            ],
        ]);
    }

    /**
     * Testa criação de nova unidade de medida.
     */
    public function test_can_create_unit(): void
    {
        $payload = [
            'code' => 'KG',
            'name' => 'Quilograma',
            'is_active' => true,
        ];

        $response = $this->postJson('/api/v1/units', $payload);

        $response->assertStatus(201);
        $response->assertJsonPath('data.code', 'KG');
        $response->assertJsonPath('data.name', 'Quilograma');

        $this->assertDatabaseHas('units', [
            'code' => 'KG',
            'name' => 'Quilograma',
        ]);
    }

    /**
     * Testa bloqueio de exclusão de unidade vinculada a material.
     */
    public function test_cannot_delete_unit_in_use(): void
    {
        // $this->unitUnd está vinculada ao $this->materialOnu
        $response = $this->deleteJson("/api/v1/units/{$this->unitUnd->id}");

        $response->assertStatus(422);
        $this->assertDatabaseHas('units', ['id' => $this->unitUnd->id]);
    }

    /**
     * Testa listagem de categorias de material.
     */
    public function test_can_list_material_categories(): void
    {
        $response = $this->getJson('/api/v1/material-categories');

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'data' => [
                '*' => ['id', 'name', 'code', 'description', 'color', 'is_active', 'materials_count'],
            ],
        ]);
    }

    /**
     * Testa criação de nova categoria de material.
     */
    public function test_can_create_material_category(): void
    {
        $payload = [
            'name' => 'Ferramentas de Fusão Óptica',
            'code' => 'FERRAMENTAS_FUSAO',
            'description' => 'Máquinas de fusão e clivadores de alta precisão',
            'color' => '#8B5CF6',
            'is_active' => true,
        ];

        $response = $this->postJson('/api/v1/material-categories', $payload);

        $response->assertStatus(201);
        $response->assertJsonPath('data.name', 'Ferramentas de Fusão Óptica');
        $response->assertJsonPath('data.code', 'FERRAMENTAS_FUSAO');

        $this->assertDatabaseHas('material_categories', [
            'name' => 'Ferramentas de Fusão Óptica',
            'code' => 'FERRAMENTAS_FUSAO',
        ]);
    }

    /**
     * Testa bloqueio de exclusão de categoria com materiais vinculados.
     */
    public function test_cannot_delete_material_category_in_use(): void
    {
        // $this->materialOnu tem category = 'Ativos de Rede'
        $category = \App\Models\MaterialCategory::where('name', 'Ativos de Rede')->first();

        $response = $this->deleteJson("/api/v1/material-categories/{$category->id}");

        $response->assertStatus(422);
        $this->assertDatabaseHas('material_categories', ['id' => $category->id]);
    }

    /**
     * Testa listagem de proprietários de materiais.
     */
    public function test_can_list_material_owners(): void
    {
        $response = $this->getJson('/api/v1/material-owners');

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'data' => [],
        ]);
    }

    /**
     * Testa criação de proprietário e garantia de que a pessoa vinculada receba o papel de solicitante.
     */
    public function test_can_create_material_owner_and_ensures_person_is_requester(): void
    {
        $person = \App\Models\Person::create([
            'account_id' => $this->account->id,
            'name' => 'Operadora Parceira Telecom',
            'document_number' => '44.555.666/0001-77',
            'status' => 'active',
            'is_requester' => false,
        ]);

        $this->assertFalse($person->is_requester);

        $payload = [
            'person_id' => $person->id,
            'code' => 'PROP-VIVO',
            'name' => 'Telefônica Brasil S.A. / Vivo',
            'description' => 'Equipamentos de comodato de fibra óptica',
            'is_active' => true,
        ];

        $response = $this->postJson('/api/v1/material-owners', $payload);

        $response->assertStatus(201);
        $response->assertJsonPath('data.code', 'PROP-VIVO');
        $response->assertJsonPath('data.name', 'Telefônica Brasil S.A. / Vivo');
        $response->assertJsonPath('data.person_id', $person->id);
        $response->assertJsonPath('data.person.is_requester', true);

        // Verifica que a pessoa agora é solicitante no banco
        $person->refresh();
        $this->assertTrue($person->is_requester);

        $this->assertDatabaseHas('material_owners', [
            'code' => 'PROP-VIVO',
            'person_id' => $person->id,
        ]);
    }

    /**
     * Testa exclusão de proprietário de materiais.
     */
    public function test_can_delete_material_owner(): void
    {
        $person = \App\Models\Person::create([
            'account_id' => $this->account->id,
            'name' => 'Claro Solicitante Provedor',
            'document_number' => '55.666.777/0001-88',
            'status' => 'active',
            'is_requester' => true,
        ]);

        $owner = \App\Models\MaterialOwner::create([
            'account_id' => $this->account->id,
            'person_id' => $person->id,
            'code' => 'PROP-CLARO',
            'name' => 'Claro Telecom Participações',
            'is_active' => true,
        ]);

        $response = $this->deleteJson("/api/v1/material-owners/{$owner->id}");

        $response->assertStatus(200);
        $this->assertSoftDeleted('material_owners', ['id' => $owner->id]);
    }

    /**
     * Testa que a criação de posição regional falha quando o proprietário não é informado.
     */
    public function test_cluster_creation_fails_without_owner_id(): void
    {
        $payload = [
            'name' => 'Posição Regional Sem Dono',
            'code' => 'REG-NO-OWNER',
            'description' => 'Teste sem vínculo de proprietário',
            'is_active' => true,
        ];

        $response = $this->postJson('/api/v1/clusters', $payload);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['owner_id']);
    }

    /**
     * Testa criação de posição regional com proprietário obrigatório com sucesso.
     */
    public function test_can_create_cluster_with_owner_id(): void
    {
        $payload = [
            'owner_id' => $this->owner->id,
            'name' => 'Posição Regional Ribeirão Preto',
            'code' => 'REG-RIBEIRAO',
            'description' => 'Região de Ribeirão e cidades vizinhas',
            'color' => '#10B981',
            'is_active' => true,
        ];

        $response = $this->postJson('/api/v1/clusters', $payload);

        $response->assertStatus(201);
        $response->assertJsonPath('data.name', 'Posição Regional Ribeirão Preto');
        $response->assertJsonPath('data.owner_id', $this->owner->id);
        $response->assertJsonPath('data.owner.code', $this->owner->code);

        $this->assertDatabaseHas('depot_clusters', [
            'code' => 'REG-RIBEIRAO',
            'owner_id' => $this->owner->id,
        ]);
    }

    /**
     * Testa que não é permitido criar posição regional com proprietário inexistente.
     */
    public function test_cluster_cannot_be_created_with_invalid_owner_id(): void
    {
        $payload = [
            'owner_id' => 999999,
            'name' => 'Posição Regional Dono Invalido',
            'code' => 'REG-INVALID',
            'is_active' => true,
        ];

        $response = $this->postJson('/api/v1/clusters', $payload);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['owner_id']);
    }

    /**
     * Testa atualização do proprietário de uma posição regional.
     */
    public function test_can_update_cluster_owner(): void
    {
        $personNovo = Person::create([
            'account_id' => $this->account->id,
            'name' => 'Novo Solicitante TIM',
            'document_number' => '99.888.777/0001-66',
            'status' => 'active',
            'is_requester' => true,
        ]);

        $novoOwner = MaterialOwner::create([
            'account_id' => $this->account->id,
            'person_id' => $personNovo->id,
            'code' => 'PROP-TIM',
            'name' => 'TIM Brasil S.A.',
            'is_active' => true,
        ]);

        $payload = [
            'owner_id' => $novoOwner->id,
            'name' => $this->cluster->name,
            'code' => $this->cluster->code,
            'is_active' => true,
        ];

        $response = $this->putJson("/api/v1/clusters/{$this->cluster->id}", $payload);

        $response->assertStatus(200);
        $response->assertJsonPath('data.owner_id', $novoOwner->id);
        $response->assertJsonPath('data.owner.code', 'PROP-TIM');

        $this->assertDatabaseHas('depot_clusters', [
            'id' => $this->cluster->id,
            'owner_id' => $novoOwner->id,
        ]);
    }

    /**
     * Testa validação do tipo de movimentação no endpoint unificado.
     */
    public function test_movement_endpoint_validates_type(): void
    {
        $response = $this->postJson('/api/v1/stock/movement', [
            'movement_type' => 'INVALIDO',
            'material_id' => $this->materialCable->id,
            'quantity' => 10,
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['movement_type']);
    }

    /**
     * Testa movimentação do tipo Entrada (ENTRY).
     */
    public function test_can_execute_entry_movement(): void
    {
        $initialBalance = StockBalance::where('account_id', $this->account->id)
            ->where('depot_id', $this->centralDepot->id)
            ->where('material_id', $this->materialCable->id)
            ->value('quantity') ?? 0;

        $response = $this->postJson('/api/v1/stock/movement', [
            'movement_type' => 'ENTRY',
            'destination_depot_id' => $this->centralDepot->id,
            'material_id' => $this->materialCable->id,
            'quantity' => 500.0,
            'document_ref' => 'NF-10293',
            'notes' => 'Entrada de compra de cabos de fibra',
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('data.movement_type', 'ENTRY');
        $response->assertJsonPath('data.destination_depot_id', $this->centralDepot->id);

        $newBalance = StockBalance::where('account_id', $this->account->id)
            ->where('depot_id', $this->centralDepot->id)
            ->where('material_id', $this->materialCable->id)
            ->value('quantity');

        $this->assertEquals($initialBalance + 500.0, (float)$newBalance);
    }

    /**
     * Testa movimentação do tipo Saída (EXIT).
     */
    public function test_can_execute_exit_movement(): void
    {
        // Garante saldo no depósito central
        $balance = StockBalance::firstOrCreate(
            ['account_id' => $this->account->id, 'depot_id' => $this->centralDepot->id, 'material_id' => $this->materialCable->id],
            ['quantity' => 0, 'reserved_quantity' => 0]
        );
        $balance->update(['quantity' => 300.0]);

        $response = $this->postJson('/api/v1/stock/movement', [
            'movement_type' => 'EXIT',
            'source_depot_id' => $this->centralDepot->id,
            'material_id' => $this->materialCable->id,
            'quantity' => 100.0,
            'document_ref' => 'OS-5542',
            'notes' => 'Saída para atendimento de rede externa',
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('data.movement_type', 'EXIT');
        $response->assertJsonPath('data.source_depot_id', $this->centralDepot->id);

        $balance->refresh();
        $this->assertEquals(200.0, (float)$balance->quantity);
    }

    /**
     * Testa movimentação do tipo Devolução (RETURN).
     */
    public function test_can_execute_return_movement(): void
    {
        $bal = StockBalance::firstOrCreate(
            ['account_id' => $this->account->id, 'depot_id' => $this->centralDepot->id, 'material_id' => $this->materialCable->id],
            ['quantity' => 0, 'reserved_quantity' => 0]
        );
        $bal->update(['quantity' => 100.0]);

        $response = $this->postJson('/api/v1/stock/movement', [
            'movement_type' => 'RETURN',
            'source_depot_id' => $this->centralDepot->id,
            'material_id' => $this->materialCable->id,
            'quantity' => 50.0,
            'document_ref' => 'RET-001',
            'notes' => 'Devolução de cabo ao proprietário',
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('data.movement_type', 'RETURN');
        $response->assertJsonPath('data.source_depot_id', $this->centralDepot->id);
        $response->assertJsonPath('data.destination_depot_id', null);

        $newBalance = StockBalance::where('account_id', $this->account->id)
            ->where('depot_id', $this->centralDepot->id)
            ->where('material_id', $this->materialCable->id)
            ->value('quantity');

        $this->assertEquals(50.0, (float)$newBalance);
    }

    /**
     * Testa movimentação do tipo Transferência (TRANSFER) via endpoint unificado.
     */
    public function test_can_execute_transfer_movement_via_unified_endpoint(): void
    {
        $sourceBal = StockBalance::firstOrCreate(
            ['account_id' => $this->account->id, 'depot_id' => $this->centralDepot->id, 'material_id' => $this->materialCable->id],
            ['quantity' => 0, 'reserved_quantity' => 0]
        );
        $sourceBal->update(['quantity' => 200.0]);

        $destBal = StockBalance::firstOrCreate(
            ['account_id' => $this->account->id, 'depot_id' => $this->baseDepot->id, 'material_id' => $this->materialCable->id],
            ['quantity' => 0, 'reserved_quantity' => 0]
        );
        $destBal->update(['quantity' => 0.0]);

        $response = $this->postJson('/api/v1/stock/movement', [
            'movement_type' => 'TRANSFER',
            'source_depot_id' => $this->centralDepot->id,
            'destination_depot_id' => $this->baseDepot->id,
            'material_id' => $this->materialCable->id,
            'quantity' => 80.0,
            'document_ref' => 'TRF-098',
            'notes' => 'Transferência entre depósitos',
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('data.movement_type', 'TRANSFER');
        $response->assertJsonPath('data.source_depot_id', $this->centralDepot->id);
        $response->assertJsonPath('data.destination_depot_id', $this->baseDepot->id);

        $sourceBal->refresh();
        $destBal->refresh();
        $this->assertEquals(120.0, (float)$sourceBal->quantity);
        $this->assertEquals(80.0, (float)$destBal->quantity);
    }

    /**
     * Testa movimentação em lote (grid) com múltiplos materiais (convencional e serializado) em transação atômica.
     */
    public function test_can_execute_batch_movement_with_multiple_grid_items(): void
    {
        $payload = [
            'movement_type' => 'ENTRY',
            'destination_depot_id' => $this->centralDepot->id,
            'document_ref' => 'LOTE-GRID-001',
            'notes' => 'Recebimento de lote com múltiplos itens na grid',
            'items' => [
                [
                    'material_id' => $this->materialCable->id,
                    'quantity' => 250.0,
                ],
                [
                    'material_id' => $this->materialOnu->id,
                    'quantity' => 2,
                    'serials' => ['GPON-LOTE-001', 'GPON-LOTE-002'],
                ],
            ],
        ];

        $response = $this->postJson('/api/v1/stock/movement', $payload);

        $response->assertStatus(201);
        $response->assertJsonStructure(['message', 'data']);

        // Verifica que o cabo teve o saldo incrementado
        $cableBalance = StockBalance::where('account_id', $this->account->id)
            ->where('depot_id', $this->centralDepot->id)
            ->where('material_id', $this->materialCable->id)
            ->value('quantity');
        $this->assertGreaterThanOrEqual(250.0, (float)$cableBalance);

        // Verifica que os seriais da ONU foram criados no depósito destino
        $this->assertDatabaseHas('stock_serials', [
            'account_id' => $this->account->id,
            'serial_number' => 'GPON-LOTE-001',
            'current_depot_id' => $this->centralDepot->id,
            'status' => 'IN_STOCK',
        ]);
        $this->assertDatabaseHas('stock_serials', [
            'account_id' => $this->account->id,
            'serial_number' => 'GPON-LOTE-002',
            'current_depot_id' => $this->centralDepot->id,
            'status' => 'IN_STOCK',
        ]);
    }

    /**
     * Testa que a movimentação em lote falha atomicamente se um dos itens serializados não tiver os seriais correspondentes.
     */
    public function test_batch_movement_fails_when_serialized_item_has_insufficient_serials(): void
    {
        $payload = [
            'movement_type' => 'ENTRY',
            'destination_depot_id' => $this->centralDepot->id,
            'items' => [
                [
                    'material_id' => $this->materialCable->id,
                    'quantity' => 100.0,
                ],
                [
                    'material_id' => $this->materialOnu->id,
                    'quantity' => 3, // Solicitado 3
                    'serials' => ['GPON-ONLY-ONE'], // Informado apenas 1
                ],
            ],
        ];

        $response = $this->postJson('/api/v1/stock/movement', $payload);

        $response->assertStatus(422);

        // Garante que o serial não foi criado (rollback atômico total)
        $this->assertDatabaseMissing('stock_serials', [
            'serial_number' => 'GPON-ONLY-ONE',
        ]);
    }

    /**
     * Testa que é possível fazer upload de anexos (documentos ou fotos) para movimentação de estoque.
     */
    public function test_can_upload_attachment_for_stock_movement(): void
    {
        Storage::fake('public');

        $file = UploadedFile::fake()->create('nota_fiscal_eletronica.pdf', 500, 'application/pdf');

        $response = $this->postJson('/api/v1/stock/attachments', [
            'file' => $file,
            'description' => 'Comprovante Fiscal',
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'message',
                'data' => [
                    'file_name',
                    'file_path',
                    'file_type',
                    'file_size',
                    'url',
                ],
            ]);

        $path = $response->json('data.file_path');
        $this->assertNotEmpty($path);
        Storage::disk('public')->assertExists($path);
    }

    /**
     * Testa que a movimentação de estoque persiste com precisão número do documento, datas,
     * recebedor, motorista, anotações e anexos (fotos/documentos).
     */
    public function test_stock_movement_persists_extended_fields_receiver_driver_and_attachments(): void
    {
        Storage::fake('public');

        // Cria recebedor e motorista
        $receiver = Person::create([
            'account_id' => $this->account->id,
            'name' => 'Carlos Recebedor da Silva',
            'document_number' => '11122233344',
            'role' => 'Almoxarife',
            'status' => 'active',
        ]);

        $driver = Person::create([
            'account_id' => $this->account->id,
            'name' => 'Marcos Motorista Transportador',
            'document_number' => '55566677788',
            'role' => 'Motorista',
            'status' => 'active',
        ]);

        $payload = [
            'movement_type' => 'ENTRY',
            'destination_depot_id' => $this->centralDepot->id,
            'document_number' => 'NF-998877',
            'document_date' => '2026-09-08',
            'movement_date' => '2026-09-10',
            'receiver_person_id' => $receiver->id,
            'driver_person_id' => $driver->id,
            'notes' => 'Carga conferida com lacre intacto pelo motorista e recebedor.',
            'attachments' => [
                [
                    'file_name' => 'danfe_998877.pdf',
                    'file_path' => "stock_attachments/{$this->account->id}/danfe.pdf",
                    'file_type' => 'application/pdf',
                    'file_size' => 1024,
                    'description' => 'Documento Fiscal DANFE',
                ],
                [
                    'file_name' => 'foto_carga_caminhao.jpg',
                    'file_path' => "stock_attachments/{$this->account->id}/foto.jpg",
                    'file_type' => 'image/jpeg',
                    'file_size' => 2048,
                    'description' => 'Foto da carga conferida',
                ],
            ],
            'items' => [
                [
                    'material_id' => $this->materialCable->id,
                    'quantity' => 300,
                ],
            ],
        ];

        $response = $this->postJson('/api/v1/stock/movement', $payload);

        $response->assertStatus(201);

        // Valida no banco de dados na tabela stock_movements
        $this->assertDatabaseHas('stock_movements', [
            'account_id' => $this->account->id,
            'movement_type' => 'ENTRY',
            'destination_depot_id' => $this->centralDepot->id,
            'document_number' => 'NF-998877',
            'document_date' => '2026-09-08 00:00:00',
            'receiver_person_id' => $receiver->id,
            'driver_person_id' => $driver->id,
            'notes' => 'Carga conferida com lacre intacto pelo motorista e recebedor.',
        ]);

        // Valida anexos gravados na tabela stock_movement_attachments
        $this->assertDatabaseHas('stock_movement_attachments', [
            'account_id' => $this->account->id,
            'file_name' => 'danfe_998877.pdf',
            'file_path' => "stock_attachments/{$this->account->id}/danfe.pdf",
        ]);

        $this->assertDatabaseHas('stock_movement_attachments', [
            'account_id' => $this->account->id,
            'file_name' => 'foto_carga_caminhao.jpg',
            'file_path' => "stock_attachments/{$this->account->id}/foto.jpg",
        ]);

        // Valida que o endpoint de listagem retorna os relacionamentos
        $listResponse = $this->getJson('/api/v1/stock/movements');
        $listResponse->assertStatus(200);

        $firstMovement = $listResponse->json('data.0');
        $this->assertEquals('NF-998877', $firstMovement['document_number']);
        $this->assertEquals($receiver->id, $firstMovement['receiver']['id']);
        $this->assertEquals('Carlos Recebedor da Silva', $firstMovement['receiver']['name']);
        $this->assertEquals($driver->id, $firstMovement['driver']['id']);
        $this->assertEquals('Marcos Motorista Transportador', $firstMovement['driver']['name']);
        $this->assertCount(2, $firstMovement['attachments']);
    }

    /**
     * Testa cadastro de material com controle de Lote / Metragem (track_batch e tracking_type = BATCH).
     */
    public function test_can_create_material_with_batch_tracking(): void
    {
        $response = $this->postJson('/api/v1/materials', [
            'unit_id' => $this->unitMt->id,
            'code' => 'CABO-DROP-LOTE',
            'name' => 'Cabo Drop Óptico 1FO com Rastreamento de Lote',
            'category' => 'Cabos & Fibras',
            'track_batch' => true,
            'tracking_type' => 'BATCH',
            'has_serial' => false,
            'unit_cost' => 0.65,
            'min_stock' => 1000,
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('data.code', 'CABO-DROP-LOTE');
        $response->assertJsonPath('data.track_batch', true);
        $response->assertJsonPath('data.has_serial', false);
        $response->assertJsonPath('data.tracking_type', 'BATCH');

        $this->assertDatabaseHas('materials', [
            'account_id' => $this->account->id,
            'code' => 'CABO-DROP-LOTE',
            'track_batch' => true,
            'has_serial' => false,
            'tracking_type' => 'BATCH',
        ]);
    }

    /**
     * Testa atualização de material existente para controle de Lote / Metragem.
     */
    public function test_can_update_material_to_batch_tracking(): void
    {
        $response = $this->putJson("/api/v1/materials/{$this->materialCable->id}", [
            'unit_id' => $this->materialCable->unit_id,
            'code' => $this->materialCable->code,
            'name' => $this->materialCable->name,
            'category' => $this->materialCable->category,
            'track_batch' => true,
            'tracking_type' => 'BATCH',
            'has_serial' => false,
            'unit_cost' => $this->materialCable->unit_cost,
            'min_stock' => $this->materialCable->min_stock,
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('data.track_batch', true);
        $response->assertJsonPath('data.tracking_type', 'BATCH');
        $response->assertJsonPath('data.has_serial', false);

        $this->materialCable->refresh();
        $this->assertTrue($this->materialCable->track_batch);
        $this->assertFalse($this->materialCable->has_serial);
        $this->assertEquals('BATCH', $this->materialCable->tracking_type);
    }

    /**
     * Testa filtro de materiais por controle de lote e rastreabilidade na API.
     */
    public function test_can_filter_materials_by_batch_and_tracking_type(): void
    {
        $this->materialCable->update([
            'track_batch' => true,
            'tracking_type' => 'BATCH',
            'has_serial' => false,
        ]);

        // 1. Filtra por track_batch=1
        $resBatch = $this->getJson('/api/v1/materials?track_batch=1');
        $resBatch->assertStatus(200);
        $batchCodes = collect($resBatch->json('data'))->pluck('code')->all();
        $this->assertContains($this->materialCable->code, $batchCodes);
        $this->assertNotContains($this->materialOnu->code, $batchCodes);

        // 2. Filtra por tracking_type=BATCH
        $resType = $this->getJson('/api/v1/materials?tracking_type=BATCH');
        $resType->assertStatus(200);
        $typeCodes = collect($resType->json('data'))->pluck('code')->all();
        $this->assertContains($this->materialCable->code, $typeCodes);
        $this->assertNotContains($this->materialOnu->code, $typeCodes);
    }

    /**
     * Testa endpoints da API de Documentos de Estoque agrupados por protocolo.
     */
    public function test_stock_documents_api_endpoints(): void
    {
        $protocol = 'DOC-TEST-' . time();

        // Cria duas movimentações sob o mesmo protocolo
        StockMovement::create([
            'account_id' => $this->account->id,
            'movement_type' => 'ENTRY',
            'material_id' => $this->materialOnu->id,
            'destination_depot_id' => $this->centralDepot->id,
            'quantity' => 5,
            'protocol' => $protocol,
            'document_number' => 'NF-99881',
            'notes' => 'Carga de ONUs',
            'created_at' => now(),
        ]);

        StockMovement::create([
            'account_id' => $this->account->id,
            'movement_type' => 'ENTRY',
            'material_id' => $this->materialCable->id,
            'destination_depot_id' => $this->centralDepot->id,
            'quantity' => 100,
            'protocol' => $protocol,
            'document_number' => 'NF-99881',
            'notes' => 'Bobinas de cabo',
            'created_at' => now(),
        ]);

        // 1. Listagem de documentos paginada
        $response = $this->getJson('/api/v1/stock/documents?search=' . $protocol);
        $response->assertStatus(200);
        $response->assertJsonStructure([
            'data' => [
                '*' => [
                    'key',
                    'protocol',
                    'document_number',
                    'movement_type',
                    'items_count',
                    'total_quantity',
                    'items',
                ]
            ],
            'total',
            'current_page',
        ]);

        $this->assertEquals(1, $response->json('total'));
        $doc = $response->json('data.0');
        $this->assertEquals($protocol, $doc['protocol']);
        $this->assertEquals(2, $doc['items_count']);
        $this->assertEquals(105, $doc['total_quantity']);
        $this->assertCount(2, $doc['items']);

        // 2. Detalhes de documento por protocolo
        $responseDetail = $this->getJson('/api/v1/stock/documents/' . $protocol);
        $responseDetail->assertStatus(200);
        $responseDetail->assertJson([
            'protocol' => $protocol,
            'document_number' => 'NF-99881',
            'items_count' => 2,
            'total_quantity' => 105,
        ]);
        $this->assertCount(2, $responseDetail->json('items'));

        // 3. Documento inexistente deve retornar 404
        $response404 = $this->getJson('/api/v1/stock/documents/PROTOCOLO_INEXISTENTE_999');
        $response404->assertStatus(404);
    }
}



