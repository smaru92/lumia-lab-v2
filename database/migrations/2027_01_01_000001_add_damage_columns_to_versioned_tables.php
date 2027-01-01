<?php

use App\Services\VersionedGameTableManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 피해량 (API damageToPlayer / playTime) 컬럼을 이미 있는 버전별 테이블에 붙인다.
     *
     * - 전적: damage_to_player, play_time
     * - 캐릭터 단위 요약 8종: avg_damage, avg_damage_per_min
     *   (캐릭터 구분 없는 공통 지표인 장비 메인 / 초반 장비 / 특성 메인 요약에는 넣지 않는다)
     * - 지표 추이 스냅샷: 누적 / 일일 각 2개
     *
     * 새로 만드는 테이블과 수집 중인 테이블은 VersionedGameTableManager 가 같은 컬럼을 붙이므로
     * 이 마이그레이션은 예전 버전 테이블을 화면에서 읽을 때 컬럼이 없어 실패하지 않게 하는 용도다.
     * 맨 뒤에 붙는 NULL 컬럼이라 MariaDB 가 즉시(INSTANT) 추가한다.
     */
    private const SUMMARY_PATTERNS = [
        'game_results_summary_v%',
        'game_results_rank_summary_v%',
        'game_results_equipment_summary_v%',
        'game_results_tactical_skill_summary_v%',
        'game_results_trait_summary_v%',
        'game_results_trait_combination_summary_v%',
        'game_results_skill_order_summary_v%',
        'game_results_synergy_summary_v%',
    ];

    public function up(): void
    {
        $manager = new VersionedGameTableManager();

        // 집계 쿼리가 전적 테이블을 잡고 있으면 ALTER 가 잠금을 기다리며 수집 INSERT 까지 막는다.
        // 30초씩 끊어서 다시 시도한다
        DB::statement('SET SESSION lock_wait_timeout = 30');

        foreach ($this->tables('game_results_v%') as $tableName) {
            $this->retry(fn () => $manager->ensureGameResultDamageColumns($tableName), $tableName);
        }
        foreach (self::SUMMARY_PATTERNS as $pattern) {
            foreach ($this->tables($pattern) as $tableName) {
                $this->retry(fn () => $manager->ensureSummaryDamageColumns($tableName), $tableName);
            }
        }

        Schema::table('game_results_summary_snapshots', function (Blueprint $table) {
            $table->float('avg_damage')->nullable()->after('endgame_win_percent');
            $table->float('avg_damage_per_min')->nullable()->after('avg_damage');
            $table->float('daily_avg_damage')->nullable()->after('daily_endgame_win_percent');
            $table->float('daily_avg_damage_per_min')->nullable()->after('daily_avg_damage');
        });
    }

    public function down(): void
    {
        Schema::table('game_results_summary_snapshots', function (Blueprint $table) {
            $table->dropColumn(['avg_damage', 'avg_damage_per_min', 'daily_avg_damage', 'daily_avg_damage_per_min']);
        });
        // 버전별 테이블의 컬럼은 남겨 둔다 (코드가 컬럼이 있으면 다시 쓰기만 한다)
    }

    private function retry(callable $add, string $tableName): void
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                // ensureGameResultDamageColumns 는 실패하면 false 를 돌려준다
                if ($add() !== false) {
                    return;
                }
                $error = 'lock wait timeout';
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }
            if ($attempt >= 20) {
                throw new \RuntimeException("{$tableName}: 컬럼 추가 실패 ({$error})");
            }
            echo "{$tableName}: 재시도 {$attempt} ({$error})\n";
            sleep(5);
        }
    }

    private function tables(string $pattern): array
    {
        $tables = array_map(
            fn ($row) => array_values((array) $row)[0],
            DB::select('SHOW TABLES LIKE ' . DB::getPdo()->quote($pattern)) // SHOW 문은 바인딩을 못 받는다
        );

        // 섀도 교체 중인 임시 테이블(_new / _old)은 건너뛴다. 교체가 끝나면 원본에서 LIKE 로 다시 만든다
        return array_values(array_filter(
            $tables,
            fn ($name) => preg_match('/_v\d+_\d+_\d+[a-z]{0,2}$/', $name)
        ));
    }
};
