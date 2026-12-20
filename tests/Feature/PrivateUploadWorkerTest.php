<?php

use Brume\Support\ProfileWorker;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

it('renews, verifies and archives private objects across nodes and checks live authorization', function (bool $expire) {
    $fs = new Filesystem;
    $dir = sys_get_temp_dir().'/brume-vault-'.bin2hex(random_bytes(8));
    try {
        foreach (['A', 'B'] as $node) {
            foreach (['bootstrap/cache', 'config', 'storage/framework/views'] as $path) {
                $fs->ensureDirectoryExists("$dir/$node/$path");
            }
            $bootstrap = "$dir/$node/app.php";
            copy(__DIR__.'/../fixtures/private-upload-worker.php', $bootstrap);
            $pool[$node] = new ProfileWorker(['sales' => $bootstrap], PHP_BINARY, 20);
        }
        touch($dir.'/sales.sqlite');
        $file = UploadedFile::fake()->createWithContent('same.txt', 'original');
        $response = $pool['A']->finish($pool['A']->start('sales', Request::create('/sales/probe/upload', 'POST', [], [], ['file' => $file])));
        expect($response->getStatusCode())->toBe(200, $response->getContent());
        $uploaded = json_decode($response->getContent(), true);
        $cookie = $response->headers->getCookies()[0];
        $cookies = [$cookie->getName() => $cookie->getValue()];
        $action = fn ($name) => $pool['B']->finish($pool['B']->start('sales', Request::create('/sales/probe/'.$name, 'POST', ['token' => $uploaded['token']], $cookies)));
        $pending = $fs->allFiles("$dir/pending")[0]->getPathname();
        expect(file_get_contents($pending))->toBe('original');
        $renew = $action('renew');
        expect($renew->getStatusCode())->toBe(200, $renew->getContent())
            ->and(strtotime(json_decode($renew->getContent())))->toBeGreaterThan(strtotime($uploaded['expiresAt']));
        file_put_contents($pending, 'modified');
        $tampered = $action('submit');
        expect($tampered->getStatusCode())->toBe(422, $tampered->getContent());
        file_put_contents($pending, 'original');
        $rollback = $action('rollback');
        expect($rollback->getContent())->toContain('simulated rollback')
            ->and($fs->allFiles("$dir/vault"))->toBe([])
            ->and(is_file($pending))->toBeTrue();
        if ($expire) {
            expect($action('clean')->getContent())->toBe('0')->and(is_file($pending))->toBeFalse();

            return;
        }
        $submit = $action('submit');
        expect($submit->getStatusCode())->toBe(200, $submit->getContent())->and(is_file($pending))->toBeFalse();
        $stored = json_decode($submit->getContent(), true);
        expect(file_get_contents("$dir/vault/".$stored['path']))->toBe('original')
            ->and($stored['url'])->not->toContain($stored['path'])
            ->and($action('submit')->getStatusCode())->toBe(422);
        $download = fn ($jar) => $pool['A']->finish($pool['A']->start('sales', Request::create($stored['url'], 'GET', [], $jar, [], ['HTTP_ACCEPT' => 'application/json'])));
        $authorized = $download($cookies);
        expect($authorized->getStatusCode())->toBe(200, (string) $authorized->getContent());
        ob_start();
        $authorized->sendContent();
        expect(ob_get_clean())->toBe('original');
        touch($dir.'/revoked');
        expect($download($cookies)->getStatusCode())->toBe(404);
        unlink($dir.'/revoked');
        $other = $action('other')->headers->getCookies()[0];
        expect($download([$other->getName() => $other->getValue()])->getStatusCode())->toBe(404);
    } finally {
        $fs->deleteDirectory($dir);
    }
})->with([true, false]);
