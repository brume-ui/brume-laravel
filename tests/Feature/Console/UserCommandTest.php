<?php

use Brume\Models\User;
use Brume\Tests\Support\Accounts\Account;
use Illuminate\Support\Facades\Hash;

it('creates an admin from options', function () {
    $this->artisan('brume:user', ['username' => 'mia', '--name' => '米亞', '--password' => 'secret-password'])
        ->expectsOutputToContain('mia')
        ->assertSuccessful();

    $user = User::query()->sole();

    expect($user->username)->toBe('mia')
        ->and($user->name)->toBe('米亞')
        ->and(Hash::check('secret-password', $user->password))->toBeTrue();
});

it('asks for the password twice and uses the username as the default name', function () {
    $this->artisan('brume:user', ['username' => 'mia'])
        ->expectsQuestion('密碼（至少 8 碼）', 'secret-password')
        ->expectsQuestion('再輸入一次密碼', 'secret-password')
        ->assertSuccessful();

    expect(User::query()->sole()->name)->toBe('mia');
});

it('asks again when the two passwords differ', function () {
    $this->artisan('brume:user', ['username' => 'mia'])
        ->expectsQuestion('密碼（至少 8 碼）', 'secret-password')
        ->expectsQuestion('再輸入一次密碼', 'other-password')
        ->expectsOutputToContain('兩次輸入的密碼不一樣')
        ->expectsQuestion('密碼（至少 8 碼）', 'secret-password')
        ->expectsQuestion('再輸入一次密碼', 'secret-password')
        ->assertSuccessful();

    expect(Hash::check('secret-password', User::query()->sole()->password))->toBeTrue();
});

it('fails with an explanation when the username is taken', function () {
    brumeUser(['username' => 'mia']);

    $this->artisan('brume:user', ['username' => 'mia', '--password' => 'secret-password'])
        ->expectsOutputToContain('帳號「mia」已經存在')
        ->assertFailed();

    expect(User::query()->count())->toBe(1);
});

it('rejects a password shorter than 8 characters', function () {
    $this->artisan('brume:user', ['username' => 'mia', '--password' => 'short'])
        ->expectsOutputToContain('至少 8 碼')
        ->assertFailed();

    expect(User::query()->count())->toBe(0);
});

it('makes an existing admin super with --super', function () {
    brumeUser(['username' => 'mia'], super: false);

    $this->artisan('brume:user', ['username' => 'mia', '--super' => true])
        ->expectsOutputToContain('已將「mia」設為超級管理員。')
        ->assertSuccessful();

    expect(User::query()->sole()->isSuper())->toBeTrue();
});

describe('on a project accounts table', function () {
    beforeEach(fn () => useOwnAccountsTable());

    it('promotes an existing account found by the login column', function () {
        $staff = account(['email' => 'staff@x.test', 'is_super' => false]);

        $this->artisan('brume:user', ['username' => 'staff@x.test', '--super' => true])
            ->expectsOutputToContain('已將「staff@x.test」設為超級管理員。')
            ->doesntExpectOutputToContain('不能進入後台')
            ->assertSuccessful();

        expect($staff->fresh()->is_super)->toBeTrue();
    });

    it('refuses to promote a row outside the brumeAccounts() scope', function () {
        $customer = account(['email' => 'customer@x.test', 'is_staff' => false, 'is_super' => false]);

        $this->artisan('brume:user', ['username' => 'customer@x.test', '--super' => true])
            ->expectsOutputToContain('帳號「customer@x.test」不在後台帳號的範圍內（model 的 scopeBrumeAccounts() 排除了它），不能設為超級管理員。')
            ->doesntExpectOutputToContain('已將')
            ->assertFailed();

        expect($customer->fresh()->is_super)->toBeFalse();
    });

    it('warns when the promoted account still cannot enter the admin', function () {
        $model = new class extends Account
        {
            public function canAccessBrume(): bool
            {
                return false;
            }
        };
        config(['brume.auth.model' => $model::class]);
        $staff = account(['email' => 'staff@x.test', 'is_super' => false]);

        $this->artisan('brume:user', ['username' => 'staff@x.test', '--super' => true])
            ->expectsOutputToContain('這個帳號目前不能進入後台')
            ->assertSuccessful();

        expect($staff->fresh()->is_super)->toBeTrue();
    });

    it('creates no account', function (array $options) {
        $this->artisan('brume:user', ['username' => 'nobody@x.test', ...$options])
            ->expectsOutputToContain('自訂帳號表不能用這個指令建立帳號，請用專案自己的方式建立，再用 --super 設定超級管理員。')
            ->assertFailed();

        expect(Account::query()->count())->toBe(0);
    })->with([
        'plain' => [['--password' => 'secret-password']],
        'super' => [['--super' => true, '--password' => 'secret-password']],
    ]);

    it('asks for --super when the account exists', function () {
        $staff = account(['email' => 'staff@x.test', 'is_super' => false]);

        $this->artisan('brume:user', ['username' => 'staff@x.test'])
            ->expectsOutputToContain('帳號「staff@x.test」已經存在。要設為超級管理員請加上 --super。')
            ->assertFailed();

        expect($staff->fresh()->is_super)->toBeFalse();
    });
});
