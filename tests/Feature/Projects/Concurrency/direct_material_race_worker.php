<?php

/**
 * Worker cho ProjectDirectMaterialConcurrencyPgTest — chạy trong process PHP riêng (connection PG riêng).
 * argv[1] = file JSON: {name, dir, user_id, route, params, data, hold}
 *  - hold=true : mở transaction ngoài, gửi request, ghi "{name}.held", chờ file "release" rồi mới COMMIT
 *                → giữ khóa để process kia chắc chắn chồng lấn.
 *  - hold=false: chờ file "go_{name}" rồi gửi request.
 * Kết quả ghi ra "{name}.result.json": HTTP status + flash success/error + validation errors.
 */

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$job = json_decode(file_get_contents($argv[1]), true);
$dir = $job['dir'];
$write = fn (array $r) => file_put_contents("{$dir}/{$job['name']}.result.json", json_encode($r, JSON_UNESCAPED_UNICODE));
$waitFor = function (string $file) use ($dir) {
    $deadline = microtime(true) + 30;
    while (! file_exists("{$dir}/{$file}")) {
        if (microtime(true) > $deadline) throw new RuntimeException("Timeout chờ {$file}");
        usleep(20_000);
    }
};

try {
    $root = dirname(__DIR__, 4);
    require $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $kernel = $app->make(Kernel::class);
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

    if (DB::connection()->getDriverName() !== 'pgsql' || ! str_contains(DB::connection()->getDatabaseName(), 'pgtest')) {
        throw new RuntimeException('Worker chỉ chạy trên DB PostgreSQL test (tên chứa "pgtest").');
    }
    DB::select("select set_config('application_name', ?, false)", ['pdm-race-'.$job['name']]);

    Auth::guard('web')->setUser(App\Models\User::findOrFail($job['user_id']));
    $request = Request::create(route($job['route'], $job['params']), 'POST', $job['data']);

    $send = function () use ($kernel, $request, $app) {
        $response = $kernel->handle($request);
        $session = $app['session.store'];
        $errors = $session->get('errors');
        $kernel->terminate($request, $response);

        return [
            'status'  => $response->getStatusCode(),
            'success' => $session->get('success'),
            'error'   => $session->get('error'),
            'errors'  => $errors ? $errors->getBag('default')->toArray() : [],
        ];
    };

    if ($job['hold']) {
        DB::beginTransaction();
        $result = $send();
        file_put_contents("{$dir}/{$job['name']}.held", '1');
        $waitFor('release');
        DB::commit();
    } else {
        $waitFor('go_'.$job['name']);
        $result = $send();
    }
    $write($result + ['exit' => 'ok']);
} catch (Throwable $e) {
    $write(['exit' => 'exception', 'exception' => get_class($e), 'message' => $e->getMessage()]);
    exit(1);
}
