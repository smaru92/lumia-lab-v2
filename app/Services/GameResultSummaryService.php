<?php

namespace App\Services;

use App\Models\GameResultSummary;
use App\Models\VersionHistory;
use App\Traits\ErDevTrait;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class GameResultSummaryService extends BaseSummaryService
{
    use ErDevTrait;

    public function __construct()
    {
        parent::__construct('updateGameResultSummary');
    }

    public function updateGameResultSummary($versionSeason = null, $versionMajor = null, $versionMinor = null, $versionHotfix = null)
    {
        $this->updateSummary($versionSeason, $versionMajor, $versionMinor, $versionHotfix);
    }

    protected function getSummaryModel(): string
    {
        return GameResultSummary::class;
    }

    protected function getSummaryTableBaseName(): string
    {
        return 'game_results_summary';
    }

    protected function ensureTableExists(string $tableName): void
    {
        $this->versionedTableManager->ensureGameResultSummaryTableExists($tableName);
    }

    protected function getGameResults(array $params): iterable
    {
        // getGameResultMain returns an array ['data' => [...]], so we extract the data part.
        return $this->gameResultService->getGameResultMain($params)['data'] ?? [];
    }

    protected function transformData(object|array $gameResult, string $minTier, int $minScore): array
    {
        // In this specific service, $gameResult is an associative array, not an object.
        return [
            'character_id' => $gameResult['characterId'],
            'character_name' => $gameResult['name'],
            'weapon_type' => $gameResult['weaponType'],
            'meta_tier' => $gameResult['metaTier'],
            'meta_score' => $gameResult['metaScore'],
            'game_count' => $gameResult['gameCount'],
            'min_tier' => $minTier,
            'min_score' => $minScore,
            'positive_game_count' => $gameResult['positiveGameCount'],
            'negative_game_count' => $gameResult['negativeGameCount'],
            'game_count_percent' => $gameResult['gameCountPercent'],
            'positive_game_count_percent' => $gameResult['positiveGameCountPercent'],
            'negative_game_count_percent' => $gameResult['negativeGameCountPercent'],
            'top1_count' => $gameResult['top1Count'],
            'top2_count' => $gameResult['top2Count'],
            'top4_count' => $gameResult['top4Count'],
            'top1_count_percent' => $gameResult['top1CountPercent'],
            'top2_count_percent' => $gameResult['top2CountPercent'],
            'top4_count_percent' => $gameResult['top4CountPercent'],
            'endgame_win_percent' => $gameResult['endgameWinPercent'],
            'avg_mmr_gain' => $gameResult['avgMmrGain'],
            'avg_team_kill_score' => $gameResult['avgTeamKillScore'],
            'avg_damage' => $gameResult['avgDamage'] ?? null,
            'avg_damage_per_min' => $gameResult['avgDamagePerMin'] ?? null,
            'positive_avg_mmr_gain' => $gameResult['positiveAvgMmrGain'],
            'negative_avg_mmr_gain' => $gameResult['negativeAvgMmrGain'],
            'updated_at' => now(),
            'created_at' => now(),
        ];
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

        return VersionedGameTableManager::getTableName($this->getSummaryTableBaseName(), [
            'version_season' => $versionSeason,
            'version_major' => $versionMajor,
            'version_minor' => $versionMinor,
            'version_hotfix' => $versionHotfix,
        ]);
    }

    public function getList(array $filters)
    {
        $tableName = $this->getVersionedTableName($filters);

        // 테이블 존재 여부 확인
        if (!Schema::hasTable($tableName)) {
            return collect();
        }

        // version 필터는 테이블명에 포함되므로 제거
        unset($filters['version_season'], $filters['version_major'], $filters['version_minor'], $filters['version_hotfix']);

        // 메인 페이지용: 랭킹 계산 제거로 성능 최적화 (랭킹은 detail 페이지에서만 사용)
        return DB::table($tableName)
            ->where($filters)
            ->orderBy('meta_score', 'desc')
            ->get();
    }
    public function getDetail(array $filters)
    {
        $tableName = $this->getVersionedTableName($filters);

        // 테이블 존재 여부 확인
        if (!Schema::hasTable($tableName)) {
            return null;
        }

        $subQueryFilter = $filters;
        unset($subQueryFilter['character_name']);
        unset($subQueryFilter['weapon_type']);
        unset($subQueryFilter['version_season'], $subQueryFilter['version_major'], $subQueryFilter['version_minor'], $subQueryFilter['version_hotfix']);

        $subQuery = DB::table($tableName)
            ->select(
                '*',
                DB::raw("RANK() OVER (ORDER BY meta_score DESC) AS meta_score_rank"),
                DB::raw("RANK() OVER (ORDER BY game_count DESC) AS game_count_rank"),
                DB::raw("RANK() OVER (ORDER BY top1_count_percent DESC) AS top1_count_percent_rank"),
                DB::raw("RANK() OVER (ORDER BY top2_count_percent DESC) AS top2_count_percent_rank"),
                DB::raw("RANK() OVER (ORDER BY top4_count_percent DESC) AS top4_count_percent_rank"),
                DB::raw("RANK() OVER (ORDER BY endgame_win_percent DESC) AS endgame_win_percent_rank"),
                DB::raw("RANK() OVER (ORDER BY avg_mmr_gain DESC) AS avg_mmr_gain_rank"),
                DB::raw("RANK() OVER (ORDER BY avg_team_kill_score DESC) AS avg_team_kill_score_rank"),
                DB::raw("RANK() OVER (ORDER BY positive_game_count_percent DESC) AS positive_game_count_percent_rank"),
                DB::raw("RANK() OVER (ORDER BY negative_game_count_percent ASC) AS negative_game_count_percent_rank"),
                DB::raw("RANK() OVER (ORDER BY positive_avg_mmr_gain DESC) AS positive_avg_mmr_gain_rank"),
                DB::raw("RANK() OVER (ORDER BY negative_avg_mmr_gain DESC) AS negative_avg_mmr_gain_rank"),
                ...$this->damageRankSelects($tableName, '')
            )
            ->where($subQueryFilter);

        return DB::table(DB::raw("({$subQuery->toSql()}) as ranked"))
            ->mergeBindings($subQuery)
            ->where('character_name', $filters['character_name'])
            ->where('weapon_type', $filters['weapon_type'])
            ->first();
    }

    /**
     * 피해량 순위. 피해량이 없는 행(NULL)은 DESC 정렬에서 맨 뒤로 간다.
     * 컬럼을 붙이기 전에 만들어진 테이블(섀도 교체 직전 복사본 등)에서도 깨지지 않게 확인한다
     */
    private function damageRankSelects(string $tableName, string $partition): array
    {
        if (!Schema::hasColumn($tableName, 'avg_damage')) {
            return [];
        }

        return [
            DB::raw("RANK() OVER ({$partition}ORDER BY avg_damage DESC) AS avg_damage_rank"),
            DB::raw("RANK() OVER ({$partition}ORDER BY avg_damage_per_min DESC) AS avg_damage_per_min_rank"),
        ];
    }

    public function getDetailBulk(array $filters, array $tierRange)
    {
        $tableName = $this->getVersionedTableName($filters);

        // 테이블 존재 여부 확인
        if (!Schema::hasTable($tableName)) {
            return [];
        }

        // 모든 티어를 한 번에 조회 (성능 최적화)
        $baseFilters = $filters;
        unset($baseFilters['character_name']);
        unset($baseFilters['weapon_type']);
        unset($baseFilters['min_tier']);
        unset($baseFilters['version_season'], $baseFilters['version_major'], $baseFilters['version_minor'], $baseFilters['version_hotfix']);

        // PARTITION BY min_tier로 각 티어별 랭킹을 한 번에 계산
        $subQuery = DB::table($tableName)
            ->select(
                '*',
                DB::raw("RANK() OVER (PARTITION BY min_tier ORDER BY meta_score DESC) AS meta_score_rank"),
                DB::raw("RANK() OVER (PARTITION BY min_tier ORDER BY game_count DESC) AS game_count_rank"),
                DB::raw("RANK() OVER (PARTITION BY min_tier ORDER BY top1_count_percent DESC) AS top1_count_percent_rank"),
                DB::raw("RANK() OVER (PARTITION BY min_tier ORDER BY top2_count_percent DESC) AS top2_count_percent_rank"),
                DB::raw("RANK() OVER (PARTITION BY min_tier ORDER BY top4_count_percent DESC) AS top4_count_percent_rank"),
                DB::raw("RANK() OVER (PARTITION BY min_tier ORDER BY endgame_win_percent DESC) AS endgame_win_percent_rank"),
                DB::raw("RANK() OVER (PARTITION BY min_tier ORDER BY avg_mmr_gain DESC) AS avg_mmr_gain_rank"),
                DB::raw("RANK() OVER (PARTITION BY min_tier ORDER BY avg_team_kill_score DESC) AS avg_team_kill_score_rank"),
                DB::raw("RANK() OVER (PARTITION BY min_tier ORDER BY positive_game_count_percent DESC) AS positive_game_count_percent_rank"),
                DB::raw("RANK() OVER (PARTITION BY min_tier ORDER BY negative_game_count_percent ASC) AS negative_game_count_percent_rank"),
                DB::raw("RANK() OVER (PARTITION BY min_tier ORDER BY positive_avg_mmr_gain DESC) AS positive_avg_mmr_gain_rank"),
                DB::raw("RANK() OVER (PARTITION BY min_tier ORDER BY negative_avg_mmr_gain DESC) AS negative_avg_mmr_gain_rank"),
                DB::raw("COUNT(*) OVER (PARTITION BY min_tier) AS rank_count"),
                ...$this->damageRankSelects($tableName, 'PARTITION BY min_tier ')
            )
            ->where($baseFilters);

        // 필요한 티어들만 필터링
        $tierList = array_map(function($tier) {
            return $tier['tier'] . $tier['tierNumber'];
        }, $tierRange);

        $results = DB::table(DB::raw("({$subQuery->toSql()}) as ranked"))
            ->mergeBindings($subQuery)
            ->where('character_name', $filters['character_name'])
            ->where('weapon_type', $filters['weapon_type'])
            ->whereIn('min_tier', $tierList)
            ->get();

        // 티어별로 그룹화 (먼저 임시 배열에 저장)
        $tempResults = [];
        foreach ($results as $result) {
            $tempResults[$result->min_tier] = $result;
        }

        // tierRange 순서대로 정렬된 결과 배열 생성
        $groupedResults = [];
        foreach ($tierRange as $tier) {
            $tierKey = $tier['tier'] . $tier['tierNumber'];
            if (isset($tempResults[$tierKey])) {
                $groupedResults[$tierKey] = $tempResults[$tierKey];
            }
        }

        return $groupedResults;
    }
}

