<?php

namespace App\Console\Commands;

use App\Services\VersionedGameTableManager;
use GuzzleHttp\Client;
use GuzzleHttp\Promise;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 피해량 수집(2027-01-01) 이전 게임의 damage_to_player / play_time 을 API 에서 다시 받아 채운다.
 *
 * 수집기(fetch:game-results)와 같은 API 키를 쓴다. 수집기는 요청 제한(403/429)에 걸린 게임을
 * "없는 게임"으로 보고 다음 번호로 넘어가 버리므로(그 게임은 영영 빠진다), 수집기와 겹치지 않게 돈다.
 * - 수집기가 도는 동안(스케줄 뮤텍스가 cache_locks 에 있는 동안)은 쉰다
 * - 수집기가 시작되는 매분 0초 전후(58초~3초)에도 쉰다 (뮤텍스가 잡히기 직전 경합 방지)
 * - 403/429 를 받으면 1분 쉬고 같은 게임부터 다시. 연속 10번이면 중단
 *
 * 피해량이 NULL 인 게임만 고르므로 중간에 멈춰도 다시 실행하면 이어서 한다.
 */
class BackfillGameDamage extends Command
{
    protected $signature = 'backfill:game-damage
        {version=13.4.0 : 대상 버전 (예: 13.4.0, 12.2.0b)}
        {--concurrency=5 : 동시에 보내는 요청 수}
        {--limit=0 : 최대 게임 수 (0 = 전부)}
        {--collector-lock=framework/schedule-e6a16a5f03fd71425ebfaf04e1e12cd9bd3b9b86 : 수집기 스케줄 뮤텍스 키 (캐시 접두어 제외)}';

    protected $description = '예전 게임의 피해량/플레이 시간을 API 에서 다시 받아 채운다';

    private Client $client;

    public function handle(): int
    {
        $parts = parse_version_key($this->argument('version'));
        $table = VersionedGameTableManager::getTableName('game_results', $parts);
        (new VersionedGameTableManager())->ensureGameResultDamageColumns($table);

        $this->client = new Client();
        $concurrency = max(1, (int) $this->option('concurrency'));
        $limit = (int) $this->option('limit');

        $remaining = DB::table($table)->whereNull('damage_to_player')->distinct()->count('game_id');
        $target = $limit > 0 ? min($limit, $remaining) : $remaining;
        $this->info("{$table}: 피해량 없는 게임 " . number_format($remaining) . "개, 이번 대상 " . number_format($target) . '개');

        $lastGameId = 0;
        $done = 0;
        $updatedRows = 0;
        $missing = 0;
        $blockedStreak = 0;
        $startedAt = microtime(true);

        while ($done < $target) {
            $gameIds = DB::table($table)
                ->whereNull('damage_to_player')
                ->where('game_id', '>', $lastGameId)
                ->distinct()
                ->orderBy('game_id')
                ->limit(200)
                ->pluck('game_id')
                ->all();
            if (empty($gameIds)) {
                break;
            }

            foreach (array_chunk($gameIds, $concurrency) as $batch) {
                if ($done >= $target) {
                    break 2;
                }
                $this->waitForCollector();

                $results = $this->fetch($batch);
                if (in_array('blocked', $results, true)) {
                    if (++$blockedStreak >= 10) {
                        $this->error('요청 제한이 계속돼 중단합니다. 다시 실행하면 이어서 합니다.');
                        return self::FAILURE;
                    }
                    $this->warn("요청 제한(403/429) - 60초 쉬고 다시 ({$blockedStreak}/10)");
                    sleep(60);
                    // 이 배치부터 다시 (아직 안 채운 게임은 다음 조회에 그대로 나온다)
                    $lastGameId = min($batch) - 1;
                    continue 2;
                }
                $blockedStreak = 0;

                foreach ($results as $gameId => $data) {
                    if (!is_array($data)) {
                        $missing++;
                        continue;
                    }
                    $updatedRows += $this->updateGame($table, (int) $gameId, $data['userGames'] ?? []);
                }
                $done += count($batch);
                $lastGameId = max($batch);

                if ($done % 500 < $concurrency) {
                    $elapsed = microtime(true) - $startedAt;
                    $eta = $done > 0 ? ($target - $done) * $elapsed / $done : 0;
                    $this->line(sprintf(
                        '[%s] %s / %s 게임, %s행, 못 받음 %d, 남은 시간 약 %d분',
                        date('H:i:s'), number_format($done), number_format($target),
                        number_format($updatedRows), $missing, $eta / 60
                    ));
                }
            }
        }

        $this->info(sprintf('완료: %s 게임, %s행 갱신, 못 받은 게임 %d', number_format($done), number_format($updatedRows), $missing));

        return self::SUCCESS;
    }

