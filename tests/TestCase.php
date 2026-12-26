<?php

namespace Tests;

use App\Models\Account;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** Autentica um Super Admin; todas as rotas da API, exceto login e logout, exigem sessão. */
    protected function signIn(?Account $account = null): User
    {
        $account ??= Account::first() ?? Account::create([
            'name' => 'Conta Autenticada',
            'subdomain' => 'autenticada',
            'status' => 'active',
        ]);

        $user = User::factory()->create([
            'account_id' => $account->id,
            'is_super_admin' => true,
            'status' => 'active',
        ]);

        $this->actingAs($user);

        return $user;
    }
}
