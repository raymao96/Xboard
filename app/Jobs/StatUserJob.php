<?php


namespace App\Jobs;

use App\Models\StatUser;
use App\Models\StatUserServer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class StatUserJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected array $data;
    protected array $server;
    protected string $protocol;
    protected string $recordType;

    public $tries = 3;
    public $timeout = 60;
    public $maxExceptions = 3;

    /**
     * Calculate the number of seconds to wait before retrying the job.
     */
    public function backoff(): array
    {
        return [1, 5, 10];
    }

    /**
     * Create a new job instance.
     */
    public function __construct(array $server, array $data, string $protocol, string $recordType = 'd')
    {
        $this->onQueue('stat');
        $this->data = $data;
        $this->server = $server;
        $this->protocol = $protocol;
        $this->recordType = $recordType;
    }

    public function handle(): void
    {
        $recordAt = $this->recordType === 'm'
            ? strtotime(date('Y-m-01'))
            : strtotime(date('Y-m-d'));

        try {
            DB::transaction(function () use ($recordAt) {
                foreach ($this->data as $uid => $v) {
                    $this->processUserStat($uid, $v, $recordAt);
                    $this->processUserServerStat($uid, $v, $recordAt);
                }
            }, 3);
        } catch (\Exception $e) {
            Log::error('StatUserJob failed for server ' . $this->server['id'] . ': ' . $e->getMessage());
            throw $e;
        }
    }

    protected function processUserServerStat(int $uid, array $v, int $recordAt): void
    {
        $key = [
            'user_id' => $uid,
            'server_id' => $this->server['id'],
            'server_rate' => number_format($this->server['rate'], 2, '.', ''),
            'record_at' => $recordAt,
            'record_type' => $this->recordType,
        ];
        $traffic = [
            'u' => intval($v[0] * $this->server['rate']),
            'd' => intval($v[1] * $this->server['rate']),
        ];
        $now = time();
        $values = $key + $traffic + ['created_at' => $now, 'updated_at' => $now];
        $query = StatUserServer::query()->toBase();

        if ($query->getConnection()->getDriverName() === 'sqlite') {
            // SQLite has no unique index for this bucket. Keep the update/insert in the job transaction.
            if ($query->where($key)->incrementEach($traffic, ['updated_at' => $now]) === 0) {
                $query->insert($values);
            }
            return;
        }

        $postgres = $query->getConnection()->getDriverName() === 'pgsql';
        $table = $query->getGrammar()->wrapTable($query->from);
        $query->upsert($values, array_keys($key), [
            'u' => DB::raw($postgres ? "{$table}.u + EXCLUDED.u" : 'u + VALUES(u)'),
            'd' => DB::raw($postgres ? "{$table}.d + EXCLUDED.d" : 'd + VALUES(d)'),
            'updated_at' => $now,
        ]);
    }

    protected function processUserStat(int $uid, array $v, int $recordAt): void
    {
        $driver = config('database.default');
        if ($driver === 'sqlite') {
            $this->processUserStatForSqlite($uid, $v, $recordAt);
        } elseif ($driver === 'pgsql') {
            $this->processUserStatForPostgres($uid, $v, $recordAt);
        } else {
            $this->processUserStatForOtherDatabases($uid, $v, $recordAt);
        }
    }

    protected function processUserStatForSqlite(int $uid, array $v, int $recordAt): void
    {
        DB::transaction(function () use ($uid, $v, $recordAt) {
            $existingRecord = StatUser::where([
                'user_id' => $uid,
                'server_rate' => $this->server['rate'],
                'record_at' => $recordAt,
                'record_type' => $this->recordType,
            ])->first();

            if ($existingRecord) {
                $existingRecord->update([
                    'u' => $existingRecord->u + intval($v[0] * $this->server['rate']),
                    'd' => $existingRecord->d + intval($v[1] * $this->server['rate']),
                    'updated_at' => time(),
                ]);
            } else {
                StatUser::create([
                    'user_id' => $uid,
                    'server_rate' => $this->server['rate'],
                    'record_at' => $recordAt,
                    'record_type' => $this->recordType,
                    'u' => intval($v[0] * $this->server['rate']),
                    'd' => intval($v[1] * $this->server['rate']),
                    'created_at' => time(),
                    'updated_at' => time(),
                ]);
            }
        }, 3);
    }

    protected function processUserStatForOtherDatabases(int $uid, array $v, int $recordAt): void
    {
        StatUser::upsert(
            [
                'user_id' => $uid,
                'server_rate' => $this->server['rate'],
                'record_at' => $recordAt,
                'record_type' => $this->recordType,
                'u' => intval($v[0] * $this->server['rate']),
                'd' => intval($v[1] * $this->server['rate']),
                'created_at' => time(),
                'updated_at' => time(),
            ],
            ['user_id', 'server_rate', 'record_at', 'record_type'],
            [
                'u' => DB::raw("u + VALUES(u)"),
                'd' => DB::raw("d + VALUES(d)"),
                'updated_at' => time(),
            ]
        );
    }

    /**
     * PostgreSQL upsert with arithmetic increments using ON CONFLICT ... DO UPDATE
     */
    protected function processUserStatForPostgres(int $uid, array $v, int $recordAt): void
    {
        $table = (new StatUser())->getTable();
        $now = time();
        $u = intval($v[0] * $this->server['rate']);
        $d = intval($v[1] * $this->server['rate']);

        $sql = "INSERT INTO {$table} (user_id, server_rate, record_at, record_type, u, d, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ON CONFLICT (user_id, server_rate, record_at)
                DO UPDATE SET
                    u = {$table}.u + EXCLUDED.u,
                    d = {$table}.d + EXCLUDED.d,
                    updated_at = EXCLUDED.updated_at";

        DB::statement($sql, [
            $uid,
            $this->server['rate'],
            $recordAt,
            $this->recordType,
            $u,
            $d,
            $now,
            $now,
        ]);
    }
}
