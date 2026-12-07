<?php

use Brume\Models\User;

it('makes the first user a super admin', function () {
    $this->artisan('brume:user', ['username' => 'a', '--password' => 'secret-password'])->assertSuccessful();

    expect(User::query()->where('username', 'a')->sole()->isSuper())->toBeTrue();
});

it('makes later users plain by default', function () {
    brumeUser(['username' => 'a']);

    $this->artisan('brume:user', ['username' => 'b', '--password' => 'secret-password'])->assertSuccessful();

    expect(User::query()->where('username', 'b')->sole()->isSuper())->toBeFalse();
});

it('makes a later user super with --super', function () {
    brumeUser(['username' => 'a']);

    $this->artisan('brume:user', ['username' => 'c', '--password' => 'secret-password', '--super' => true])->assertSuccessful();

    expect(User::query()->where('username', 'c')->sole()->isSuper())->toBeTrue();
});
