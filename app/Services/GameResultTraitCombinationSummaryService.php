<?php

namespace App\Services;

use App\Models\GameResultTraitCombinationSummary;
use App\Models\VersionHistory;
use App\Traits\ErDevTrait;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class GameResultTraitCombinationSummaryService
{
    use ErDevTrait;

    protected RankRangeService $rankRangeService;
    protected GameResultService $gameResultService;
    protected VersionedGameTableManager $versionedTableManager;
    protected string $logChannel = 'updateGameResultTraitCombinationSummary';

    public function __construct()
    {
        $this->rankRangeService = new RankRangeService();
        $this->gameResultService = new GameResultService();
        $this->versionedTableManager = new VersionedGameTableManager();
    }

    protected function getVersionedTableName(array $filters): string
    {
        $versionSeason = $filters['version_season'] ?? null;
        $versionMajor = $filters['version_major'] ?? null;
        $versionMinor = $filters['version_minor'] ?? null;
        $versionHotfix = $filters['version_hotfix'] ?? null;

        // 버전이 아예 지정되지 않은 경우에만 최신 버전으로 채운다.
        // 핫픽스는 null 자체가 "핫픽스 없는 버전"을 뜻하므로 개별 폴백을 하면 안 된다.
        if ($versionSeason === null || $versionMajor === null || $versionMinor === null) {
            $latestVersion = VersionHistory::active()->newestVersionFirst()->first();
            $versionSeason = $versionSeason ?? $latestVersion->version_season;
            $versionMajor = $versionMajor ?? $latestVersion->version_major;
            $versionMinor = $versionMinor ?? $latestVersion->version_minor;
            $versionHotfix = $versionHotfix ?? $latestVersion->version_hotfix;
        }

        return VersionedGameTableManager::getTableName('game_results_trait_combination_summary', [
            'version_season' => $versionSeason,
            'version_major' => $versionMajor,
            'version_minor' => $versionMinor,
            'version_hotfix' => $versionHotfix,
        ]);
    }

    /**
     * 특성 조합별 통계 데이터 갱신
     */
    public function updateGameResultTraitCombinationSummary($versionSeason = null, $versionMajor = null, $versionMinor = null, $versionHotfix = null)
    {
        DB::disableQueryLog();
        Log::channel($this->logChannel)->info('S: game result trait combination summary');

        // 버전 인자가 하나도 없으면 최신 버전(핫픽스 포함)을 대상으로 집계한다.
        $versionGiven = $versionSeason !== null || $versionMajor !== null || $versionMinor !== null;
        $latestVersion = VersionHistory::active()->newestVersionFirst()->first();
        $versionSeason = $versionSeason ?? $latestVersion->version_season;
        $versionMajor = $versionMajor ?? $latestVersion->version_major;
        $versionMinor = $versionMinor ?? $latestVersion->version_minor;
        if (!$versionGiven) {
            $versionHotfix = $versionHotfix ?? $latestVersion->version_hotfix;
        }

        // 버전별 테이블명 생성
        $versionFilters = [
            'version_season' => $versionSeason,
            'version_major' => $versionMajor,
            'version_minor' => $versionMinor,
            'version_hotfix' => $versionHotfix,
        ];
        $tableName = VersionedGameTableManager::getTableName('game_results_trait_combination_summary', $versionFilters);

        Log::channel($this->logChannel)->info("Using versioned table: {$tableName}");

        // 테이블 존재 확인 및 생성
        $this->versionedTableManager->ensureGameResultTraitCombinationSummaryTableExists($tableName);

        $tiers = $this->tierRange;

        // 섀도 테이블에 채운 뒤 원자적으로 교체한다 (BaseSummaryService 와 같은 방식).
        // 예전에는 TRUNCATE 후 바로 insert 해서 집계가 도는 동안 화면이 비었다.
        // LIKE/RENAME 은 DDL 이므로 트랜잭션 밖에서 실행
        $shadowTableName = $tableName . '_new';
        DB::statement("DROP TABLE IF EXISTS `{$shadowTableName}`");
        DB::statement("CREATE TABLE `{$shadowTableName}` LIKE `{$tableName}`");
        Log::channel($this->logChannel)->info("Created shadow table: {$shadowTableName}");

        // 티어별 데이터 처리
        $insertChunkSize = 500;
        $totalInserted = 0;
        $batchData = [];

        try {
            foreach ($tiers as $tier) {
                echo "game result trait combination S : {$tier['tier']} {$tier['tierNumber']} \n";

                $minScore = $this->rankRangeService->getMinScore($tier['tier'], $tier['tierNumber'], $versionFilters) ?: 0;
                $minTier = $tier['tier'] . $tier['tierNumber'];

                $gameResults = $this->gameResultService->getGameResultByTraitCombination([
                    'version_season' => $versionSeason,
                    'version_major' => $versionMajor,
                    'version_minor' => $versionMinor,
                    'version_hotfix' => $versionHotfix,
                    'min_tier' => $minTier,
                    'min_score' => $minScore,
                ]);

                foreach ($gameResults['data'] as $item) {
                    $batchData[] = [
                        'character_id' => $item['characterId'],
                        'character_name' => $item['characterName'],
                        'weapon_type' => $item['weaponType'],
                        'trait_ids' => $item['traitIds'],
                        'min_tier' => $minTier,
                        'min_score' => $minScore,
                        'game_count' => $item['gameCount'],
                        'positive_game_count' => $item['positiveGameCount'],
                        'negative_game_count' => $item['negativeGameCount'],
                        'game_count_percent' => $item['gameCountPercent'],
                        'positive_game_count_percent' => $item['positiveGameCountPercent'],
                        'negative_game_count_percent' => $item['negativeGameCountPercent'],
                        'top1_count' => $item['top1Count'],
                        'top2_count' => $item['top2Count'],
                        'top4_count' => $item['top4Count'],
                        'top1_count_percent' => $item['top1CountPercent'],
                        'top2_count_percent' => $item['top2CountPercent'],
                        'top4_count_percent' => $item['top4CountPercent'],
                        'endgame_win_percent' => $item['endgameWinPercent'],
                        'avg_mmr_gain' => $item['avgMmrGain'],
                        'positive_avg_mmr_gain' => $item['positiveAvgMmrGain'],
                        'negative_avg_mmr_gain' => $item['negativeAvgMmrGain'],
                        'avg_team_kill_score' => $item['avgTeamKillScore'],
                        'avg_damage' => $item['avgDamage'] ?? null,
                        'avg_damage_per_min' => $item['avgDamagePerMin'] ?? null,
                        'updated_at' => now(),
                        'created_at' => now(),
                    ];

                    if (count($batchData) >= $insertChunkSize) {
                        DB::table($shadowTableName)->insert($batchData);
                        $totalInserted += count($batchData);
                        $batchData = [];

                        if ($totalInserted % 5000 === 0) {
                            gc_collect_cycles();
                        }
                    }
                }

                unset($gameResults);
                gc_collect_cycles();
            }

            // 남은 데이터 insert
            if (!empty($batchData)) {
                DB::table($shadowTableName)->insert($batchData);
                $totalInserted += count($batchData);
            }

            Log::channel($this->logChannel)->info("Inserted {$totalInserted} new records into shadow table");

            // 원자적 테이블 교체: 사용자에게 데이터 공백 없이 교체됨
            $oldTableName = $tableName . '_old';
            DB::statement("DROP TABLE IF EXISTS `{$oldTableName}`");
            DB::statement("RENAME TABLE `{$tableName}` TO `{$oldTableName}`, `{$shadowTableName}` TO `{$tableName}`");
            DB::statement("DROP TABLE IF EXISTS `{$oldTableName}`");
            Log::channel($this->logChannel)->info("Swapped shadow table to production: {$tableName}");
            Log::channel($this->logChannel)->info('E: game result trait combination summary');
        } catch (\Exception $e) {
            // 실패 시 섀도 테이블만 정리하고 원본은 그대로 둔다
            DB::statement("DROP TABLE IF EXISTS `{$shadowTableName}`");
            Log::channel($this->logChannel)->error('Error: ' . $e->getMessage());
            Log::channel($this->logChannel)->error($e->getTraceAsString());
            throw $e;
        } finally {
            gc_collect_cycles();
        }
    }

    /**
     * 캐릭터별 특성 조합 통계 조회
     */
    public function getDetail(array $filters)
    {
        $tableName = $this->getVersionedTableName($filters);

        // 테이블 존재 여부 확인
        if (!Schema::hasTable($tableName)) {
            return [
                'data' => collect(),
                'total' => 0,
            ];
        }

        unset($filters['version_season'], $filters['version_major'], $filters['version_minor'], $filters['version_hotfix']);

        // weapon_type 영어로 변환
        if (isset($filters['weapon_type'])) {
            $filters['weapon_type'] = $this->replaceWeaponType($filters['weapon_type'], 'en');
        }

        $query = DB::table($tableName);

        if (isset($filters['min_tier'])) {
            $query->where('min_tier', $filters['min_tier']);
            unset($filters['min_tier']);
        }
        if (isset($filters['character_name'])) {
            $query->where('character_name', $filters['character_name']);
            unset($filters['character_name']);
        }
        if (isset($filters['weapon_type']) && $filters['weapon_type'] !== 'All') {
            $query->where('weapon_type', $filters['weapon_type']);
        }

        $data = $query->orderBy('game_count', 'desc')->get();

        $total = 0;
        foreach ($data as $item) {
            $total += $item->game_count;
        }

        return [
            'data' => $data,
            'total' => $total,
        ];
    }
}