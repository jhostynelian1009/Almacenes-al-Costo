<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Real InnoDB row locks with independent processes. Skipped unless CONCURRENCY_DB_DATABASE
 * names an existing isolated database ending in "_concurrency_test". It never drops nor
 * truncates anything: each test works on its own orders and products.
 */
abstract class ConcurrencyTestCase extends TestCase
{
    private string $database = '';

    /** @var list<Process> */
    private array $workers = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->database = (string) getenv('CONCURRENCY_DB_DATABASE');

        if ($this->database === '') {
            $this->markTestSkipped('Defina CONCURRENCY_DB_DATABASE para verificar bloqueos reales en MySQL.');
        }

        if (! str_ends_with($this->database, '_concurrency_test')) {
            $this->fail('La base de concurrencia debe terminar en "_concurrency_test".');
        }

        config(['database.connections.mysql.database' => $this->database]);
        DB::purge('mysql');
        DB::setDefaultConnection('mysql');
        $this->assertSame($this->database, DB::selectOne('select database() as name')->name);

        $this->artisan('migrate', ['--database' => 'mysql', '--force' => true])->assertSuccessful();
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            $worker->stop(0);
        }

        if ($this->database !== '') {
            while (DB::connection('mysql')->transactionLevel() > 0) {
                DB::connection('mysql')->rollBack();
            }
        }

        parent::tearDown();
    }

    /**
     * Take a lock, start the workers, wait until all of them are blocked by it, run the
     * operation and commit.
     *
     * @param  list<array{string, array<string, mixed>}>  $operations  Worker operation and its arguments.
     * @return list<array{outcome: string, message?: string}>
     */
    protected function runWhileLocked(callable $lock, callable $operation, array $operations): array
    {
        DB::beginTransaction();
        $lock();

        foreach ($operations as [$name, $arguments]) {
            $this->workers[] = $worker = new Process(
                [PHP_BINARY, base_path('tests/Support/concurrency_worker.php'), $name],
                base_path(),
                [
                    'APP_ENV' => 'testing',
                    'DB_CONNECTION' => 'mysql',
                    'DB_DATABASE' => $this->database,
                    'QUEUE_CONNECTION' => 'sync',
                    'CACHE_STORE' => 'array',
                    'SESSION_DRIVER' => 'array',
                    'LOG_CHANNEL' => 'null',
                    'CONCURRENCY_ARGUMENTS' => (string) json_encode($arguments),
                ],
                timeout: 30,
            );
            $worker->start();
        }

        $this->waitUntilBlocked(count($operations));
        $operation();
        DB::commit();

        return array_map(function (Process $worker): array {
            $worker->wait();
            $result = json_decode($worker->getOutput(), true);
            $this->assertIsArray($result, $worker->getOutput().$worker->getErrorOutput());

            return $result;
        }, $this->workers);
    }

    private function waitUntilBlocked(int $expected): void
    {
        $deadline = microtime(true) + 20;

        do {
            $status = DB::selectOne("show global status like 'Innodb_row_lock_current_waits'");

            if ((int) $status->Value >= $expected) {
                return;
            }

            foreach ($this->workers as $worker) {
                if (! $worker->isRunning()) {
                    $this->fail('A worker finished without waiting for the lock: '.$worker->getOutput().$worker->getErrorOutput());
                }
            }
        } while (microtime(true) < $deadline);

        $this->fail('The workers never blocked on the locked row.');
    }
}
