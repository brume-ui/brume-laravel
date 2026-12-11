<?php

use Brume\Contracts\BrumeUser;
use Brume\Models\Concerns\BrumeAccount;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function () {
    RateLimiter::clear('brume-login:admin|127.0.0.1');
});

it('resets the password so the admin can sign in with the new one', function () {
    brumeUser();

    $this->artisan('brume:password', ['username' => 'admin'])
        ->expectsQuestion('新密碼（至少 8 碼）', 'brand-new-password')
        ->expectsQuestion('再輸入一次密碼', 'brand-new-password')
        ->expectsOutputToContain('admin')
        ->assertSuccessful();

    $this->post('/admin/login', ['username' => 'admin', 'password' => 'secret-password'])
        ->assertSessionHasErrors('username');
    $this->assertGuest('brume');

    $this->post('/admin/login', ['username' => 'admin', 'password' => 'brand-new-password'])
        ->assertRedirect('/admin');
    $this->assertAuthenticated('brume');
});

it('fails with an explanation when the admin does not exist', function () {
    $this->artisan('brume:password', ['username' => 'ghost'])
        ->expectsOutputToContain('找不到帳號「ghost」')
        ->assertFailed();
});

it('finds the account by the login column of a project accounts table', function () {
    useOwnAccountsTable();
    $staff = account(['email' => 'staff@x.test']);

    $this->artisan('brume:password', ['username' => 'staff@x.test'])
        ->expectsQuestion('新密碼（至少 8 碼）', 'brand-new-password')
        ->expectsQuestion('再輸入一次密碼', 'brand-new-password')
        ->expectsOutputToContain('已更新「staff@x.test」的密碼。')
        ->assertSuccessful();

    expect(Hash::check('brand-new-password', $staff->fresh()->password))->toBeTrue();
});

it('does not suggest brume:user for a missing account of a project accounts table', function () {
    useOwnAccountsTable();

    $this->artisan('brume:password', ['username' => 'ghost@x.test'])
        ->expectsOutputToContain('找不到帳號「ghost@x.test」。請確認拼字。')
        ->doesntExpectOutputToContain('brume:user')
        ->assertFailed();
});

it('refuses a row outside the brumeAccounts() scope of a project accounts table', function () {
    useOwnAccountsTable();
    $customer = account(['email' => 'customer@x.test', 'is_staff' => false, 'is_super' => false]);
    $before = $customer->password;

    $this->artisan('brume:password', ['username' => 'customer@x.test'])
        ->expectsOutputToContain('帳號「customer@x.test」不在後台帳號的範圍內（model 的 scopeBrumeAccounts() 排除了它），不能用這個指令重設密碼。')
        ->assertFailed();

    expect($customer->fresh()->password)->toBe($before);
});

it('leaves remember_token alone when the accounts table has no such column', function () {
    $model = new class extends Authenticatable implements BrumeUser
    {
        use BrumeAccount;

        protected $connection = 'scratch';

        protected $table = 'members';

        protected $guarded = [];

        public $timestamps = false;
    };

    onScratchConnection(function ($db, $schema) use ($model) {
        $schema->create('members', function (Blueprint $table) {
            $table->id();
            $table->string('email');
            $table->string('password');
            $table->boolean('is_super')->default(false);
            $table->timestamp('disabled_at')->nullable();
        });
        $db->table('members')->insert(['email' => 'staff@x.test', 'password' => 'old']);
        config(['brume.auth.model' => $model::class, 'brume.auth.table' => 'members', 'brume.auth.username' => 'email']);

        $this->artisan('brume:password', ['username' => 'staff@x.test'])
            ->expectsQuestion('新密碼（至少 8 碼）', 'brand-new-password')
            ->expectsQuestion('再輸入一次密碼', 'brand-new-password')
            ->expectsOutputToContain('已更新「staff@x.test」的密碼。')
            ->assertSuccessful();

        expect(Hash::check('brand-new-password', $db->table('members')->value('password')))->toBeTrue();
    });
});

it('renews remember_token when the accounts table has one', function () {
    useOwnAccountsTable();
    $staff = account(['email' => 'staff@x.test']);
    $staff->forceFill(['remember_token' => 'old-token'])->save();

    $this->artisan('brume:password', ['username' => 'staff@x.test'])
        ->expectsQuestion('新密碼（至少 8 碼）', 'brand-new-password')
        ->expectsQuestion('再輸入一次密碼', 'brand-new-password')
        ->assertSuccessful();

    expect($staff->fresh()->remember_token)->not->toBe('old-token')->toHaveLength(60);
});
