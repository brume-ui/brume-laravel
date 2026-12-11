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
        {--super : 設為超級管理員；帳號已存在時，把它設為超級管理員（資料表還沒有任何管理員時，第一個帳號一定是超級管理員）}
        {--password= : 密碼（至少 8 碼）；不填就互動輸入}';

    protected $description = '建立 Brume 管理員，或把既有帳號設為超級管理員';

    public function handle(): int
    {
        $username = $this->argument('username');
        $model = $this->userModel();
        $existing = $model::query()->where($this->loginColumn(), $username)->first();

        if ($existing !== null && $this->option('super')) {
            if (! $this->isBrumeAccount($existing)) {
                $this->message('error', "帳號「{$username}」不在後台帳號的範圍內（model 的 scopeBrumeAccounts() 排除了它），不能設為超級管理員。");

                return self::FAILURE;
            }

            $existing->forceFill(['is_super' => true])->save();
            $this->message('info', "已將「{$username}」設為超級管理員。");
            if (method_exists($existing, 'canAccessBrume') && ! $existing->canAccessBrume()) {
                $this->message('warn', '這個帳號目前不能進入後台（model 的 canAccessBrume() 回傳 false），要等它可以進入後才能登入。');
            }

            return self::SUCCESS;
        }

        if ($existing !== null) {
            $this->message('error', $this->ownTable()
                ? "帳號「{$username}」已經存在。要設為超級管理員請加上 --super。"
                : "帳號「{$username}」已經存在。請換一個帳號，或用 php artisan brume:password {$username} 重設它的密碼。");

            return self::FAILURE;
        }

        if ($this->ownTable()) {
            $this->message('error', '自訂帳號表不能用這個指令建立帳號，請用專案自己的方式建立，再用 --super 設定超級管理員。');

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
