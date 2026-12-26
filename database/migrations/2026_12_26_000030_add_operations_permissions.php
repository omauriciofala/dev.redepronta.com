<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Acrescenta as permissões do Funil Operacional aos papéis nativos já existentes,
 * sem redefinir as demais permissões (o AccessControlSeeder sobrescreveria ajustes manuais).
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'operations.view' => [
            'Visualizar Tarefas & Chamados',
            'Permite consultar tarefas, chamados, acionamentos e comentários.',
            ['admin', 'stock_manager', 'stock_operator', 'frontdesk', 'viewer'],
        ],
        'operations.manage' => [
            'Gerenciar Tarefas & Chamados',
            'Permite criar, editar, comentar, atribuir, promover e despachar demandas.',
            ['admin', 'stock_manager', 'frontdesk'],
        ],
        'operations.delete' => [
            'Excluir Tarefas & Chamados',
            'Permite excluir tarefas, chamados e acionamentos.',
            ['admin'],
        ],
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as $slug => [$name, $description, $roles]) {
            DB::table('permissions')->insertOrIgnore([
                'module' => 'operations',
                'name' => $name,
                'slug' => $slug,
                'description' => $description,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $permissionId = DB::table('permissions')->where('slug', $slug)->value('id');

            foreach (DB::table('roles')->where('is_system', true)->whereIn('slug', $roles)->pluck('id') as $roleId) {
                DB::table('role_permissions')->insertOrIgnore([
                    'role_id' => $roleId,
                    'permission_id' => $permissionId,
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('permissions')->whereIn('slug', array_keys(self::PERMISSIONS))->delete();
    }
};
