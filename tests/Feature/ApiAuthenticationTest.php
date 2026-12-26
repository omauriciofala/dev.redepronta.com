<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ApiAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $account = Account::create(['name' => 'Matriz', 'subdomain' => 'matriz', 'status' => 'active']);
        $this->admin = User::factory()->create([
            'account_id' => $account->id,
            'email' => 'admin@redepronta.com',
            'password' => 'senha-correta',
            'is_super_admin' => true,
            'status' => 'active',
        ]);
    }

    public function test_todas_as_rotas_da_api_exigem_sessao(): void
    {
        $publicas = ['api/v1/auth/login', 'api/v1/auth/logout'];
        $verificadas = 0;

        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/') || in_array($route->uri(), $publicas, true)) {
                continue;
            }

            $uri = preg_replace('/\{[^}]+\}/', '1', $route->uri());
            $metodo = $route->methods()[0];

            // Sem cabeçalho Accept, como em um acesso direto pelo navegador
            $this->call($metodo, $uri)->assertStatus(401);
            $this->assertGuest();
            $verificadas++;
        }

        $this->assertGreaterThan(80, $verificadas);
    }

    public function test_sessao_so_com_conta_ativa_nao_autentica(): void
    {
        $this->withSession(['active_account_id' => $this->admin->account_id])
            ->getJson('/api/v1/settings/profile')
            ->assertStatus(401);
    }

    public function test_login_libera_a_api_e_logout_encerra(): void
    {
        $this->postJson('/api/v1/auth/login', ['email' => $this->admin->email, 'password' => 'senha-correta'])
            ->assertOk()
            ->assertSessionHas('active_account_id', $this->admin->account_id);
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.id', $this->admin->id);

        $this->postJson('/api/v1/auth/logout')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/auth/me')->assertStatus(401);
    }

    public function test_login_bloqueia_apos_cinco_tentativas(): void
    {
        $dados = ['email' => $this->admin->email, 'password' => 'errada'];

        foreach (range(1, 5) as $_) {
            $this->postJson('/api/v1/auth/login', $dados)->assertStatus(422);
        }

        $this->postJson('/api/v1/auth/login', $dados)->assertStatus(429);
    }
}
