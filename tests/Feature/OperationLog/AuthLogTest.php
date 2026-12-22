<?php

use Brume\Models\OperationLog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function () {
    RateLimiter::clear('brume-login:admin|127.0.0.1');
    RateLimiter::clear('brume-login:nobody|127.0.0.1');
});

it('logs a sign-in', function () {
    $user = brumeUser();

    $this->post('/admin/login', ['username' => 'admin', 'password' => 'secret-password'])->assertRedirect('/admin');

    $log = OperationLog::query()->sole();
    expect($log->event)->toBe('login')
        ->and($log->user_id)->toBe($user->id)
        ->and($log->username)->toBe('admin')
        ->and($log->ip)->toBe('127.0.0.1')
        ->and($log->resource)->toBeNull()
        ->and($log->permission)->toBeNull()
        ->and($log->record_key)->toBeNull()
        ->and($log->changes)->toBeNull();
});

it('logs a failed sign-in with the attempted username only', function () {
    brumeUser();

    $this->post('/admin/login', ['username' => 'nobody', 'password' => 'typed-password-123'])->assertSessionHasErrors('username');

    $log = OperationLog::query()->sole();
    expect($log->event)->toBe('login_failed')
        ->and($log->username)->toBe('nobody')
        ->and($log->user_id)->toBeNull()
        ->and($log->changes)->toBeNull()
        ->and(json_encode(DB::table('brume_operation_logs')->first()))->not->toContain('typed-password-123');
});

it('does not log a sign-in refused by validation', function () {
    $this->post('/admin/login', ['username' => 'admin'])->assertSessionHasErrors('password');

    expect(OperationLog::query()->count())->toBe(0);
});

it('does not log throttled attempts', function () {
    brumeUser();

    foreach (range(1, 7) as $attempt) {
        $this->post('/admin/login', ['username' => 'admin', 'password' => 'wrong'])->assertSessionHasErrors('username');
    }

    expect(OperationLog::query()->where('event', 'login_failed')->count())->toBe(5)
        ->and(OperationLog::query()->count())->toBe(5);
});

it('logs a sign-out', function () {
    $user = brumeUser();
    $this->actingAs($user, 'brume');

    $this->post('/admin/logout')->assertRedirect('/admin/login');

    $log = OperationLog::query()->sole();
    expect($log->event)->toBe('logout')
        ->and($log->user_id)->toBe($user->id)
        ->and($log->username)->toBe('admin');
    $this->assertGuest('brume');
});

it('signs in when the table is missing', function () {
    withoutOperationLogTable(function () {
        Exceptions::fake();
        brumeUser();

        $this->post('/admin/login', ['username' => 'admin', 'password' => 'secret-password'])->assertRedirect('/admin');

        $this->assertAuthenticated('brume');
        // The log insert itself failed on the missing table; nothing else went wrong around it.
        Exceptions::assertReported(fn (QueryException $e) => str_contains($e->getMessage(), 'brume_operation_logs'));
        Exceptions::assertReportedCount(1);
    });
});
