<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Person;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AdminAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private Account $account;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = Account::create(['name' => 'Matriz', 'subdomain' => 'matriz', 'status' => 'active']);
        $this->seed(AccessControlSeeder::class);
        $this->superAdmin = $this->usuario(['email' => 'super@example.com', 'is_super_admin' => true]);
    }

    private function usuario(array $dados = [], ?string $papel = null): User
    {
        $role = $papel ? Role::where('account_id', $this->account->id)->where('slug', $papel)->firstOrFail() : null;

        return User::factory()->create($dados + [
            'account_id' => $this->account->id,
            'role_id' => $role?->id,
            'status' => 'active',
        ]);
    }

    private function pessoa(array $dados = []): Person
    {
        return Person::create($dados + [
            'account_id' => $this->account->id,
            'person_type' => 'individual',
            'name' => 'Pessoa de Teste',
            'email' => 'pessoa@example.com',
            'status' => 'active',
        ]);
    }

    public function test_usuario_comum_recebe_403_em_todas_as_rotas_administrativas(): void
    {
        $pessoa = $this->pessoa();
        $role = Role::create(['account_id' => $this->account->id, 'name' => 'Alvo', 'slug' => 'alvo']);

        foreach ([$this->usuario(), $this->usuario([], 'viewer')] as $comum) {
            $this->actingAs($comum);
            $verificadas = 0;

            foreach (Route::getRoutes() as $route) {
                if (! preg_match('#^api/v1/(users|roles|permissions|dev)(/|$)#', $route->uri())) {
                    continue;
                }

                $uri = str_replace(['{user}', '{role}'], [$this->superAdmin->id, $role->id], $route->uri());
                $this->json($route->methods()[0], $uri)->assertStatus(403);
                $verificadas++;
            }

            $this->assertSame(15, $verificadas);
        }

        $this->assertModelExists($pessoa);
        $this->assertModelExists($this->superAdmin);
        $this->assertModelExists($role);
    }

    public function test_administradores_acessam_as_rotas_administrativas(): void
    {
        foreach ([$this->superAdmin, $this->usuario([], 'admin')] as $admin) {
            $this->actingAs($admin);
            foreach (['users', 'roles', 'permissions', 'dev/stats'] as $rota) {
                $this->getJson("/api/v1/{$rota}")->assertStatus(200);
            }
        }
    }

    public function test_usuario_comum_nao_cria_acesso_pelo_cadastro_de_pessoas(): void
    {
        $this->actingAs($this->usuario([], 'frontdesk'));

        $this->postJson('/api/v1/people', [
            'person_type' => 'individual',
            'name' => 'Invasor',
            'email' => 'invasor@example.com',
            'is_user' => true,
            'user_email' => 'invasor@example.com',
            'user_password' => 'senha-invasor',
            'user_is_super_admin' => true,
        ])->assertStatus(201);

        $this->assertDatabaseHas('people', ['name' => 'Invasor', 'is_user' => false]);
        $this->assertDatabaseMissing('users', ['email' => 'invasor@example.com']);
    }

    public function test_usuario_comum_edita_pessoa_sem_alterar_o_acesso_vinculado(): void
    {
        $pessoa = $this->pessoa(['is_user' => true]);
        $this->superAdmin->update(['person_id' => $pessoa->id]);
        $antes = $this->superAdmin->fresh()->getAttributes();

        $this->actingAs($this->usuario([], 'frontdesk'));

        foreach ([true, false] as $isUser) {
            $this->putJson("/api/v1/people/{$pessoa->id}", [
                'person_type' => 'individual',
                'name' => 'Nome Novo',
                'email' => 'novo@example.com',
                'is_user' => $isUser,
                'user_email' => 'tomado@example.com',
                'user_password' => 'senha-invasor',
                'user_is_super_admin' => false,
            ])->assertStatus(200);
        }

        $this->assertDatabaseHas('people', ['id' => $pessoa->id, 'name' => 'Nome Novo', 'is_user' => true]);
        $this->assertSame($antes, $this->superAdmin->fresh()->getAttributes());
    }

    public function test_administrador_cria_acesso_pelo_cadastro_de_pessoas_sem_senha_previsivel(): void
    {
        $this->actingAs($this->usuario([], 'admin'));

        $this->postJson('/api/v1/people', [
            'person_type' => 'individual',
            'name' => 'Novo Operador',
            'is_user' => true,
            'user_email' => 'operador@example.com',
        ])->assertStatus(201);

        $novo = User::where('email', 'operador@example.com')->firstOrFail();
        $this->assertFalse(Hash::check('12345678', $novo->password));
    }
}
