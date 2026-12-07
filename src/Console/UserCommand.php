<?php

namespace Brume\Console;

use Brume\Console\Concerns\ManagesAdmins;
use Illuminate\Console\Command;

class UserCommand extends Command
{
    use ManagesAdmins;

    protected $signature = 'brume:user
        {username : 登入用的帳號}
        {--name= : 顯示名稱，預設和帳號相同}
        {--super : 設為超級管理員（資料表還沒有任何管理員時，第一個帳號一定是超級管理員）}
        {--password= : 密碼（至少 8 碼）；不填就互動輸入}';

    protected $description = '建立 Brume 管理員';

    public function handle(): int
    {
        $username = $this->argument('username');
        $model = $this->userModel();

        if ($model::query()->where('username', $username)->exists()) {
            $this->message('error', "帳號「{$username}」已經存在。請換一個帳號，或用 php artisan brume:password {$username} 重設它的密碼。");

            return self::FAILURE;
        }

        $password = $this->option('password');

        if ($password !== null && ($error = $this->passwordError($password)) !== null) {
            $this->message('error', $error);

            return self::FAILURE;
        }

        $isSuper = $this->option('super') || ! $model::query()->exists();

        $user = new $model([
            'username' => $username,
            'name' => $this->option('name') ?? $username,
            'password' => $password ?? $this->askNewPassword('密碼（至少 8 碼）'),
        ]);
        $user->is_super = $isSuper;
        $user->save();

        $this->message('info', '已建立'.($isSuper ? '超級' : '')."管理員「{$username}」。");

        return self::SUCCESS;
    }
}
