<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Permission;
use App\Models\Person;
use App\Models\Role;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PermissionEnforcementTest extends TestCase
{
    use RefreshDatabase;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = Account::create(['name' => 'Matriz', 'subdomain' => 'matriz', 'status' => 'active']);
        $this->seed(AccessControlSeeder::class);
    }

    private function entrarComo(?string $papel): User
    {
        $user = User::factory()->create([
            'account_id' => $this->account->id,
            'role_id' => $papel ? Role::where('slug', $papel)->firstOrFail()->id : null,
            'status' => 'active',
        ]);
        $this->actingAs($user);

        return $user;
    }

    /** Rotas de escrita novas precisam declarar permissão ou entrar aqui de forma consciente. */
    public function test_toda_rota_de_escrita_declara_permissao(): void
    {
        $semPermissao = [];

        foreach (Route::getRoutes() as $route) {
            $escrita = array_diff($route->methods(), ['GET', 'HEAD']);
            if (! $escrita || ! str_starts_with($route->uri(), 'api/v1/')) {
                continue;
            }
            if (preg_match('#^api/v1/(auth|settings)/#', $route->uri())) {
                continue; // Sessão, dados próprios ou regra própria
            }

            $protegida = array_filter(
                $route->gatherMiddleware(),
                fn ($m) => is_string($m) && (str_starts_with($m, 'permission:') || $m === 'can:admin'),
            );
            if (! $protegida) {
                $semPermissao[] = implode('|', $escrita).' '.$route->uri();
            }
        }

        $this->assertSame([], $semPermissao);
    }

    public static function acessos(): array
    {
        // rota => papéis (além de admin) com acesso
        $todos = ['stock_manager', 'stock_operator', 'frontdesk', 'viewer'];
        $estoque = ['stock_manager', 'stock_operator', 'viewer'];

        return [
            'ver pessoas' => ['GET', 'people', $todos],
            'criar pessoa' => ['POST', 'people', ['frontdesk']],
            'editar pessoa' => ['PUT', 'people/{person}', ['frontdesk']],
            'alternar pessoa' => ['PATCH', 'people/{person}/toggle-status', ['frontdesk']],
            'excluir pessoa' => ['DELETE', 'people/{person}', ['frontdesk']],
            'ver estados' => ['GET', 'states', $todos],
            'criar estado' => ['POST', 'states', ['stock_manager', 'frontdesk']],
            'criar grupo' => ['POST', 'person-groups', ['stock_manager', 'frontdesk']],
            'criar cnae' => ['POST', 'cnaes', ['frontdesk']],
            'criar bairro' => ['POST', 'neighborhoods', ['stock_manager', 'frontdesk']],
            'ver integrações' => ['GET', 'integrations/list', ['frontdesk']],
            'consultar cnpj' => ['GET', 'integrations/cnpj/1', ['frontdesk']],
            'ver materiais' => ['GET', 'materials', $estoque],
            'ver posição' => ['GET', 'stock/regional-position', $estoque],
            'ver movimentos' => ['GET', 'stock/movements', $estoque],
            'criar material' => ['POST', 'materials', ['stock_manager']],
            'importar material' => ['POST', 'materials/import', ['stock_manager']],
            'excluir unidade' => ['DELETE', 'units/{unit}', ['stock_manager']],
            'criar depósito' => ['POST', 'depots', ['stock_manager']],
            'criar posição regional' => ['POST', 'clusters', ['stock_manager']],
            'criar proprietário' => ['POST', 'material-owners', ['stock_manager']],
            'entrada' => ['POST', 'stock/entry', ['stock_manager', 'stock_operator']],
            'transferência' => ['POST', 'stock/transfer', ['stock_manager']],
            'anexo' => ['POST', 'stock/attachments', ['stock_manager', 'stock_operator']],
            'movimento de saída' => ['POST', 'stock/movement', ['stock_manager', 'stock_operator'], ['movement_type' => 'EXIT']],
            'movimento de transferência' => ['POST', 'stock/movement', ['stock_manager'], ['movement_type' => 'TRANSFER']],
            'movimento sem tipo' => ['POST', 'stock/movement', ['stock_manager']],
            'change-log' => ['GET', 'changelog', ['stock_manager', 'viewer']],
            'ver tarefas' => ['GET', 'operations/tasks', $todos],
            'ver chamados' => ['GET', 'operations/tickets', $todos],
            'ver catálogos' => ['GET', 'operations/catalogs', $todos],
            'criar tarefa' => ['POST', 'operations/tasks', ['stock_manager', 'frontdesk']],
            'comentar tarefa' => ['POST', 'operations/tasks/1/comments', ['stock_manager', 'frontdesk']],
            'atribuir tarefa' => ['PATCH', 'operations/tasks/1/assign', ['stock_manager', 'frontdesk']],
            'mover tarefa' => ['PATCH', 'operations/tasks/1/status', ['stock_manager', 'frontdesk']],
            'promover tarefa' => ['POST', 'operations/tasks/1/promote', ['stock_manager', 'frontdesk']],
            'criar chamado' => ['POST', 'operations/tickets', ['stock_manager', 'frontdesk']],
            'despachar chamado' => ['POST', 'operations/tickets/1/dispatch', ['stock_manager', 'frontdesk']],
            'avançar acionamento' => ['PATCH', 'operations/dispatches/1/advance-status', ['stock_manager', 'frontdesk']],
            'excluir tarefa' => ['DELETE', 'operations/tasks/1', []],
            'excluir chamado' => ['DELETE', 'operations/tickets/1', []],
            'excluir acionamento' => ['DELETE', 'operations/dispatches/1', []],
            'openapi' => ['GET', 'docs/openapi.json', []],
        ];
    }

    #[DataProvider('acessos')]
    public function test_papeis_respeitam_as_permissoes(string $metodo, string $rota, array $permitidos, array $dados = []): void
    {
        foreach (['admin', 'stock_manager', 'stock_operator', 'frontdesk', 'viewer', null] as $papel) {
            $person = Person::create([
                'account_id' => $this->account->id, 'person_type' => 'individual', 'name' => 'Alvo', 'status' => 'active',
            ]);
            $unit = Unit::create(['code' => 'T'.$person->id, 'name' => 'Teste', 'is_active' => true]);
            $uri = str_replace(['{person}', '{unit}'], [$person->id, $unit->id], $rota);
            $esperado = $papel === 'admin' || in_array($papel, $permitidos, true)
                || ($papel === null && $rota === 'states' && $metodo === 'GET');

            $this->entrarComo($papel);
            $status = $this->json($metodo, "/api/v1/{$uri}", $dados)->status();

            $this->assertLessThan(500, $status, "{$papel}: {$metodo} {$uri}");
            $this->assertSame($esperado, $status !== 403, ($papel ?? 'sem papel').": {$metodo} {$uri} respondeu {$status}");
        }
    }

    public function test_permissao_direta_do_usuario_vale_sem_papel(): void
    {
        $user = $this->entrarComo(null);
        $this->getJson('/api/v1/people')->assertStatus(403)
            ->assertJsonPath('message', 'Você não tem permissão para executar esta ação.');

        $user->permissions()->attach(Permission::where('slug', 'people.view')->value('id'));
        $this->actingAs($user->fresh());
        $this->getJson('/api/v1/people')->assertStatus(200);
    }

    public function test_listagem_em_massa_exige_permissao_de_exportar(): void
    {
        $this->entrarComo('viewer');
        $this->getJson('/api/v1/people?per_page=5000')->assertStatus(200)->assertJsonPath('meta.per_page', 100);

        $this->entrarComo('frontdesk');
        $this->getJson('/api/v1/people?per_page=5000')->assertStatus(200)->assertJsonPath('meta.per_page', 5000);
    }

    public function test_migracao_acrescenta_operacoes_sem_redefinir_os_papeis(): void
    {
        Permission::where('module', 'operations')->delete();
        $viewer = Role::where('slug', 'viewer')->firstOrFail();
        $viewer->permissions()->detach(Permission::where('slug', 'changelog.view')->value('id'));

        $migracao = require database_path('migrations/2026_12_26_000030_add_operations_permissions.php');
        $migracao->up();
        $migracao->up();

        $slugs = fn (string $papel) => Role::where('slug', $papel)->firstOrFail()->permissions()->pluck('slug')->sort()->values()->all();
        $this->assertSame(['operations.view', 'people.view', 'supplies.view'], $slugs('viewer'));
        $this->assertContains('operations.manage', $slugs('frontdesk'));
        $this->assertNotContains('operations.delete', $slugs('frontdesk'));
        $this->assertContains('operations.delete', $slugs('admin'));
    }
}
