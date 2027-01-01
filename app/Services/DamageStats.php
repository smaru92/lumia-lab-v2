<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * 평균 피해량 / 분당 피해량 (플레이어에게 준 피해, API `damageToPlayer`)
 *
 * - 2027-01 부터 수집했으므로 그 전 게임은 NULL 이다. AVG 는 NULL 을 빼고 계산하므로
 *   피해량이 있는 게임만의 평균이 된다 (값이 하나도 없으면 NULL → 화면에 '-')
 * - 분당 피해량은 게임별 비율의 평균이 아니라 합계 비율 (총 피해량 / 총 생존 시간).
 *   일찍 죽은 판의 짧은 시간이 값을 튀게 만들지 않도록
 * - 요약 행을 PHP 에서 다시 합칠 때는 게임수 가중평균. 피해량이 없는 행(NULL)은 분자·분모에서 모두 뺀다
 */
class DamageStats
{
    /** 집계 쿼리에 넣을 SELECT 두 개 */
    public static function selects(string $alias = 'gr'): array
    {
        return [
            DB::raw("AVG({$alias}.damage_to_player) as avg_damage"),
            DB::raw("SUM({$alias}.damage_to_player) * 60 / NULLIF(SUM(CASE WHEN {$alias}.damage_to_player IS NOT NULL THEN {$alias}.play_time END), 0) as avg_damage_per_min"),
        ];
    }

    /** 요약 테이블에 저장할 값 (쿼리 결과 행에서) */
    public static function columns(object|array $row): array
    {
        $row = (object) $row;

        return [
            'avg_damage' => self::round($row->avg_damage ?? null, 1),
            'avg_damage_per_min' => self::round($row->avg_damage_per_min ?? null, 1),
        ];
    }

    /** 여러 요약 행을 게임수 가중평균으로 합칠 때 누적 */
    public static function add(array &$acc, object|array $row, $weight): void
    {
        $row = (object) $row;
        $weight = (float) $weight;
        foreach (['avg_damage', 'avg_damage_per_min'] as $key) {
            $value = $row->{$key} ?? null;
            if ($value === null || $weight <= 0) {
                continue;
            }
            $acc[$key]['sum'] = ($acc[$key]['sum'] ?? 0) + (float) $value * $weight;
            $acc[$key]['n'] = ($acc[$key]['n'] ?? 0) + $weight;
        }
    }

    /** 누적값 → 평균 */
    public static function result(array $acc): array
    {
        $out = [];
        foreach (['avg_damage', 'avg_damage_per_min'] as $key) {
            $out[$key] = !empty($acc[$key]['n'])
                ? round($acc[$key]['sum'] / $acc[$key]['n'], 1)
                : null;
        }

        return $out;
    }

    private static function round($value, int $digits): ?float
    {
        return $value === null ? null : round((float) $value, $digits);
    }
}
