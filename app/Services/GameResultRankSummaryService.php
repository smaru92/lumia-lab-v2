<?php

namespace App\Services;

use App\Models\GameResultRankSummary;
use App\Models\VersionHistory;
use App\Traits\ErDevTrait;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class GameResultRankSummaryService extends BaseSummaryService
{
    use ErDevTrait;

    public function __construct()
    {
        parent::__construct('updateGameResultRankSummary');
    }

    public function updateGameResultRankSummary($versionSeason = null, $versionMajor = null, $versionMinor = null, $versionHotfix = null)
    {
        $this->updateSummary($versionSeason, $versionMajor, $versionMinor, $versionHotfix);
    }

    protected function getSummaryModel(): string
    {
        return GameResultRankSummary::class;
    }

    protected function getSummaryTableBaseName(): string
    {
        return 'game_results_rank_summary';
    }

    protected function ensureTableExists(string $tableName): void
    {
        $this->versionedTableManager->ensureGameResultRankSummaryTableExists($tableName);
    }

    protected function getGameResults(array $params): iterable
    {
        return $this->gameResultService->getGameResultByGameRank($params);
    }

    protected function transformData(object|array $gameResult, string $minTier, int $minScore): array
    {
        return [
            'character_id' => $gameResult->character_id,
            'character_name' => $gameResult->name,
            'weapon_type' => $gameResult->weapon_type,
            'game_rank' => $gameResult->game_rank,
            'game_rank_count' => $gameResult->game_rank_count,
            'avg_mmr_gain' => $gameResult->avg_mmr_gain,
            'avg_team_kill_score' => $gameResult->avg_team_kill_score ?? null,
            'avg_damage' => isset($gameResult->avg_damage) ? round($gameResult->avg_damage, 1) : null,
            'avg_damage_per_min' => isset($gameResult->avg_damage_per_min) ? round($gameResult->avg_damage_per_min, 1) : null,
            'positive_count' => $gameResult->positive_count,
            'negative_count' => $gameResult->negative_count,
            'positive_avg_mmr_gain' => $gameResult->positive_avg_mmr_gain,
            'negative_avg_mmr_gain' => $gameResult->negative_avg_mmr_gain,
            'min_tier' => $minTier,
            'min_score' => $minScore,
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

    public function getDetail(array $filters)
    {
        $tableName = $this->getVersionedTableName($filters);

        // 테이블 존재 여부 확인
        if (!Schema::hasTable($tableName)) {
            return collect();
        }

        $filters['weapon_type'] = $this->replaceWeaponType($filters['weapon_type'], 'en');
        unset($filters['version_season'], $filters['version_major'], $filters['version_minor'], $filters['version_hotfix']);

        $data = DB::table($tableName)
            ->where($filters)
            ->orderBy('game_rank', 'asc')
            ->get();

        $total = 0;
        foreach ($data as $item) {
            $total += $item->game_rank_count;
            $item->positive_count_percent = $item->game_rank_count ? $item->positive_count / $item->game_rank_count * 100 : 0;
            $item->negative_count_percent = $item->game_rank_count ? $item->negative_count / $item->game_rank_count * 100 : 0;
        }
        foreach ($data as $item) {
            $item->game_rank_count_percent = $total ? $item->game_rank_count / $total * 100 : 0;
            $item->weapon_type = $this->replaceWeaponType($item->weapon_type, 'ko');
        }
        return $data;
    }
}

