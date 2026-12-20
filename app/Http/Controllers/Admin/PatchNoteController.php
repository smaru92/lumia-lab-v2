<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\PatchNoteResource;
use App\Models\Character;
use App\Models\Equipment;
use App\Models\GameTrait;
use App\Models\PatchNote;
use App\Models\TacticalSkill;
use App\Models\VersionHistory;
use App\Services\PatchNoteWeaponGroupService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PatchNoteController extends Controller
{
    public function index(VersionHistory $versionHistory)
    {
        $patchNotes = $versionHistory->patchNotes()->orderBy('id', 'desc')->get();

        $patchNotes = $patchNotes->map(function ($note) {
            $note->target_name = $this->getTargetName($note);
            return $note;
        });

        return PatchNoteResource::collection($patchNotes);
    }

    public function store(Request $request, VersionHistory $versionHistory)
    {
        $validated = $this->validatePatchNote($request);

        $validated['version_history_id'] = $versionHistory->id;

        $patchNote = PatchNote::create($validated);
        $patchNote->target_name = $this->getTargetName($patchNote);

        return new PatchNoteResource($patchNote);
    }

    public function update(Request $request, PatchNote $patchNote)
    {
        $validated = $this->validatePatchNote($request);

        $patchNote->update($validated);
        $patchNote->target_name = $this->getTargetName($patchNote);

        return new PatchNoteResource($patchNote);
    }

    public function destroy(PatchNote $patchNote)
    {
        $patchNote->delete();

        return response()->json(['message' => 'Deleted successfully']);
    }

    /**
     * 캐릭터별 사용 무기군 (패치노트 입력 화면에서 무기 선택지를 줄이는 용도)
     * 이 버전 표본이 아직 없으면 이전 버전 구성을 쓴다.
     */
    public function characterWeapons(VersionHistory $versionHistory, PatchNoteWeaponGroupService $service)
    {
        return response()->json(['data' => (object) $service->characterWeaponMapKo($versionHistory)]);
    }

    private function validatePatchNote(Request $request): array
    {
        $validated = $request->validate([
            'category' => 'required|string|in:캐릭터,특성,아이템,시스템,전술스킬,기타',
            'patch_type' => 'required|string|in:버프,너프,조정,리워크,신규,삭제',
            'target_id' => 'nullable|integer',
            'weapon_type' => 'nullable|string',
            'skill_type' => 'nullable|string',
            'content' => 'required|string',
        ]);

        // 캐릭터 분류는 캐릭터나 무기군 중 하나는 있어야 한다.
        // 캐릭터 없이 무기군만 있으면 그 무기군 캐릭터 전체에 적용되는 패치노트다.
        if ($validated['category'] === '캐릭터'
            && empty($validated['target_id']) && empty($validated['weapon_type'])) {
            throw ValidationException::withMessages([
                'target_id' => '캐릭터 또는 무기군을 선택해주세요.',
            ]);
        }

        return $validated;
    }

    private function getTargetName(PatchNote $note): ?string
    {
        if (PatchNoteWeaponGroupService::isWeaponGroupNote($note)) {
            return "{$note->weapon_type} 무기군 전체";
        }

        if (!$note->target_id) {
            return null;
        }

        return match ($note->category) {
            '캐릭터' => Character::find($note->target_id)?->name,
            '아이템' => Equipment::find($note->target_id)?->name,
            '특성' => GameTrait::find($note->target_id)?->name,
            '전술스킬' => TacticalSkill::find($note->target_id)?->name,
            default => null,
        };
    }
}
