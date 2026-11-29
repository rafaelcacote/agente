<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class CreateAdminCommand extends Command
{
    protected $signature = 'admin:create
                            {email : E-mail do administrador}
                            {password : Senha do administrador}
                            {--name=Administrador : Nome exibido}';

    protected $description = 'Cria um administrador do painel na tabela de usuários';

    public function handle(): int
    {
        $email = (string) $this->argument('email');

        if (User::query()->where('email', $email)->exists()) {
            $this->error('Já existe um usuário com esse e-mail.');

            return self::FAILURE;
        }

        User::query()->create([
            'name' => (string) $this->option('name'),
            'email' => $email,
            'password' => (string) $this->argument('password'),
            'is_admin' => true,
        ]);

        $this->info('Administrador criado. O login fica em /admin/login.');

        return self::SUCCESS;
    }
}
