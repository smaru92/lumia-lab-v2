<?php

namespace App\Services;

use App\Models\PatchNote;
use App\Models\VersionHistory;
use App\Traits\ErDevTrait;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 무기군 단위 패치노트 (캐릭터 미지정 + 무기군 지정)
 *
 * "권총 기본 공격력 증가"처럼 무기군 전체에 적용되는 패치는 캐릭터마다 입력하지 않고
 * target_id 를 비운 채 weapon_type 만 저장한다 (수정/삭제도 1건으로 끝나도록).
 * 메인 패치 비교·캐릭터 상세 등 읽는 쪽에서 그 무기군을 쓰는 캐릭터 각각의 패치노트로 펼친다.
 *
 * 캐릭터별 사용 무기군은 공식 데이터에 따로 없어서, 버전별 game_results_summary 에
 * 실제로 집계된 (캐릭터, 무기군) 조합을 기준으로 삼는다.
 */
class PatchNoteWeaponGroupService
{
    use ErDevTrait;

    /** 해당 버전 표본이 아직 없을 때(새 버전 직후) 이전 버전을 몇 개까지 거슬러 볼지 */
    private const FALLBACK_VERSIONS = 5;

    /**
     * 캐릭터별 사용 무기군 (영문 코드)
     *
     * @return array<int, string[]> [character_id => ['Pistol', ...]]
     */
    public function characterWeaponMap(?VersionHistory $version = null): array
    {
        $cacheKey = 'patch_note_character_weapons_' . ($version?->id ?? 'latest');

        return Cache::remember($cacheKey, 600, function () use ($version) {
            foreach ($this->candidateVersions($version) as $candidate) {
                $table = VersionedGameTableManager::getTableName('game_results_summary', $candidate->version_filters);
                if (!Schema::hasTable($table)) {
                    continue;
                }

                $rows = DB::table($table)
                    ->select('character_id', 'weapon_type')
                    ->whereNotNull('weapon_type')
                    ->where('weapon_type', '!=', 'All')
                    ->distinct()
                    ->get();

                if ($rows->isEmpty()) {
                    continue;
                }

                $map = [];
                foreach ($rows as $row) {
                    $map[(int) $row->character_id][] = $row->weapon_type;
                }

                return $map;
            }

            return [];
        });
    }

    /**
     * 캐릭터별 사용 무기군 (한글, 패치노트 저장 형식)
     *
     * @return array<int, string[]> [character_id => ['권총', ...]]
     */
    public function characterWeaponMapKo(?VersionHistory $version = null): array
    {
        return array_map(
            fn (array $weapons) => array_values(array_unique(array_map(
                fn (string $code) => $this->replaceWeaponType($code, 'ko'),
                $weapons
            ))),
            $this->characterWeaponMap($version)
        );
    }

    /**
     * 무기군 패치노트를 그 무기군 캐릭터별 패치노트로 펼친다.
     * 캐릭터 지정 패치노트는 그대로 둔다.
     * 펼친 노트는 원본 id 를 유지하고 is_weapon_group = true 가 붙는다 (저장하지 않는다).
     *
     * @param Collection<int, PatchNote> $notes
     * @return Collection<int, PatchNote>
     */
    public function expand(Collection $notes, ?VersionHistory $version = null): Collection
    {
        $groupNotes = $notes->filter(fn (PatchNote $n) => self::isWeaponGroupNote($n));
        if ($groupNotes->isEmpty()) {
            return $notes->values();
        }

        $charactersByWeapon = $this->charactersByWeapon($version);

        $expanded = $notes->reject(fn (PatchNote $n) => self::isWeaponGroupNote($n))->values();

        foreach ($groupNotes as $note) {
            $weaponTypeEn = $this->replaceWeaponType($note->weapon_type, 'en');

            foreach ($charactersByWeapon[$weaponTypeEn] ?? [] as $characterId) {
                $clone = $note->replicate();
                $clone->id = $note->id;
                $clone->target_id = $characterId;
                $clone->is_weapon_group = true;
                if ($note->relationLoaded('versionHistory')) {
                    $clone->setRelation('versionHistory', $note->versionHistory);
                }
                $expanded->push($clone);
            }
        }

        return $expanded;
    }

    /**
     * 캐릭터가 쓰는 무기군 (캐릭터 상세에서 해당 무기군 패치노트를 고를 때)
     *
     * @return string[] 한글 무기군
     */
    public function weaponTypesOf(int $characterId, ?VersionHistory $version = null): array
    {
        return $this->characterWeaponMapKo($version)[$characterId] ?? [];
    }

    /**
     * 무기군 패치노트만 고르는 조건 (캐릭터 분류 + target_id 없음 + weapon_type 있음)
     */
    public static function whereWeaponGroup($query)
    {
        return $query->where('category', '캐릭터')
            ->whereNull('target_id')
            ->whereNotNull('weapon_type')
            ->where('weapon_type', '!=', '');
    }

    public static function isWeaponGroupNote(PatchNote $note): bool
    {
        return $note->category === '캐릭터' && empty($note->target_id) && !empty($note->weapon_type);
    }

    /**
     * @return array<string, int[]> [weapon_type_en => [character_id, ...]]
     */
    private function charactersByWeapon(?VersionHistory $version): array
    {
        $result = [];
        foreach ($this->characterWeaponMap($version) as $characterId => $weapons) {
            foreach ($weapons as $weapon) {
                $result[$weapon][] = $characterId;
            }
        }

        return $result;
    }

    /**
     * 지정 버전부터 그 이전 버전 순으로 (지정이 없으면 최신부터)
     *
     * @return Collection<int, VersionHistory>
     */
    private function candidateVersions(?VersionHistory $version): Collection
    {
        $query = VersionHistory::query()->newestVersionFirst();

        if ($version && $version->start_date) {
            $query->where('start_date', '<=', $version->start_date);
        }

        return $query->limit(self::FALLBACK_VERSIONS)->get();
    }
}