    /**
     * @return array<int, array|string|null> 게임ID => 응답 / 'blocked'(요청 제한) / null(없음·오류)
     */
    private function fetch(array $gameIds): array
    {
        $promises = [];
        foreach ($gameIds as $gameId) {
            $promises[$gameId] = $this->client->getAsync('https://open-api.bser.io/v1/games/' . $gameId, [
                'headers' => ['Content-Type' => 'application/json', 'x-api-key' => config('erDev.apiKey')],
                'timeout' => 10,
                'connect_timeout' => 5,
                'http_errors' => false,
            ]);
        }

        $results = [];
        foreach (Promise\Utils::settle($promises)->wait() as $gameId => $response) {
            if ($response['state'] !== 'fulfilled') {
                $results[$gameId] = null;
                continue;
            }
            $status = $response['value']->getStatusCode();
            if ($status === 403 || $status === 429) {
                $results[$gameId] = 'blocked';
                continue;
            }
            $body = json_decode((string) $response['value']->getBody(), true);
            $results[$gameId] = $status === 200 && ($body['code'] ?? null) === 200 ? $body : null;
        }

        return $results;
    }

    /** 한 게임의 선수들을 닉네임으로 맞춰 한 번에 갱신 */
    private function updateGame(string $table, int $gameId, array $userGames): int
    {
        $damageCase = [];
        $timeCase = [];
        $bindings = [];
        $timeBindings = [];
        $nicknames = [];
        foreach ($userGames as $user) {
            if (!isset($user['nickname']) || !array_key_exists('damageToPlayer', $user)) {
                continue;
            }
            $damageCase[] = 'WHEN ? THEN ?';
            $bindings[] = $user['nickname'];
            $bindings[] = $user['damageToPlayer'];
            $timeCase[] = 'WHEN ? THEN ?';
            $timeBindings[] = $user['nickname'];
            $timeBindings[] = $user['playTime'] ?? null;
            $nicknames[] = $user['nickname'];
        }
        if (empty($nicknames)) {
            return 0;
        }

        $in = implode(',', array_fill(0, count($nicknames), '?'));
        $sql = "UPDATE `{$table}` SET
                    damage_to_player = CASE nickname " . implode(' ', $damageCase) . " END,
                    play_time = CASE nickname " . implode(' ', $timeCase) . " END
                WHERE game_id = ? AND damage_to_player IS NULL AND nickname IN ({$in})";

        return DB::update($sql, array_merge($bindings, $timeBindings, [$gameId], $nicknames));
    }

    /** 수집기가 도는 중이거나 곧 시작하면 기다린다 */
    private function waitForCollector(): void
    {
        $lockKey = config('cache.prefix') . $this->option('collector-lock');
        while (true) {
            $second = (int) date('s');
            $collectorRunning = DB::table('cache_locks')
                ->where('key', $lockKey)
                ->where('expiration', '>', time())
                ->exists();
            if (!$collectorRunning && $second >= 4 && $second <= 57) {
                return;
            }
            sleep(1);
        }
    }
}
