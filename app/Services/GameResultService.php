<?php

namespace App\Services;

use App\Models\GameResult;
use App\Models\GameResultEquipmentOrder;
use App\Models\GameResultFirstEquipmentOrder;
use App\Models\GameResultSkillOrder;
use App\Models\GameResultTraitOrder;
use App\Models\VersionHistory;
use App\Services\VersionedGameTableManager;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Promise;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\LazyCollection;

class GameResultService
{
    /**
     * 장인 보정: 픽률이 기준보다 낮으면 플러스 성능을 (픽률/기준)^2 배로 줄인다
     * 저픽률 조합은 실력자가 골라 평균획득이 부풀려진다 (같은 플레이어의 다른 캐릭터 성적으로 재면 픽률 10배당 약 2.8점).
     * 빼는 방식(10배당 1점)으로는 자히르/피오라처럼 평균획득이 아주 높은 저픽 조합이 그대로 상위에 남았다
     */
    private const META_SELECTION_DAMP_POWER = 2;
    /** 판당 RP 차이 1점 = 메타점수 1.5 (티어 경계 5/3/1/-1/-3/-5 에 분포를 맞춘 배율) */
    private const META_PERFORMANCE_SCALE = 1.5;
    /** 픽률이 기준보다 10배 높을 때 더하는 메타점수 (예전 식 수준. 체감 티어리스트와 더 잘 맞았다) */
    private const META_PICK_RATE_SCALE = 5.9;
    private const META_PICK_RATE_CAP = 5.0;
    /** 캐릭터 간 실제 평균획득 편차 (13.3/13.4 메테오라이트+ 약 2점). 장비 점수를 이 편차 기준으로 맞춘다 */
    private const META_REFERENCE_GAIN_SPREAD = 2.0;
    /** OP/RIP 이상치 판정 울타리 (Tukey 1.5×IQR) */
    private const META_OUTLIER_IQR = 1.5;

    private int $fetchGameUnitNumber;
    private int $searchGameNumber;

    protected RankRangeService $rankRangeService;

    public function __construct()
    {
        $this->fetchGameUnitNumber = config('erDev.fetchGameUnitNumber');
        $this->searchGameNumber = config('erDev.searchGameNumber');
        $this->rankRangeService = new RankRangeService();
    }

    /**
     * weapon_type을 결정하는 SQL CASE 문을 생성합니다.
     * @return string
     */
    public function getWeaponTypeCaseStatement(string $grAlias = 'gr', string $eAlias = 'e'): string
    {
        $weaponTypeMapping = config('erDev.characterWeaponTypeMapping', []);

        $caseParts = ["CASE"];
        $caseParts[] = "WHEN {$grAlias}.character_id = 27 THEN 'All'";

        // 각 캐릭터별 무기 분류 로직 추가
        foreach ($weaponTypeMapping as $characterId => $weaponTypes) {
            $caseParts[] = "WHEN {$grAlias}.character_id = {$characterId} THEN";
            $caseParts[] = "CASE";

            foreach ($weaponTypes as $weaponTypeName => $weaponIds) {
                $weaponIdsStr = implode(', ', $weaponIds);
                $caseParts[] = "WHEN {$grAlias}.weapon_id IN ({$weaponIdsStr}) THEN '{$weaponTypeName}'";
            }

            $caseParts[] = "ELSE {$eAlias}.item_type2";
            $caseParts[] = "END";
        }

        $caseParts[] = "ELSE {$eAlias}.item_type2";
        $caseParts[] = "END";

        return implode("\n                    ", $caseParts);
    }

    /**
     * 병렬로 여러 게임 결과를 요청 (배치 크기 10개)
     * @param array $gameIds
     * @return array
     */
    private function requestGameResultsParallel(array $gameIds): array
    {
        $client = new Client();
        $promises = [];

        foreach ($gameIds as $gameId) {
            $promises[$gameId] = $client->getAsync(
                "https://open-api.bser.io/v1/games/" . $gameId,
                [
                    'headers' => [
                        'Content-Type' => 'application/json',
                        'x-api-key' => config('erDev.apiKey'),
                    ],
                    'timeout' => 5,
                    'connect_timeout' => 3,
                ]
            );
        }

        $results = [];
        $responses = Promise\Utils::settle($promises)->wait();

        foreach ($responses as $gameId => $response) {
            if ($response['state'] === 'fulfilled') {
                try {
                    $results[$gameId] = json_decode($response['value']->getBody()->getContents(), true, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException $e) {
                    $results[$gameId] = ['code' => 500, 'message' => 'JSON decode error'];
                }
            } else {
                // 실패한 경우 (404 등)
                $results[$gameId] = ['code' => 404, 'message' => 'Not found'];
            }
        }

        return $results;
    }

    /**
     * @throws GuzzleException
     * @throws \JsonException
     */
    /** 버전별 핫픽스 조회 캐시 (수집 루프에서 게임마다 쿼리하지 않도록) */
    private array $versionHotfixCache = [];

    /**
     * 게임 시작 시각 기준으로 해당 버전의 핫픽스를 판정한다.
     *
     * 공식 API 에는 핫픽스 정보가 없어서, 수기로 등록한 version_histories 의
     * start_date 와 게임 시작 시각을 대조하는 방법밖에 없다.
     * 같은 season.major.minor 안에서 start_date 가 게임 시작 시각보다 앞선 것 중
     * 가장 최근 항목의 핫픽스를 사용한다.
     *
     * @return string|null 핫픽스 알파벳, 없으면 null
     */
    private function resolveVersionHotfix($season, $major, $minor, $startDtm): ?string
    {
        if ($season === null || $major === null || $minor === null || !$startDtm) {
            return null;
        }

        $cacheKey = "{$season}.{$major}.{$minor}";

        if (!array_key_exists($cacheKey, $this->versionHotfixCache)) {
            $this->versionHotfixCache[$cacheKey] = VersionHistory::query()
                ->where('version_season', $season)
                ->where('version_major', $major)
                ->where('version_minor', $minor)
                ->orderBy('start_date')
                ->get(['start_date', 'version_hotfix']);
        }

        $startAt = Carbon::parse($startDtm);
        $hotfix = null;

        foreach ($this->versionHotfixCache[$cacheKey] as $version) {
            if (Carbon::parse($version->start_date)->lte($startAt)) {
                $hotfix = $version->version_hotfix;
            }
        }

        return $hotfix ?: null;
    }

    /**
     * 수집한 게임의 버전 행을 찾아 end_date 를 늘리고, 없으면 새로 만든다.
     *
     * 예전에는 "created_at 기준 최신 행"과 major/minor 만 비교해서, 구버전 행을 나중에
     * 등록하면 그 행이 최신으로 잡혀 현재 버전 행이 또 생겼다(중복).
     * 게임 자신의 버전(시즌 포함, 핫픽스는 시작 시각으로 판정한 값)으로 직접 찾는다.
     */
    private function touchVersionHistory(array $filters, $startDtm): void
    {
        if ($filters['version_major'] === null || $filters['version_minor'] === null) {
            return;
        }

        $gameStartAt = Carbon::parse($startDtm)->format('Y-m-d H:i:s');

        $version = VersionHistory::query()
            ->where('version_season', $filters['version_season'])
            ->where('version_major', $filters['version_major'])
            ->where('version_minor', $filters['version_minor'])
            ->when(
                $filters['version_hotfix'],
                fn ($q) => $q->where('version_hotfix', $filters['version_hotfix']),
                fn ($q) => $q->whereNull('version_hotfix')
            )
            ->first();

        if (!$version) {
            VersionHistory::create([
                'version_season' => $filters['version_season'],
                'version_major' => $filters['version_major'],
                'version_minor' => $filters['version_minor'],
                'start_date' => $gameStartAt,
                'end_date' => $gameStartAt,
            ]);
            // 새 행이 생겼으니 핫픽스 판정 캐시도 다시 읽게 한다
            unset($this->versionHotfixCache["{$filters['version_season']}.{$filters['version_major']}.{$filters['version_minor']}"]);
            return;
        }

        // 게임이 시간 순서대로 들어온다는 보장이 없으니 늘어날 때만 갱신한다
        if (!$version->end_date || $version->end_date->lt(Carbon::parse($gameStartAt))) {
            VersionHistory::where('id', $version->id)->update(['end_date' => $gameStartAt]);
        }
    }

    public function storeGameResult($gameId)
    {
        $resultGameId = $gameId;
        $firstSavedGameId = null; // 첫 번째 저장된 게임 ID
        $batchSize = 10; // 배치 크기 (e2-medium 스펙 고려)
        $batchNumber = 0; // 배치 번호

        Log::channel('fetchGameResultData')->info('=== Batch Processing Start ===');

        for ($i = 1; $i <= $this->fetchGameUnitNumber; $i += $batchSize) {
            $batchNumber++;
            $batchStartTime = microtime(true);

            // 배치로 처리할 게임 ID 배열 생성
            $gameIdsToFetch = [];
            $batchCount = min($batchSize, $this->fetchGameUnitNumber - $i + 1);

            for ($j = 0; $j < $batchCount; $j++) {
                $gameIdsToFetch[] = $gameId + $i + $j;
            }

            $batchStartId = $gameIdsToFetch[0];
            $batchEndId = $gameIdsToFetch[count($gameIdsToFetch) - 1];

            Log::channel('fetchGameResultData')->info("Batch #{$batchNumber} Start - Game IDs: {$batchStartId} ~ {$batchEndId}");

            // 병렬로 API 요청
            $batchResults = $this->requestGameResultsParallel($gameIdsToFetch);

            // 먼저 배치 내 미완료 게임이 있는지 찾기
            $stopAtGameId = null;
            foreach ($gameIdsToFetch as $checkGameId) {
                $checkData = $batchResults[$checkGameId] ?? ['code' => 404];

                if ($checkData['code'] === 200 &&
                    isset($checkData['userGames']) &&
                    in_array($checkData['userGames'][0]['matchingMode'], [3, 8]) &&
                    $checkData['userGames'][0]['matchingTeamMode'] === 3) {

                    // gameRank = 1 (1등)이 있는지 또는 gameRank = 2인 플레이어가 6명 이상인지 확인
                    $hasWinner = false;
                    $rank2Count = 0;

                    foreach ($checkData['userGames'] as $player) {
                        if (isset($player['gameRank'])) {
                            if ($player['gameRank'] == 1) {
                                $hasWinner = true;
                                break;
                            } elseif ($player['gameRank'] == 2) {
                                $rank2Count++;
                            }
                        }
                    }

                    // 1등이 있거나 2등이 6명 이상이면 완료된 게임으로 간주
                    if (!$hasWinner && $rank2Count < 6) {
                        Log::channel('fetchGameResultData')->info($checkGameId . ' game not finished (no rank 1 and rank 2 count: ' . $rank2Count . ') - will stop after saving previous games');
                        $stopAtGameId = $checkGameId;
                        break; // 더 이상 체크하지 않음
                    }
                }
            }

            // 배치의 첫 번째 게임이 404인 경우, 다음 게임들을 탐색
            $firstBatchGameId = $gameIdsToFetch[0];
            if (($batchResults[$firstBatchGameId]['code'] ?? 404) == 404 && $batchNumber == 1) {
                // 첫 번째 배치의 첫 게임이 404면 추가 탐색
                $hasGameId = false;
                $searchFirstGameId = $firstBatchGameId;
                $tempGameId = $firstBatchGameId;

                for($k = 1; $k <= $this->searchGameNumber; $k++) {
                    $tempGameId++;
                    $tempData = $this->requestGameResult($tempGameId);
                    if ($tempData['code'] == 200) {
                        $hasGameId = true;
                        // 찾은 게임 ID로 배치를 다시 구성
                        $gameIdsToFetch = [];
                        for ($j = 0; $j < $batchCount; $j++) {
                            $gameIdsToFetch[] = $tempGameId + $j;
                        }
                        // 새로운 배치로 병렬 요청
                        $batchResults = $this->requestGameResultsParallel($gameIdsToFetch);
                        break;
                    }
                }

                if (!$hasGameId) {
                    Log::channel('fetchGameResultData')->info($searchFirstGameId . ' game ID not found');
                    return $searchFirstGameId - 1;
                }
            }

            // 각 결과를 순차적으로 처리 (미완료 게임 이전까지만)
            foreach ($gameIdsToFetch as $currentGameId) {
                // 미완료 게임에 도달하면 해당 게임 이후 데이터 삭제 후 중단
                if ($stopAtGameId !== null && $currentGameId >= $stopAtGameId) {
                    Log::channel('fetchGameResultData')->info("Deleting game data from game_id >= {$stopAtGameId}");

                    // 미완료 게임 이후 데이터 삭제
                    $this->deleteGameResultsFrom($stopAtGameId);

                    $batchEndTime = microtime(true);
                    $batchDuration = round(($batchEndTime - $batchStartTime) * 1000, 2);
                    Log::channel('fetchGameResultData')->info("Batch #{$batchNumber} Stopped - Duration: {$batchDuration}ms");
                    Log::channel('fetchGameResultData')->info('=== Batch Processing Stopped ===');

                    // 마지막 저장된 게임 ID 로그
                    if ($firstSavedGameId !== null) {
                        Log::channel('fetchGameResultData')->info('E: fetch game id : ' . ($stopAtGameId - 1));
                    }

                    return $stopAtGameId - 1;
                }

                $resultGameId = $currentGameId;
                $data = $batchResults[$currentGameId] ?? ['code' => 404];

                // 게임데이터를 못찾으면 다음 게임 탐색 (첫 배치가 아닌 경우)
                if ($data['code'] == 404) {
                    $hasGameId = false;
                    $searchFirstGameId = $resultGameId;
                    $tempGameId = $resultGameId;

                    for($k = 1; $k <= $this->searchGameNumber; $k++) {
                        $tempGameId++;
                        $tempData = $this->requestGameResult($tempGameId);
                        if ($tempData['code'] == 200) {
                            $hasGameId = true;
                            $data = $tempData;
                            $resultGameId = $tempGameId;
                            break;
                        }
                    }

                    if (!$hasGameId) {
                        Log::channel('fetchGameResultData')->info($searchFirstGameId . ' game ID not found');
                        return $searchFirstGameId - 1;
                    }
                }

                if ($data['code'] === 200 && in_array($data['userGames'][0]['matchingMode'], [3, 8]) && $data['userGames'][0]['matchingTeamMode'] === 3) {
                    // 여기까지 왔다면 배치 체크에서 이미 완료된 게임임이 확인됨

                    // 첫 번째 저장 시에만 로그 기록
                    if ($firstSavedGameId === null) {
                        $firstSavedGameId = $resultGameId;
                        Log::channel('fetchGameResultData')->info('S: fetch game id : ' . $resultGameId);
                    }

                    // 첫 번째 플레이어 데이터로 버전 정보 확인 (모든 플레이어가 같은 버전)
                    $firstPlayer = $data['userGames'][0];

                    $versionedGameTableManager = new VersionedGameTableManager();
                    // ER API 는 핫픽스를 내려주지 않으므로, 게임 시작 시각을 version_histories 의
                    // 기간과 대조해서 판정한다. 핫픽스가 붙으면 별도 테이블로 통계가 분리된다.
                    $filters = [
                        'version_season' => $firstPlayer['versionSeason'] ?? null,
                        'version_major' => $firstPlayer['versionMajor'] ?? null,
                        'version_minor' => $firstPlayer['versionMinor'] ?? null,
                        'version_hotfix' => $this->resolveVersionHotfix(
                            $firstPlayer['versionSeason'] ?? null,
                            $firstPlayer['versionMajor'] ?? null,
                            $firstPlayer['versionMinor'] ?? null,
                            $firstPlayer['startDtm'] ?? null
                        ),
                    ];

                    // 버전 히스토리 데이터 저장
                    $this->touchVersionHistory($filters, $firstPlayer['startDtm']);
                    $gameResultTableName = VersionedGameTableManager::getTableName('game_results', $filters);
                    $gameResultSkillBuildTableName = VersionedGameTableManager::getTableName('game_result_skill_builds', $filters);
                    $gameResultEquipmentOrderTableName = VersionedGameTableManager::getTableName('game_result_equipment_orders', $filters);
                    $gameResultFirstEquipmentOrderTableName = VersionedGameTableManager::getTableName('game_result_first_equipment_orders', $filters);
                    $gameResultTraitOrderTableName = VersionedGameTableManager::getTableName('game_result_trait_orders', $filters);

                    try {
                        // 테이블 존재 확인
                        $versionedGameTableManager->ensureGameResultTableExists($gameResultTableName);
                        $hasDamageColumns = $versionedGameTableManager->ensureGameResultDamageColumns($gameResultTableName);
                        $versionedGameTableManager->ensureGameResultSkillBuildTableExists($gameResultSkillBuildTableName);
                        $versionedGameTableManager->ensureGameResultEquipmentOrderTableExists($gameResultEquipmentOrderTableName);
                        $versionedGameTableManager->ensureGameResultFirstEquipmentOrderTableExists($gameResultFirstEquipmentOrderTableName);
                        $versionedGameTableManager->ensureGameResultTraitOrderTableExists($gameResultTraitOrderTableName);

                        // 중복 체크: 이미 존재하는 game_id인지 확인
                        $existingGameData = DB::table($gameResultTableName)
                            ->where('game_id', $resultGameId)
                            ->exists();

                        if ($existingGameData) {
                            Log::channel('fetchGameResultData')->info('Duplicate game_id: ' . $resultGameId . ' - skipping');
                            continue; // 이미 존재하면 건너뛰기
                        }

                        // Bulk Insert를 위한 데이터 배열 준비
                        $gameResults = [];
                        $skillBuilds = [];
                        $equipmentOrders = [];
                        $firstEquipmentOrders = [];
                        $traitOrders = [];

                        // 트랜잭션 시작
                        DB::beginTransaction();

                        foreach ($data['userGames'] as $item) {
                            // mmr_before가 null이면 0으로 처리, mmr_after도 계산
                            $mmrBefore = $item['mmrBefore'] ?? 0;
                            $mmrAfter = $item['mmrAfter'] ?? ($mmrBefore + ($item['mmrGainInGame'] ?? 0));

                            $gameResults[] = [
                                'game_id' => $resultGameId ?? null,
                                'nickname' => $item['nickname'] ?? null,
                                'mmr_before' => $mmrBefore,
                                'mmr_after' => $mmrAfter,
                                'mmr_gain' => $item['mmrGainInGame'] ?? null, // 입장료 제외 획득점수
                                 // 'mmr_gain' => $item['mmrGain'] ?? null, // 입장료 포함 획득점수
                                'mmr_cost' => $item['mmrLossEntryCost'] ?? null,
                                'game_rank' => $item['gameRank'] ?? null,
                                'character_id' => $item['characterNum'] ?? null,
                                'weapon_id' => $item['equipFirstItemForLog'][0][0] ?? null,
                                'tactical_skill_id' => $item['tacticalSkillGroup'] ?? null,
                                'tactical_skill_level' => $item['tacticalSkillLevel'] ?? 0,
                                'player_kill_score' => $item['playerKill'] ?? null,
                                'player_death_score' => $item['playerDeaths'] ?? null,
                                'player_assist_score' => $item['playerAssistant'] ?? null,
                                'team_kill_score' => $item['teamKill'] ?? null,
                                'damage_to_player' => $item['damageToPlayer'] ?? null, // 플레이어에게 준 총 피해량
                                'play_time' => $item['playTime'] ?? null, // 이 플레이어가 게임을 마칠 때까지의 시간(초)
                                'start_at' => Carbon::parse($item['startDtm'])->format('Y-m-d H:i:s'),
                                'version_season' => $item['versionSeason'] ?? null,
                                'version_major' => $item['versionMajor'] ?? null,
                                'version_minor' => $item['versionMinor'] ?? null,
                                // 유니온 전용 컬럼
                                'matching_mode' => $item['matchingMode'] ?? null,
                                'union_rank' => $item['squadRumbleRank'] ?? null,
                                'created_at' => now(),
                            ];
                        }
                        if (!$hasDamageColumns) {
                            // 컬럼을 아직 못 붙였으면 (잠금 대기 실패) 피해량 없이 저장한다
                            foreach ($gameResults as &$row) {
                                unset($row['damage_to_player'], $row['play_time']);
                            }
                            unset($row);
                        }

                        // GameResult Bulk Insert
                        DB::table($gameResultTableName)->insert($gameResults);

                        // 방금 삽입한 게임 결과들의 ID를 가져오기 (game_id와 nickname 조합으로 조회)
                        $insertedGameResults = DB::table($gameResultTableName)
                            ->where('game_id', $resultGameId)
                            ->get()
                            ->keyBy('nickname');

                        // 각 플레이어의 상세 데이터 수집
                        foreach ($data['userGames'] as $item) {
                            $gameResultId = $insertedGameResults[$item['nickname']]->id ?? null;

                            if (!$gameResultId) {
                                continue;
                            }

                            // 스킬 찍은순서 기록 (게임 1건 = 1행). 3000000이상 값은 무기스킬
                            $skillIds = array_values(array_filter(
                                $item['skillOrderInfo'] ?? [],
                                fn ($skillId) => $skillId !== null && $skillId < 3000000
                            ));
                            if (!empty($skillIds)) {
                                $skillBuilds[] = ['game_result_id' => $gameResultId]
                                    + GameResultSkillOrderSummaryService::makeSkillBuild($skillIds);
                            }

                            // 최종 아이템
                            foreach ($item['equipment'] as $key => $equipmentId) {
                                $equipmentOrders[] = [
                                    'game_result_id' => $gameResultId,
                                    'equipment_id' => $equipmentId ?? null,
                                    'equipment_grade' => $item['equipmentGrade'][$key] ?? null,
                                    'order_quipment' => 0,
                                    'created_at' => now(),
                                ];
                            }

                            // 최초장비 아이템
                            foreach ($item['equipFirstItemForLog'] as $equipFirstItem) {
                                foreach ($equipFirstItem as $equipmentId) {
                                    $firstEquipmentOrders[] = [
                                        'game_result_id' => $gameResultId,
                                        'equipment_id' => $equipmentId ?? null,
                                        'created_at' => now(),
                                    ];
                                }
                            }

                            // 선택한 특성
                            // 특성의 그룹은 패치마다 바뀌므로 수집 시점의 슬롯을 그대로 남긴다.
                            $traitOrders[] = [
                                'game_result_id' => $gameResultId,
                                'trait_id' => $item['traitFirstCore'] ?? null,
                                'is_main' => true,
                                'trait_slot' => 'main',
                                'created_at' => now(),
                            ];
                            foreach ($item['traitFirstSub'] as $traitId) {
                                $traitOrders[] = [
                                    'game_result_id' => $gameResultId,
                                    'trait_id' => $traitId ?? null,
                                    'is_main' => false,
                                    'trait_slot' => 'sub1',
                                    'created_at' => now(),
                                ];
                            }
                            foreach ($item['traitSecondSub'] as $traitId) {
                                $traitOrders[] = [
                                    'game_result_id' => $gameResultId,
                                    'trait_id' => $traitId ?? null,
                                    'is_main' => false,
                                    'trait_slot' => 'sub2',
                                    'created_at' => now(),
                                ];
                            }
                        }

                        // 모든 관련 데이터를 Bulk Insert
                        if (!empty($skillBuilds)) {
                            DB::table($gameResultSkillBuildTableName)->insert($skillBuilds);
                        }
                        if (!empty($equipmentOrders)) {
                            DB::table($gameResultEquipmentOrderTableName)->insert($equipmentOrders);
                        }
                        if (!empty($firstEquipmentOrders)) {
                            DB::table($gameResultFirstEquipmentOrderTableName)->insert($firstEquipmentOrders);
                        }
                        if (!empty($traitOrders)) {
                            DB::table($gameResultTraitOrderTableName)->insert($traitOrders);
                        }

                        // 트랜잭션 커밋
                        DB::commit();

                    } catch (QueryException $e) {
                        // 트랜잭션 롤백
                        DB::rollBack();
                        // 중복 & 에러 데이터 발생으로 조기종료
                        Log::channel('fetchGameResultData')->info('Error Message : ' . $e->getMessage());
                        Log::channel('fetchGameResultData')->info('E: Error game id : ' . $resultGameId);

                        $batchEndTime = microtime(true);
                        $batchDuration = round(($batchEndTime - $batchStartTime) * 1000, 2);
                        Log::channel('fetchGameResultData')->info("Batch #{$batchNumber} Failed - Duration: {$batchDuration}ms");

                        return $resultGameId;
                    }
                }
            }

            // 배치 처리 완료 로그
            $batchEndTime = microtime(true);
            $batchDuration = round(($batchEndTime - $batchStartTime) * 1000, 2);
            Log::channel('fetchGameResultData')->info("Batch #{$batchNumber} End - Duration: {$batchDuration}ms");
        }

        Log::channel('fetchGameResultData')->info('=== Batch Processing Complete ===');

        // 마지막 저장된 게임 ID 로그 기록
        if ($firstSavedGameId !== null) {
            Log::channel('fetchGameResultData')->info('E: fetch game id : ' . $resultGameId);
        }

        // 마지막으로 완료 처리된 게임id 리턴
        return $resultGameId;
    }

    public function store()
    {

    }

    /**
     * @throws GuzzleException
     * @throws \JsonException
     */
    public function requestGameResult($resultGameId)
    {
        try {
            $client = new Client();
            $response = $client->get(
                "https://open-api.bser.io/v1/games/" . $resultGameId,
                [
                    'headers' => [
                        'Content-Type' => 'application/json',
                        'x-api-key' => config('erDev.apiKey'),
                    ]
                ]
            );
            return json_decode($response->getBody()->getContents(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\GuzzleHttp\Exception\RequestException $e) {
            // API 키가 포함된 헤더 정보를 제거하고 로깅
            $safeMessage = preg_replace('/x-api-key["\s:]+[^"]+"/i', 'x-api-key: [REDACTED]', $e->getMessage());
            Log::channel('fetchGameResultData')->error('API request failed for game ID: ' . $resultGameId);
            Log::channel('fetchGameResultData')->error('Error: ' . $safeMessage);
            throw new \Exception('Failed to fetch game result for ID: ' . $resultGameId);
        }
    }


    public function getGameResultByGameRank(array $filters): LazyCollection
    {
        DB::disableQueryLog(); // 쿼리 로그 비활성화로 메모리 절약

        $gameResultTableName = VersionedGameTableManager::getTableName('game_results', $filters);
        $weaponTypeCaseStmt = $this->getWeaponTypeCaseStatement();

        $result = DB::table($gameResultTableName . ' as gr')
            ->leftJoin('equipments as e', 'gr.weapon_id', '=', 'e.id')
            ->leftJoin('characters as c', 'gr.character_id', '=', 'c.id')
            ->select(
                DB::raw('MAX(c.name) as name'), // ✅ `GROUP BY` 없이 가져오기
                DB::raw("{$weaponTypeCaseStmt} AS weapon_type"),
                'gr.character_id',
                'gr.game_rank',
                DB::raw('COUNT(*) as game_rank_count'),
                DB::raw('AVG(gr.mmr_gain) as avg_mmr_gain'),
                DB::raw('AVG(gr.team_kill_score) as avg_team_kill_score'),
                DB::raw('SUM(CASE WHEN (gr.mmr_gain + gr.mmr_cost) > 0 THEN 1 ELSE 0 END) as positive_count'),
                DB::raw('SUM(CASE WHEN (gr.mmr_gain + gr.mmr_cost) < 0 THEN 1 ELSE 0 END) as negative_count'),
                DB::raw('IFNULL(AVG(CASE WHEN gr.mmr_gain + gr.mmr_cost > 0 THEN gr.mmr_gain + gr.mmr_cost END), 0) as positive_avg_mmr_gain'),
                DB::raw('IFNULL(AVG(CASE WHEN gr.mmr_gain + gr.mmr_cost < 0 THEN gr.mmr_gain + gr.mmr_cost END), 0) as negative_avg_mmr_gain'),
                ...DamageStats::selects('gr'),
            )
            ->where('gr.matching_mode', 3) // 랭크모드만
            ->groupBy('gr.character_id',
                DB::raw($weaponTypeCaseStmt),
                'gr.game_rank');

        if (isset($filters['version_major'])) {
            $result = $result->where('gr.version_major', $filters['version_major']);
        }
        if (isset($filters['version_minor'])) {
            $result = $result->where('gr.version_minor', $filters['version_minor']);
        }
        if (isset($filters['min_tier'])) {
            $result = $result->where('gr.mmr_before', '>=', $filters['min_score']);
        }
        return $result->cursor(); // Use cursor() instead of get()
    }

    /**
     * 캐릭터별, 장비아이템별 정렬
     * @param array $filters
     * @return LazyCollection
     */
    public function getGameResultByEquipment(array $filters): LazyCollection
    {
        DB::disableQueryLog(); // 쿼리 로그 비활성화로 메모리 절약

        $gameResultTableName = VersionedGameTableManager::getTableName('game_results', $filters);
        $gameResultEquipmentOrderTableName = VersionedGameTableManager::getTableName('game_result_equipment_orders', $filters);
        $weaponTypeCaseStmt = $this->getWeaponTypeCaseStatement();

        $result = DB::table($gameResultEquipmentOrderTableName . ' as gre')
            ->join($gameResultTableName . ' as gr', 'gr.id', '=', 'gre.game_result_id')
            ->join('equipments as e', 'gr.weapon_id', '=', 'e.id')
            ->select(
                'gre.equipment_id',
                'gr.character_id',
                'gr.game_rank',
                DB::raw("{$weaponTypeCaseStmt} AS weapon_type"),
                DB::raw('COUNT(*) as game_rank_count'),
                DB::raw('AVG(gr.mmr_gain) as avg_mmr_gain'),
                DB::raw('AVG(gr.team_kill_score) as avg_team_kill_score'),
                DB::raw('SUM(CASE WHEN (gr.mmr_gain + gr.mmr_cost) > 0 THEN 1 ELSE 0 END) as positive_count'),
                DB::raw('SUM(CASE WHEN (gr.mmr_gain + gr.mmr_cost) < 0 THEN 1 ELSE 0 END) as negative_count'),
                DB::raw('IFNULL(AVG(CASE WHEN gr.mmr_gain + gr.mmr_cost > 0 THEN gr.mmr_gain + gr.mmr_cost END), 0) as positive_avg_mmr_gain'),
                DB::raw('IFNULL(AVG(CASE WHEN gr.mmr_gain + gr.mmr_cost < 0 THEN gr.mmr_gain + gr.mmr_cost END), 0) as negative_avg_mmr_gain'),
                ...DamageStats::selects('gr'),
            )
            ->where('gr.matching_mode', 3) // 랭크모드만
            ->groupBy(
                'gr.character_id',
                DB::raw($weaponTypeCaseStmt),
                'gre.equipment_id',
                'gr.game_rank'
            );


        if (isset($filters['version_major'])) {
            $result = $result->where('gr.version_major', $filters['version_major']);
        }
        if (isset($filters['version_minor'])) {
            $result = $result->where('gr.version_minor', $filters['version_minor']);
        }
        if (isset($filters['min_tier'])) {
            $result = $result->where('gr.mmr_before', '>=', $filters['min_score']);
        }

        return $result->cursor(); // Use cursor() instead of get()
    }

    /**
     * 캐릭터별, 장비아이템별 정렬
     * @param array $filters
     * @return LazyCollection
     */
    public function getGameResultByTrait(array $filters): LazyCollection
    {
        DB::disableQueryLog(); // 쿼리 로그 비활성화로 메모리 절약

        $gameResultTableName = VersionedGameTableManager::getTableName('game_results', $filters);
        $gameResultTraitOrderTableName = VersionedGameTableManager::getTableName('game_result_trait_orders', $filters);
        $weaponTypeCaseStmt = $this->getWeaponTypeCaseStatement();

        $result = DB::table($gameResultTraitOrderTableName . ' as grt')
            ->join($gameResultTableName . ' as gr', 'gr.id', '=', 'grt.game_result_id')
            ->join('equipments as e', 'gr.weapon_id', '=', 'e.id')
            ->select(
                'grt.trait_id',
                'grt.is_main',
                'gr.character_id',
                'gr.game_rank',
                DB::raw("{$weaponTypeCaseStmt} AS weapon_type"),
                DB::raw('COUNT(*) as game_rank_count'),
                DB::raw('AVG(gr.mmr_gain) as avg_mmr_gain'),
                DB::raw('AVG(gr.team_kill_score) as avg_team_kill_score'),
                DB::raw('SUM(CASE WHEN (gr.mmr_gain + gr.mmr_cost) > 0 THEN 1 ELSE 0 END) as positive_count'),
                DB::raw('SUM(CASE WHEN (gr.mmr_gain + gr.mmr_cost) < 0 THEN 1 ELSE 0 END) as negative_count'),
                DB::raw('IFNULL(AVG(CASE WHEN gr.mmr_gain + gr.mmr_cost > 0 THEN gr.mmr_gain + gr.mmr_cost END), 0) as positive_avg_mmr_gain'),
                DB::raw('IFNULL(AVG(CASE WHEN gr.mmr_gain + gr.mmr_cost < 0 THEN gr.mmr_gain + gr.mmr_cost END), 0) as negative_avg_mmr_gain'),
                ...DamageStats::selects('gr'),
            )
            ->where('gr.matching_mode', 3) // 랭크모드만
            ->groupBy(
                'gr.character_id',
                DB::raw($weaponTypeCaseStmt),
                'grt.trait_id',
                'grt.is_main',
                'gr.game_rank'
            );


        if (isset($filters['version_major'])) {
            $result = $result->where('gr.version_major', $filters['version_major']);
        }
        if (isset($filters['version_minor'])) {
            $result = $result->where('gr.version_minor', $filters['version_minor']);
        }
        if (isset($filters['min_tier'])) {
            $result = $result->where('gr.mmr_before', '>=', $filters['min_score']);
        }

        return $result->cursor(); // Use cursor() instead of get()
    }



    /**
     * 캐릭터별, 전술스킬 별 정렬
     * @param array $filters
     * @return LazyCollection
     */
    public function getGameResultByTacticalSkill(array $filters): LazyCollection
    {
        DB::disableQueryLog(); // 쿼리 로그 비활성화로 메모리 절약

        $gameResultTableName = VersionedGameTableManager::getTableName('game_results', $filters);
        $weaponTypeCaseStmt = $this->getWeaponTypeCaseStatement();

        $result = DB::table($gameResultTableName . ' as gr')
            ->join('equipments as e', 'gr.weapon_id', '=', 'e.id')
            ->select(
                'gr.tactical_skill_id',
                'gr.tactical_skill_level',
                'gr.character_id',
                'gr.game_rank',
                DB::raw("{$weaponTypeCaseStmt} AS weapon_type"),
                DB::raw('COUNT(*) as game_rank_count'),
                DB::raw('AVG(gr.mmr_gain) as avg_mmr_gain'),
                DB::raw('AVG(gr.team_kill_score) as avg_team_kill_score'),
                DB::raw('SUM(CASE WHEN (gr.mmr_gain + gr.mmr_cost) > 0 THEN 1 ELSE 0 END) as positive_count'),
                DB::raw('SUM(CASE WHEN (gr.mmr_gain + gr.mmr_cost) < 0 THEN 1 ELSE 0 END) as negative_count'),
                DB::raw('IFNULL(AVG(CASE WHEN gr.mmr_gain + gr.mmr_cost > 0 THEN gr.mmr_gain + gr.mmr_cost END), 0) as positive_avg_mmr_gain'),
                DB::raw('IFNULL(AVG(CASE WHEN gr.mmr_gain + gr.mmr_cost < 0 THEN gr.mmr_gain + gr.mmr_cost END), 0) as negative_avg_mmr_gain'),
                ...DamageStats::selects('gr'),
            )
            ->where('gr.matching_mode', 3) // 랭크모드만
            ->groupBy(
                'gr.character_id',
                DB::raw($weaponTypeCaseStmt),
                'gr.tactical_skill_id',
                'gr.tactical_skill_level',
                'gr.game_rank'
            );


        if (isset($filters['version_major'])) {
            $result = $result->where('gr.version_major', $filters['version_major']);
        }
        if (isset($filters['version_minor'])) {
            $result = $result->where('gr.version_minor', $filters['version_minor']);
        }
        if (isset($filters['min_tier'])) {
            $result = $result->where('gr.mmr_before', '>=', $filters['min_score']);
        }

        return $result->cursor(); // Use cursor() instead of get()
    }
    /**
     * @param array $filters
     * @return array[
     *  'name' => string
     *  'weapon_type' => string
     *  'character_id' => int
     *  'top1_count' => int
     *  'top2_count' => int
     *  'top4_count' => int
     *  'game_count' => int
     *  'positive_count' => int
     *  'negative_count' => int
     *  'avg_mmr_gain' => int
     *  'avg_positive_mmr_gain' => int
     *  'avg_negative_mmr_gain' => int
     * ]
     */
    public function getGameResultMain(array $filters)
    {
        DB::disableQueryLog(); // 쿼리 로그 비활성화로 메모리 절약

        $gameResultTableName = VersionedGameTableManager::getTableName('game_results', $filters);
        $weaponTypeCaseStmt = $this->getWeaponTypeCaseStatement();

        $results = DB::table($gameResultTableName . ' as gr')
            ->leftJoin('equipments as e', 'gr.weapon_id', '=', 'e.id')
            ->leftJoin('characters as c', 'gr.character_id', '=', 'c.id')
            ->select(

                DB::raw('MAX(c.name) as name'), // ✅ `GROUP BY` 없이 가져오기
                DB::raw("{$weaponTypeCaseStmt} AS weapon_type"),
                'gr.character_id',
                DB::raw('COUNT(*) as game_count'),
                DB::raw('SUM(CASE WHEN (gr.mmr_gain + gr.mmr_cost) > 0 THEN 1 ELSE 0 END) as positive_count'),
                DB::raw('SUM(CASE WHEN (gr.mmr_gain + gr.mmr_cost) < 0 THEN 1 ELSE 0 END) as negative_count'),
                DB::raw('AVG(gr.mmr_gain) as avg_mmr_gain'),
                DB::raw('SUM(gr.mmr_gain * gr.mmr_gain) as sum_sq_mmr_gain'),
                DB::raw('AVG(CASE WHEN (gr.mmr_gain + gr.mmr_cost) > 0 THEN (gr.mmr_gain + gr.mmr_cost) END) as avg_positive_mmr_gain'),
                DB::raw('AVG(CASE WHEN (gr.mmr_gain + gr.mmr_cost) < 0 THEN (gr.mmr_gain + gr.mmr_cost) END) as avg_negative_mmr_gain'),
                DB::raw('AVG(gr.team_kill_score) as avg_team_kill_score'),
                DB::raw('SUM(CASE WHEN gr.game_rank <= 4 THEN 1 ELSE 0 END) AS top4_count'),
                DB::raw('SUM(CASE WHEN gr.game_rank <= 2 THEN 1 ELSE 0 END) AS top2_count'),
                DB::raw('SUM(CASE WHEN gr.game_rank = 1 THEN 1 ELSE 0 END) AS top1_count'),
                ...DamageStats::selects('gr'),
            )
            ->where('gr.matching_mode', 3) // 랭크모드만
            ->whereNotNull('e.item_type2')
            ->groupBy(
                'gr.character_id',
                DB::raw($weaponTypeCaseStmt)
            )
            ->orderBy('game_count', 'desc');

        if (isset($filters['version_major'])) {
            $results = $results->where('gr.version_major', $filters['version_major']);
        }
        if (isset($filters['version_minor'])) {
            $results = $results->where('gr.version_minor', $filters['version_minor']);
        }
        if (isset($filters['min_tier'])) {
            $results = $results->where('gr.mmr_before', '>=', $filters['min_score']);
        }
        // 과거 시점 재현용 - 그 시각까지 치러진 게임만으로 집계한다
        if (!empty($filters['max_start_at'])) {
            $results = $results->where('gr.start_at', '<=', $filters['max_start_at']);
        }
        // 하루치만 집계할 때 사용 (누적이 아닌 일일 지표)
        if (!empty($filters['min_start_at'])) {
            $results = $results->where('gr.start_at', '>=', $filters['min_start_at']);
        }
        $gameResults = $results->get();
        $total = array();
        $totalAll = 0;

        // 메타점수 계산용 변수
        $metaStandard = [
            'avgMmrGain' => 0,
        ];

        $data = [];
        foreach ($gameResults as $item) {
            $key = $item->name . '-' . $item->weapon_type;
            $data[$key] = [
                'characterId' => $item->character_id,
                'name' => $item->name,
                'weaponType' => $item->weapon_type,
                'gameCount' => $item->game_count,
                'positiveGameCount' => $item->positive_count,
                'negativeGameCount' => $item->negative_count,
                'avgMmrGain' => round($item->avg_mmr_gain,1),
                'avgTeamKillScore' => $item->avg_team_kill_score !== null ? round($item->avg_team_kill_score,2) : 0,
                'avgDamage' => $item->avg_damage !== null ? round($item->avg_damage, 1) : null,
                'avgDamagePerMin' => $item->avg_damage_per_min !== null ? round($item->avg_damage_per_min, 1) : null,
                'top1Count' => $item->top1_count,
                'top2Count' => $item->top2_count,
                'top4Count' => $item->top4_count,
                'positiveAvgMmrGain' => round($item->avg_positive_mmr_gain,1),
                'negativeAvgMmrGain' => round($item->avg_negative_mmr_gain,1),
            ];
            if (!isset($total[$key])) {
                $total[$key] = 0;
            }
            $totalAll += $item->game_count;
            $total[$key] += $item->game_count;
            $metaStandard['avgMmrGain'] += $item->avg_mmr_gain;
        }
        if (count($data) == 0) {
            Log::channel('updateGameResultSummary')->info($filters['min_tier'] . ' : game result summary not found DATA');
            return [
                    'total' => [],
                    'data' => [],
            ];
        }
        $metaStandard['avgMmrGain'] = $metaStandard['avgMmrGain'] / count($data);
        $metaStandard['gameCount'] = $totalAll / count($data);
        $metaStandard['gameCountPercent'] = (1 / count($data)) * 100 * 1.3;
        $metaStandard['dataCount'] = count($data);
        $metaStandard = array_merge($metaStandard, $this->getMetaScoreBaseline($gameResults, $totalAll));
        foreach ($data as $name => $item) {
            $gameCountPercent = $item['gameCount'] ? round(($item['gameCount'] / $totalAll) * 100, 2) : 0;
            $positiveGameCountPercent = $item['gameCount'] ? round(($item['positiveGameCount'] / $item['gameCount']) * 100, 2) : 0;
            $negativeGameCountPercent = $item['gameCount'] ? round(($item['negativeGameCount'] / $item['gameCount']) * 100, 2) : 0;
            $top1CountPercent = $item['top1Count'] ? round(($item['top1Count'] / $total[$name]) * 100, 2) : 0;
            $top2CountPercent = $item['top2Count'] ? round(($item['top2Count'] / $total[$name]) * 100, 2) : 0;
            $top4CountPercent = $item['top4Count'] ? round(($item['top4Count'] / $total[$name]) * 100, 2) : 0;
            $endgameWinPercent = $item['top2Count'] ? round(($item['top1Count'] / $item['top2Count']) * 100, 2) : 0;
            $data[$name]['gameCountPercent'] = $gameCountPercent;
            $data[$name]['positiveGameCountPercent'] = $positiveGameCountPercent;
            $data[$name]['negativeGameCountPercent'] = $negativeGameCountPercent;
            $data[$name]['top1CountPercent'] = $top1CountPercent;
            $data[$name]['top2CountPercent'] = $top2CountPercent;
            $data[$name]['top4CountPercent'] = $top4CountPercent;
            $data[$name]['endgameWinPercent'] = $endgameWinPercent;
            $metaData = $this->getMetaDataNew($data[$name], $metaStandard);
            $data[$name]['metaScore'] = $metaData['metaScore'];
            $data[$name]['metaTier'] = $metaData['metaTier'];
        }
        $this->applyOutlierTiers($data);
        $result = [
            'total' => $total,
            'data' => $data,
        ];

        // 메모리 정리
        unset($gameResults, $data, $total);
        gc_collect_cycles();

        return $result;
    }
    /**
     * @param array $filters
     * @return array[
     *  'name' => string
     *  'weapon_type' => string
     *  'character_id' => int
     *  'top1_count' => int
     *  'top2_count' => int
     *  'top4_count' => int
     *  'game_count' => int
     *  'positive_count' => int
     *  'negative_count' => int
     *  'avg_mmr_gain' => int
     *  'avg_positive_mmr_gain' => int
     *  'avg_negative_mmr_gain' => int
     * ]
     */
    public function getGameResultEquipmentMain(array $filters)
    {
        DB::disableQueryLog(); // 쿼리 로그 비활성화로 메모리 절약

        $gameResultTableName = VersionedGameTableManager::getTableName('game_results', $filters);
        $gameResultEquipmentOrderTableName = VersionedGameTableManager::getTableName('game_result_equipment_orders', $filters);

        // 🔥 성능 최적화: WHERE 조건을 먼저 적용하여 JOIN 전 데이터 필터링
        $results = DB::table($gameResultTableName . ' as gr')
            ->where('gr.matching_mode', 3) // 랭크모드만 - 첫 번째 조건으로 (인덱스 활용)
            ->when(isset($filters['version_major']), function($query) use ($filters) {
                return $query->where('gr.version_major', $filters['version_major']);
            })
            ->when(isset($filters['version_minor']), function($query) use ($filters) {
                return $query->where('gr.version_minor', $filters['version_minor']);
            })
            ->when(isset($filters['min_tier']), function($query) use ($filters) {
                return $query->where('gr.mmr_before', '>=', $filters['min_score']);
            })
            ->join($gameResultEquipmentOrderTableName . ' as gre', 'gr.id', '=', 'gre.game_result_id')
            ->join('equipments as e', function($join) {
                $join->on('gre.equipment_id', '=', 'e.id')
                     ->whereNotNull('e.item_type2')
                     ->whereNotIn('e.item_type1', ['Weapon'])
                     ->where('e.item_grade', 'Mythic'); // Mythic 등급만 (통합 메타스코어)
            })
            ->select(
                'gre.equipment_id',
                'e.item_grade',
                DB::raw('MAX(e.name) as name'),
                DB::raw('COUNT(*) as game_count'),
                DB::raw('SUM(CASE WHEN (gr.mmr_gain + gr.mmr_cost) > 0 THEN 1 ELSE 0 END) as positive_count'),
                DB::raw('SUM(CASE WHEN (gr.mmr_gain + gr.mmr_cost) < 0 THEN 1 ELSE 0 END) as negative_count'),
                DB::raw('AVG(gr.mmr_gain) as avg_mmr_gain'),
                DB::raw('SUM(gr.mmr_gain * gr.mmr_gain) as sum_sq_mmr_gain'),
                DB::raw('AVG(CASE WHEN (gr.mmr_gain + gr.mmr_cost) > 0 THEN (gr.mmr_gain + gr.mmr_cost) END) as avg_positive_mmr_gain'),
                DB::raw('AVG(CASE WHEN (gr.mmr_gain + gr.mmr_cost) < 0 THEN (gr.mmr_gain + gr.mmr_cost) END) as avg_negative_mmr_gain'),
                DB::raw('AVG(gr.team_kill_score) as avg_team_kill_score'),
                DB::raw('SUM(CASE WHEN gr.game_rank <= 4 THEN 1 ELSE 0 END) AS top4_count'),
                DB::raw('SUM(CASE WHEN gr.game_rank <= 2 THEN 1 ELSE 0 END) AS top2_count'),
                DB::raw('SUM(CASE WHEN gr.game_rank = 1 THEN 1 ELSE 0 END) AS top1_count')
            )
            ->groupBy('gre.equipment_id', 'e.item_grade')
            ->orderBy('game_count', 'desc');

        $gameResults = $results->get();
        $total = array();
        $totalAll = 0;

        // 메타점수 계산용 변수
        $metaStandard = [
            'avgMmrGain' => 0,
        ];

        $data = [];
        foreach ($gameResults as $item) {
            // 등급별로 분리하기 위해 키에 item_grade 포함
            $key = $item->equipment_id . '_' . $item->item_grade;
            $data[$key] = [
                'equipmentId' => $item->equipment_id,
                'itemGrade' => $item->item_grade,
                'name' => $item->name, // 이름에 등급 표시
                'gameCount' => $item->game_count,
                'positiveGameCount' => $item->positive_count,
                'negativeGameCount' => $item->negative_count,
                'avgMmrGain' => round($item->avg_mmr_gain,1),
                'avgTeamKillScore' => $item->avg_team_kill_score !== null ? round($item->avg_team_kill_score,2) : 0,
                'top1Count' => $item->top1_count,
                'top2Count' => $item->top2_count,
                'top4Count' => $item->top4_count,
                'positiveAvgMmrGain' => round($item->avg_positive_mmr_gain,1),
                'negativeAvgMmrGain' => round($item->avg_negative_mmr_gain,1),
            ];
            if (!isset($total[$key])) {
                $total[$key] = 0;
            }
            $totalAll += $item->game_count;
            $total[$key] += $item->game_count;
            $metaStandard['avgMmrGain'] += $item->avg_mmr_gain;
        }
        if (count($data) == 0) {
            Log::channel('updateGameResultEquipmentMainSummary')->info($filters['min_tier'] . ' : game result eqiupment main summary not found DATA');
            return [
                'total' => [],
                'data' => [],
            ];
        }
        $metaStandard['avgMmrGain'] = $metaStandard['avgMmrGain'] / count($data);
        $metaStandard['gameCount'] = $totalAll / count($data);
        $metaStandard['gameCountPercent'] = (1 / count($data)) * 100 * 1.3;
        $metaStandard['dataCount'] = count($data);
        $metaStandard = array_merge($metaStandard, $this->getMetaScoreBaseline($gameResults, $totalAll));
        foreach ($data as $name => $item) {
            $gameCountPercent = $item['gameCount'] ? round(($item['gameCount'] / $totalAll) * 100, 2) : 0;
            $positiveGameCountPercent = $item['gameCount'] ? round(($item['positiveGameCount'] / $item['gameCount']) * 100, 2) : 0;
            $negativeGameCountPercent = $item['gameCount'] ? round(($item['negativeGameCount'] / $item['gameCount']) * 100, 2) : 0;
            $top1CountPercent = $item['top1Count'] ? round(($item['top1Count'] / $total[$name]) * 100, 2) : 0;
            $top2CountPercent = $item['top2Count'] ? round(($item['top2Count'] / $total[$name]) * 100, 2) : 0;
            $top4CountPercent = $item['top4Count'] ? round(($item['top4Count'] / $total[$name]) * 100, 2) : 0;
            $endgameWinPercent = $item['top2Count'] ? round(($item['top1Count'] / $item['top2Count']) * 100, 2) : 0;
            $data[$name]['gameCountPercent'] = $gameCountPercent;
            $data[$name]['positiveGameCountPercent'] = $positiveGameCountPercent;
            $data[$name]['negativeGameCountPercent'] = $negativeGameCountPercent;
            $data[$name]['top1CountPercent'] = $top1CountPercent;
            $data[$name]['top2CountPercent'] = $top2CountPercent;
            $data[$name]['top4CountPercent'] = $top4CountPercent;
            $data[$name]['endgameWinPercent'] = $endgameWinPercent;
            $metaData = $this->getEquipmentMetaDataNew($data[$name], $metaStandard);
            $data[$name]['metaScore'] = $metaData['metaScore'];
            $data[$name]['metaTier'] = $metaData['metaTier'];
        }
        $this->applyOutlierTiers($data);
        $result = [
            'total' => $total,
            'data' => $data,
        ];

        // 메모리 정리 (Mythic)
        unset($gameResults, $data, $total);
        gc_collect_cycles();

        return $result;
    }
    /**
     * @param array $filters
     * @return array[
     *  'name' => string
     *  'weapon_type' => string
     *  'character_id' => int
     *  'top1_count' => int
     *  'top2_count' => int
     *  'top4_count' => int
     *  'game_count' => int
     *  'positive_count' => int
     *  'negative_count' => int
     *  'avg_mmr_gain' => int
     *  'avg_positive_mmr_gain' => int
     *  'avg_negative_mmr_gain' => int
     * ]
     */
    public function getGameResultFirstEquipmentMain(array $filters)
    {
        DB::disableQueryLog(); // 쿼리 로그 비활성화로 메모리 절약

        $gameResultTableName = VersionedGameTableManager::getTableName('game_results', $filters);
        $gameResultFirstEquipmentOrderTableName = VersionedGameTableManager::getTableName('game_result_first_equipment_orders', $filters);

        // 🔥 성능 최적화: WHERE 조건을 먼저 적용하여 JOIN 전 데이터 필터링
        $results = DB::table($gameResultTableName . ' as gr')
            ->where('gr.matching_mode', 3) // 랭크모드만 - 첫 번째 조건으로 (인덱스 활용)
            ->when(isset($filters['version_major']), function($query) use ($filters) {
                return $query->where('gr.version_major', $filters['version_major']);
            })
            ->when(isset($filters['version_minor']), function($query) use ($filters) {
                return $query->where('gr.version_minor', $filters['version_minor']);
            })
            ->when(isset($filters['min_tier']), function($query) use ($filters) {
                return $query->where('gr.mmr_before', '>=', $filters['min_score']);
            })
            ->join($gameResultFirstEquipmentOrderTableName . ' as gre', 'gr.id', '=', 'gre.game_result_id')
            ->join('equipments as e', function($join) {
                $join->on('gre.equipment_id', '=', 'e.id')
                     ->whereNotNull('e.item_type2')
                     ->whereNotIn('e.item_type1', ['Weapon'])
                     ->whereIn('e.item_grade', ['Epic']);
            })
            ->select(
                'gre.equipment_id',
                'e.item_grade',
                DB::raw('MAX(e.name) as name'),
                DB::raw('COUNT(*) as game_count'),
                DB::raw('SUM(CASE WHEN (gr.mmr_gain + gr.mmr_cost) > 0 THEN 1 ELSE 0 END) as positive_count'),
                DB::raw('SUM(CASE WHEN (gr.mmr_gain + gr.mmr_cost) < 0 THEN 1 ELSE 0 END) as negative_count'),
                DB::raw('AVG(gr.mmr_gain) as avg_mmr_gain'),
                DB::raw('SUM(gr.mmr_gain * gr.mmr_gain) as sum_sq_mmr_gain'),
                DB::raw('AVG(CASE WHEN (gr.mmr_gain + gr.mmr_cost) > 0 THEN (gr.mmr_gain + gr.mmr_cost) END) as avg_positive_mmr_gain'),
                DB::raw('AVG(CASE WHEN (gr.mmr_gain + gr.mmr_cost) < 0 THEN (gr.mmr_gain + gr.mmr_cost) END) as avg_negative_mmr_gain'),
                DB::raw('AVG(gr.team_kill_score) as avg_team_kill_score'),
                DB::raw('SUM(CASE WHEN gr.game_rank <= 4 THEN 1 ELSE 0 END) AS top4_count'),
                DB::raw('SUM(CASE WHEN gr.game_rank <= 2 THEN 1 ELSE 0 END) AS top2_count'),
                DB::raw('SUM(CASE WHEN gr.game_rank = 1 THEN 1 ELSE 0 END) AS top1_count')
            )
            ->groupBy('gre.equipment_id', 'e.item_grade')
            ->orderBy('game_count', 'desc');

        $gameResults = $results->get();
        $total = array();
        $totalAll = 0;

        // 메타점수 계산용 변수
        $metaStandard = [
            'avgMmrGain' => 0,
        ];

        $data = [];
        foreach ($gameResults as $item) {
            // 등급별로 분리하기 위해 키에 item_grade 포함
            $key = $item->equipment_id . '_' . $item->item_grade;
            $data[$key] = [
                'equipmentId' => $item->equipment_id,
                'itemGrade' => $item->item_grade,
                'name' => $item->name,
                'gameCount' => $item->game_count,
                'positiveGameCount' => $item->positive_count,
                'negativeGameCount' => $item->negative_count,
                'avgMmrGain' => round($item->avg_mmr_gain,1),
                'avgTeamKillScore' => $item->avg_team_kill_score !== null ? round($item->avg_team_kill_score,2) : 0,
                'top1Count' => $item->top1_count,
                'top2Count' => $item->top2_count,
                'top4Count' => $item->top4_count,
                'positiveAvgMmrGain' => round($item->avg_positive_mmr_gain,1),
                'negativeAvgMmrGain' => round($item->avg_negative_mmr_gain,1),
            ];
            if (!isset($total[$key])) {
                $total[$key] = 0;
            }
            $totalAll += $item->game_count;
            $total[$key] += $item->game_count;
            $metaStandard['avgMmrGain'] += $item->avg_mmr_gain;
        }
        if (count($data) == 0) {
            Log::channel('updateGameResultEquipmentMainSummary')->info($filters['min_tier'] . ' : game result eqiupment main summary not found DATA');
            return [
                'total' => [],
                'data' => [],
            ];
        }
        $metaStandard['avgMmrGain'] = $metaStandard['avgMmrGain'] / count($data);
        $metaStandard['gameCount'] = $totalAll / count($data);
        $metaStandard['gameCountPercent'] = (1 / count($data)) * 100;
        $metaStandard['dataCount'] = count($data);
        $metaStandard = array_merge($metaStandard, $this->getMetaScoreBaseline($gameResults, $totalAll));
        foreach ($data as $name => $item) {
            $gameCountPercent = $item['gameCount'] ? round(($item['gameCount'] / $totalAll) * 100, 2) : 0;
            $positiveGameCountPercent = $item['gameCount'] ? round(($item['positiveGameCount'] / $item['gameCount']) * 100, 2) : 0;
            $negativeGameCountPercent = $item['gameCount'] ? round(($item['negativeGameCount'] / $item['gameCount']) * 100, 2) : 0;
            $top1CountPercent = $item['top1Count'] ? round(($item['top1Count'] / $total[$name]) * 100, 2) : 0;
            $top2CountPercent = $item['top2Count'] ? round(($item['top2Count'] / $total[$name]) * 100, 2) : 0;
            $top4CountPercent = $item['top4Count'] ? round(($item['top4Count'] / $total[$name]) * 100, 2) : 0;
            $endgameWinPercent = $item['top2Count'] ? round(($item['top1Count'] / $item['top2Count']) * 100, 2) : 0;
            $data[$name]['gameCountPercent'] = $gameCountPercent;
            $data[$name]['positiveGameCountPercent'] = $positiveGameCountPercent;
            $data[$name]['negativeGameCountPercent'] = $negativeGameCountPercent;
            $data[$name]['top1CountPercent'] = $top1CountPercent;
            $data[$name]['top2CountPercent'] = $top2CountPercent;
            $data[$name]['top4CountPercent'] = $top4CountPercent;
            $data[$name]['endgameWinPercent'] = $endgameWinPercent;
            $metaData = $this->getEquipmentMetaDataNew($data[$name], $metaStandard);
            $data[$name]['metaScore'] = $metaData['metaScore'];
            $data[$name]['metaTier'] = $metaData['metaTier'];
        }
        $this->applyOutlierTiers($data);
        $result = [
            'total' => $total,
            'data' => $data,
        ];

        // 메모리 정리
        unset($gameResults, $data, $total);
        gc_collect_cycles();

        return $result;
    }

    /**
     * Legend 등급 장비 통계 - 장착부위(item_type2)별로 분리하여 메타스코어 계산
     * @param array $filters
     * @return array
     */
    public function getGameResultLegendEquipmentMain(array $filters)
    {
        DB::disableQueryLog();

        $gameResultTableName = VersionedGameTableManager::getTableName('game_results', $filters);
        $gameResultEquipmentOrderTableName = VersionedGameTableManager::getTableName('game_result_equipment_orders', $filters);

        $results = DB::table($gameResultTableName . ' as gr')
            ->where('gr.matching_mode', 3)
            ->when(isset($filters['version_major']), function($query) use ($filters) {
                return $query->where('gr.version_major', $filters['version_major']);
            })
            ->when(isset($filters['version_minor']), function($query) use ($filters) {
                return $query->where('gr.version_minor', $filters['version_minor']);
            })
            ->when(isset($filters['min_tier']), function($query) use ($filters) {
                return $query->where('gr.mmr_before', '>=', $filters['min_score']);
            })
            ->join($gameResultEquipmentOrderTableName . ' as gre', 'gr.id', '=', 'gre.game_result_id')
            ->join('equipments as e', function($join) {
                $join->on('gre.equipment_id', '=', 'e.id')
                     ->whereNotNull('e.item_type2')
                     ->whereNotIn('e.item_type1', ['Weapon'])
                     ->where('e.item_grade', 'Legend'); // Legend 등급만
            })
            ->select(
                'gre.equipment_id',
                'e.item_grade',
                'e.item_type2', // 장착부위 추가
                DB::raw('MAX(e.name) as name'),
                DB::raw('COUNT(*) as game_count'),
                DB::raw('SUM(CASE WHEN (gr.mmr_gain + gr.mmr_cost) > 0 THEN 1 ELSE 0 END) as positive_count'),
                DB::raw('SUM(CASE WHEN (gr.mmr_gain + gr.mmr_cost) < 0 THEN 1 ELSE 0 END) as negative_count'),
                DB::raw('AVG(gr.mmr_gain) as avg_mmr_gain'),
                DB::raw('SUM(gr.mmr_gain * gr.mmr_gain) as sum_sq_mmr_gain'),
                DB::raw('AVG(CASE WHEN (gr.mmr_gain + gr.mmr_cost) > 0 THEN (gr.mmr_gain + gr.mmr_cost) END) as avg_positive_mmr_gain'),
                DB::raw('AVG(CASE WHEN (gr.mmr_gain + gr.mmr_cost) < 0 THEN (gr.mmr_gain + gr.mmr_cost) END) as avg_negative_mmr_gain'),
                DB::raw('AVG(gr.team_kill_score) as avg_team_kill_score'),
                DB::raw('SUM(CASE WHEN gr.game_rank <= 4 THEN 1 ELSE 0 END) AS top4_count'),
                DB::raw('SUM(CASE WHEN gr.game_rank <= 2 THEN 1 ELSE 0 END) AS top2_count'),
                DB::raw('SUM(CASE WHEN gr.game_rank = 1 THEN 1 ELSE 0 END) AS top1_count')
            )
            ->groupBy('gre.equipment_id', 'e.item_grade', 'e.item_type2')
            ->orderBy('game_count', 'desc');

        $gameResults = $results->get();

        // 장착부위별로 데이터 분리
        $dataByItemType = [];
        $totalByItemType = [];

        foreach ($gameResults as $item) {
            $itemType2 = $item->item_type2;
            if (!isset($dataByItemType[$itemType2])) {
                $dataByItemType[$itemType2] = [];
                $totalByItemType[$itemType2] = 0;
            }

            $key = $item->equipment_id . '_' . $item->item_grade;
            $dataByItemType[$itemType2][$key] = [
                'equipmentId' => $item->equipment_id,
                'itemGrade' => $item->item_grade,
                'itemType2' => $item->item_type2,
                'name' => $item->name,
                'gameCount' => $item->game_count,
                'positiveGameCount' => $item->positive_count,
                'negativeGameCount' => $item->negative_count,
                'avgMmrGain' => round($item->avg_mmr_gain, 1),
                'avgTeamKillScore' => $item->avg_team_kill_score !== null ? round($item->avg_team_kill_score, 2) : 0,
                'top1Count' => $item->top1_count,
                'top2Count' => $item->top2_count,
                'top4Count' => $item->top4_count,
                'positiveAvgMmrGain' => round($item->avg_positive_mmr_gain, 1),
                'negativeAvgMmrGain' => round($item->avg_negative_mmr_gain, 1),
            ];
            $totalByItemType[$itemType2] += $item->game_count;
        }

        // 장착부위별로 메타스코어 계산
        $data = [];
        foreach ($dataByItemType as $itemType2 => $items) {
            if (count($items) == 0) {
                continue;
            }

            // 해당 장착부위의 메타 기준값 계산
            $metaStandard = ['avgMmrGain' => 0];
            foreach ($items as $item) {
                $metaStandard['avgMmrGain'] += $item['avgMmrGain'];
            }
            $metaStandard['avgMmrGain'] = $metaStandard['avgMmrGain'] / count($items);
            $metaStandard['gameCount'] = $totalByItemType[$itemType2] / count($items);
            $metaStandard['gameCountPercent'] = (1 / count($items)) * 100; // 장착부위별 분리이므로 *4 불필요
            $metaStandard['dataCount'] = count($items);
            $metaStandard = array_merge($metaStandard, $this->getMetaScoreBaseline(
                $gameResults->where('item_type2', $itemType2),
                $totalByItemType[$itemType2]
            ));

            // 각 장비의 퍼센트 및 메타스코어 계산
            $slotData = [];
            foreach ($items as $key => $item) {
                $gameCountPercent = $item['gameCount'] ? round(($item['gameCount'] / $totalByItemType[$itemType2]) * 100, 2) : 0;
                $positiveGameCountPercent = $item['gameCount'] ? round(($item['positiveGameCount'] / $item['gameCount']) * 100, 2) : 0;
                $negativeGameCountPercent = $item['gameCount'] ? round(($item['negativeGameCount'] / $item['gameCount']) * 100, 2) : 0;
                $top1CountPercent = $item['top1Count'] ? round(($item['top1Count'] / $item['gameCount']) * 100, 2) : 0;
                $top2CountPercent = $item['top2Count'] ? round(($item['top2Count'] / $item['gameCount']) * 100, 2) : 0;
                $top4CountPercent = $item['top4Count'] ? round(($item['top4Count'] / $item['gameCount']) * 100, 2) : 0;
                $endgameWinPercent = $item['top2Count'] ? round(($item['top1Count'] / $item['top2Count']) * 100, 2) : 0;

                $itemData = $item;
                $itemData['gameCountPercent'] = $gameCountPercent; // 장착부위별 분리이므로 *4 불필요
                $itemData['positiveGameCountPercent'] = $positiveGameCountPercent;
                $itemData['negativeGameCountPercent'] = $negativeGameCountPercent;
                $itemData['top1CountPercent'] = $top1CountPercent;
                $itemData['top2CountPercent'] = $top2CountPercent;
                $itemData['top4CountPercent'] = $top4CountPercent;
                $itemData['endgameWinPercent'] = $endgameWinPercent;

                $metaData = $this->getEquipmentMetaDataNew($itemData, $metaStandard);
                $itemData['metaScore'] = $metaData['metaScore'];
                $itemData['metaTier'] = $metaData['metaTier'];

                $slotData[$key] = $itemData;
            }
            $this->applyOutlierTiers($slotData);
            $data += $slotData;
        }

        if (count($data) == 0) {
            Log::channel('updateGameResultEquipmentMainSummary')->info($filters['min_tier'] . ' : game result legend equipment main summary not found DATA');
            return [
                'total' => [],
                'data' => [],
            ];
        }

        $result = [
            'total' => $totalByItemType,
            'data' => $data,
        ];

        unset($gameResults, $data, $dataByItemType, $totalByItemType);
        gc_collect_cycles();

        return $result;
    }


    /**
     * OP / RIP 는 나머지와 동떨어진 이상치에만 붙인다 (2026-12)
     *
     * 점수 경계(5 / -5)만으로 정하면 분포 끝에 있는 조합이 매 버전 몇 개씩 OP/RIP 가 된다.
     * Tukey 울타리(Q3 + 1.5×IQR / Q1 - 1.5×IQR)까지 넘어야 OP/RIP, 못 넘으면 1티어 / 5티어로 둔다.
     * 13.3 메테오라이트+: OP 로지 권총(다음 패치에서 하향) / RIP 샬롯 아르카나, 13.4: OP 없음 / RIP 샬롯 아르카나
     *
     * @param array $data 같은 그룹(티어 버킷, 장비 부위 등)의 행들. metaScore / metaTier 를 갖는다
     */
    private function applyOutlierTiers(array &$data): void
    {
        $scores = array_column($data, 'metaScore');
        if (count($scores) < 4) {
            return;
        }
        sort($scores);
        $quantile = function (float $p) use ($scores): float {
            $i = (count($scores) - 1) * $p;
            $lo = (int) floor($i);
            $hi = min($lo + 1, count($scores) - 1);
            return $scores[$lo] + ($scores[$hi] - $scores[$lo]) * ($i - $lo);
        };
        $q1 = $quantile(0.25);
        $q3 = $quantile(0.75);
        $iqr = $q3 - $q1;
        $upper = $q3 + self::META_OUTLIER_IQR * $iqr;
        $lower = $q1 - self::META_OUTLIER_IQR * $iqr;

        foreach ($data as &$row) {
            if ($row['metaTier'] === 'OP' && $row['metaScore'] < $upper) {
                $row['metaTier'] = '1';
            } elseif ($row['metaTier'] === 'RIP' && $row['metaScore'] > $lower) {
                $row['metaTier'] = '5';
            }
        }
        unset($row);
    }

    /**
     * 캐릭터 메타점수 기준값 (2026-12 개편)
     *
     * - 기준점은 상수가 아니라 그 티어의 실제 평균(게임수 가중)이다.
     *   예전 식은 픽률 기준(1%)이 실제 평균 픽률(1/조합 수, 약 0.84%)보다 높아 대부분이 감점부터 받았다.
     * - k 값: 표본이 적은 조합을 평균 쪽으로 당기는 축소 상수 (n = k 이면 차이의 절반만 인정).
     *   판당 잡음 분산 / 조합 간 실제 분산 으로 데이터에서 계산한다.
     *
     * @param iterable $gameResults 집계 행 (game_count, avg_mmr_gain, sum_sq_mmr_gain)
     */
    private function getMetaScoreBaseline(iterable $gameResults, int $totalAll): array
    {
        $rows = [];
        $sumGain = $sumNoise = 0.0;
        foreach ($gameResults as $item) {
            $n = (int) $item->game_count;
            if ($n <= 0) {
                continue;
            }
            $avg = (float) $item->avg_mmr_gain;
            $rows[] = ['n' => $n, 'avg' => $avg];
            $sumGain += $avg * $n;
            // 조합 내부 분산 합 (판당 잡음)
            $sumNoise += max(0, (float) ($item->sum_sq_mmr_gain ?? 0) - $n * $avg * $avg);
        }

        $total = max($totalAll, 1);
        $count = max(count($rows), 1);

        // 판당 분산 (잡음) - 제곱합을 못 받은 경우 측정값(메테오라이트+ 13.4 기준 54.5)으로 대신한다
        $noiseVar = $sumNoise > 0 ? $sumNoise / $total : 54.5 ** 2;

        // 조합 간 실제 분산 = 관측 분산 - 평균 잡음. 너무 작으면 k 가 폭주하므로 바닥을 둔다
        $tauGain = $this->varianceOf(array_column($rows, 'avg'))
            - array_sum(array_map(fn ($r) => $noiseVar / $r['n'], $rows)) / $count;

        return [
            'weightedAvgMmrGain' => $sumGain / $total,
            'basePickRate' => 100 / $count,
            'kMmr' => min(5000, $noiseVar / max($tauGain, 0.5)),
            // 조합 간 실제 평균획득 편차 (점). 장비 점수 스케일 맞춤에 쓴다
            'gainSpread' => sqrt(max($tauGain, 0.25)),
        ];
    }

    private function varianceOf(array $values): float
    {
        $n = count($values);
        if ($n < 2) {
            return 0.0;
        }
        $mean = array_sum($values) / $n;
        return array_sum(array_map(fn ($v) => ($v - $mean) ** 2, $values)) / $n;
    }

    /**
     * 캐릭터 메타점수 (2026-12 개편)
     *
     * 메타점수 = 성능 점수 + 픽률 점수
     *
     * 성능 = (평균획득 - 티어 평균) × n/(n+k) - 장인 보정, 단위는 "판당 RP" 이고 × 1.5 로 티어 경계에 맞춘다
     *   - 평균획득(입장료 제외)이 곧 RP 를 올리는 능력이다. 순위점수와 순위 배율이 붙은 킬점수가 다 들어 있어서
     *     TOP2/TOP4/막금구 같은 순위율 항은 같은 것을 두 번 세게 되므로 넣지 않는다 (docs/er-rank-point-rules.md)
     *   - 로그 압축도 쓰지 않는다. 판당 +4 는 +2 보다 정확히 2배 잘 올라가는데, 로그를 씌우면
     *     0 근처(잡음 수준)를 키우고 상위권 차이를 눌러 OP 가 나오지 않았다
     *   - n/(n+k): 판수가 적은 조합의 운을 걸러내는 축소 추정 (getMetaScoreBaseline)
     *   - 장인 보정: 픽률이 기준(1/조합 수)보다 낮으면 플러스 성능을 (픽률/기준)^2 배로 줄인다.
     *     같은 플레이어의 다른 캐릭터 성적으로 재 보니 픽률이 10배 낮을 때 약 2.8점 부풀려져 있었다 (13.3/13.4 메테오라이트+)
     *
     * 픽률 = log10(픽률/기준) × 5.9, ±5 제한 (예전 식과 같은 비중). 체감 티어리스트와 더 잘 맞았다
     *
     * 티어 경계(5/3/1/-1/-3/-5)는 그대로. 13.3/13.4 메테오라이트+ 기준 OP 2~6개, RIP 5~9개
     */
    private function getMetaDataNew(array $data, array $metaStandard): array
    {
        $n = max((int) $data['gameCount'], 1);
        $shrink = $n / ($n + $metaStandard['kMmr']);

        $basePick = $metaStandard['basePickRate'];
        $pickPercent = max((float) $data['gameCountPercent'], 0.01);

        // 평균 대비 판당 RP 차이 (표본 축소 후)
        $rpDelta = ($data['avgMmrGain'] - $metaStandard['weightedAvgMmrGain']) * $shrink;

        // 장인 보정 (비주류 선택 편향): 기준 픽률 미만이면 플러스 성능만 줄인다. 실측한 캐릭터에만 적용한다
        // 마이너스는 그대로 둔다 (약한 비주류가 덜 약해 보이지 않도록)
        if (($metaStandard['applySelectionBias'] ?? true) && $pickPercent < $basePick && $rpDelta > 0) {
            // (0.3 + 0.7×비율) 로는 고티어에 저픽 조합이 1티어의 절반 가까이 남아 제곱으로 더 줄였다
            $rpDelta *= ($pickPercent / $basePick) ** self::META_SELECTION_DAMP_POWER;
        }

        $performanceScore = $rpDelta * ($metaStandard['performanceScale'] ?? self::META_PERFORMANCE_SCALE);
        $pickRateScore = max(-self::META_PICK_RATE_CAP, min(self::META_PICK_RATE_CAP,
            log10($pickPercent / $basePick) * self::META_PICK_RATE_SCALE));

        $metaScore = $performanceScore + $pickRateScore;

        // 5점 = 일반 만점, 초과 시 OP / 대칭 5단계
        $metaTier = match (true) {
            $metaScore >= 5  => 'OP',   // 이상치(Tukey 울타리)까지 넘어야 확정 - applyOutlierTiers
            $metaScore >= 3  => '1',
            $metaScore >= 1  => '2',
            $metaScore >= -1 => '3',
            $metaScore >= -3 => '4',
            $metaScore >= -5 => '5',
            default          => 'RIP',
        };

        return [
            'metaTier' => $metaTier,
            'metaScore' => $metaScore,
        ];
    }

    /**
     * 장비 메타점수 = 캐릭터 메타점수와 같은 식 (2026-12 개편)
     *
     * 픽률은 기준 픽률(1/장비 수) 대비 비율로 보므로, 예전처럼 5슬롯을 /5 로 정규화할 필요가 없다.
     * 성능 점수는 판당 RP 를 그 그룹의 실제 편차로 나눠 스케일을 맞춘다 (아래 주석).
     * 부위별 전설 장비는 부위마다 기준값(getMetaScoreBaseline)을 따로 계산해서 넘긴다.
     * 장인 보정(선택 편향)은 적용하지 않는다 (getSpreadScaledMetaData 주석).
     */
    private function getEquipmentMetaDataNew(array $data, array $metaStandard): array
    {
        return $this->getSpreadScaledMetaData($data, $metaStandard);
    }

    /**
     * 그룹 편차로 성능 스케일을 맞춘 메타점수 (장비, 특성)
     */
    private function getSpreadScaledMetaData(array $data, array $metaStandard): array
    {
        // 장비/특성은 평균획득 차이가 캐릭터보다 훨씬 크다 (같은 부위 안에서 실제 편차 약 7~8점, 캐릭터는 약 2점).
        // 그 장비를 살 때까지 살아남았는지, 어떤 캐릭터가 쓰는지가 섞이기 때문이다.
        // 판당 RP 를 그대로 쓰면 티어 경계를 다 넘어가므로, 그룹의 실제 편차로 나눠 캐릭터와 같은 비율로 나뉘게 한다.
        $spread = max($metaStandard['gainSpread'] ?? self::META_REFERENCE_GAIN_SPREAD, 0.5);
        $metaStandard['performanceScale'] = self::META_PERFORMANCE_SCALE * self::META_REFERENCE_GAIN_SPREAD / $spread;

        // 장인 보정은 캐릭터에서만 쟀다 (같은 플레이어의 다른 캐릭터 성적 비교).
        // 장비/특성은 비주류가 상황용이라 덜 쓰일 뿐 실력자가 고른다는 근거가 없고, 픽률 항에서 이미 감점된다.
        // 게다가 편차가 작은 그룹(특성)은 성능 배율이 커서 RP 단위 보정값이 부풀려진다 (후방 보급이 평균 성적인데 RIP 가 됐다)
        $metaStandard['applySelectionBias'] = false;

        return $this->getMetaDataNew($data, $metaStandard);
    }

    /**
     * 캐릭터별, 특성조합별 통계
     * trait_ids는 정렬된 상태로 반환 (예: "101,205,308")
     * @param array $filters
     * @return array
     */
    public function getGameResultByTraitCombination(array $filters): array
    {
        DB::disableQueryLog();

        $gameResultTableName = VersionedGameTableManager::getTableName('game_results', $filters);
        $gameResultTraitOrderTableName = VersionedGameTableManager::getTableName('game_result_trait_orders', $filters);
        $weaponTypeCaseStmt = $this->getWeaponTypeCaseStatement();

        // 1. 먼저 game_result_id별로 trait_ids를 집계 (정렬된 상태)
        $traitCombinationSubQuery = DB::table($gameResultTraitOrderTableName)
            ->select(
                'game_result_id',
                DB::raw('GROUP_CONCAT(trait_id ORDER BY trait_id ASC) as trait_ids')
            )
            ->groupBy('game_result_id');

        // 2. 메인 쿼리: 캐릭터별, 무기별, 특성조합별 집계
        $results = DB::table($gameResultTableName . ' as gr')
            ->joinSub($traitCombinationSubQuery, 'tc', 'gr.id', '=', 'tc.game_result_id')
            ->join('equipments as e', 'gr.weapon_id', '=', 'e.id')
            ->join('characters as c', 'gr.character_id', '=', 'c.id')
            ->select(
                'gr.character_id',
                DB::raw('MAX(c.name) as name'),
                DB::raw("{$weaponTypeCaseStmt} AS weapon_type"),
                'tc.trait_ids',
                DB::raw('COUNT(*) as game_count'),
                DB::raw('SUM(CASE WHEN (gr.mmr_gain + gr.mmr_cost) > 0 THEN 1 ELSE 0 END) as positive_count'),
                DB::raw('SUM(CASE WHEN (gr.mmr_gain + gr.mmr_cost) < 0 THEN 1 ELSE 0 END) as negative_count'),
                DB::raw('AVG(gr.mmr_gain) as avg_mmr_gain'),
                DB::raw('IFNULL(AVG(CASE WHEN gr.mmr_gain + gr.mmr_cost > 0 THEN gr.mmr_gain + gr.mmr_cost END), 0) as positive_avg_mmr_gain'),
                DB::raw('IFNULL(AVG(CASE WHEN gr.mmr_gain + gr.mmr_cost < 0 THEN gr.mmr_gain + gr.mmr_cost END), 0) as negative_avg_mmr_gain'),
                DB::raw('AVG(gr.team_kill_score) as avg_team_kill_score'),
                DB::raw('SUM(CASE WHEN gr.game_rank <= 4 THEN 1 ELSE 0 END) AS top4_count'),
                DB::raw('SUM(CASE WHEN gr.game_rank <= 2 THEN 1 ELSE 0 END) AS top2_count'),
                DB::raw('SUM(CASE WHEN gr.game_rank = 1 THEN 1 ELSE 0 END) AS top1_count'),
                ...DamageStats::selects('gr'),
            )
            ->where('gr.matching_mode', 3)
            ->whereNotNull('e.item_type2')
            ->groupBy(
                'gr.character_id',
                DB::raw($weaponTypeCaseStmt),
                'tc.trait_ids'
            )
            ->orderBy('game_count', 'desc');

        if (isset($filters['version_major'])) {
            $results = $results->where('gr.version_major', $filters['version_major']);
        }
        if (isset($filters['version_minor'])) {
            $results = $results->where('gr.version_minor', $filters['version_minor']);
        }
        if (isset($filters['min_tier'])) {
            $results = $results->where('gr.mmr_before', '>=', $filters['min_score']);
        }

        $gameResults = $results->get();

        // 캐릭터+무기별 전체 게임수 계산 (픽률 계산용)
        $characterTotals = [];
        $data = [];

        foreach ($gameResults as $item) {
            $charWeaponKey = $item->character_id . '-' . $item->weapon_type;

            if (!isset($characterTotals[$charWeaponKey])) {
                $characterTotals[$charWeaponKey] = 0;
            }
            $characterTotals[$charWeaponKey] += $item->game_count;

            $key = $charWeaponKey . '-' . $item->trait_ids;
            $data[$key] = [
                'characterId' => $item->character_id,
                'characterName' => $item->name,
                'weaponType' => $item->weapon_type,
                'traitIds' => $item->trait_ids,
                'gameCount' => $item->game_count,
                'positiveGameCount' => $item->positive_count,
                'negativeGameCount' => $item->negative_count,
                'avgMmrGain' => round($item->avg_mmr_gain, 1),
                'avgTeamKillScore' => $item->avg_team_kill_score !== null ? round($item->avg_team_kill_score, 2) : 0,
                'avgDamage' => $item->avg_damage !== null ? round($item->avg_damage, 1) : null,
                'avgDamagePerMin' => $item->avg_damage_per_min !== null ? round($item->avg_damage_per_min, 1) : null,
                'top1Count' => $item->top1_count,
                'top2Count' => $item->top2_count,
                'top4Count' => $item->top4_count,
                'positiveAvgMmrGain' => round($item->positive_avg_mmr_gain ?? 0, 1),
                'negativeAvgMmrGain' => round($item->negative_avg_mmr_gain ?? 0, 1),
                'charWeaponKey' => $charWeaponKey,
            ];
        }

        // 픽률 계산
        foreach ($data as $key => &$item) {
            $charTotal = $characterTotals[$item['charWeaponKey']] ?? 1;
            $item['gameCountPercent'] = round(($item['gameCount'] / $charTotal) * 100, 2);
            $item['positiveGameCountPercent'] = $item['gameCount'] ? round(($item['positiveGameCount'] / $item['gameCount']) * 100, 2) : 0;
            $item['negativeGameCountPercent'] = $item['gameCount'] ? round(($item['negativeGameCount'] / $item['gameCount']) * 100, 2) : 0;
            $item['top1CountPercent'] = $item['gameCount'] ? round(($item['top1Count'] / $item['gameCount']) * 100, 2) : 0;
            $item['top2CountPercent'] = $item['gameCount'] ? round(($item['top2Count'] / $item['gameCount']) * 100, 2) : 0;
            $item['top4CountPercent'] = $item['gameCount'] ? round(($item['top4Count'] / $item['gameCount']) * 100, 2) : 0;
            $item['endgameWinPercent'] = $item['top2Count'] ? round(($item['top1Count'] / $item['top2Count']) * 100, 2) : 0;
            unset($item['charWeaponKey']);
        }
        unset($item);

        $result = [
            'data' => array_values($data),
            'characterTotals' => $characterTotals,
        ];

        unset($gameResults, $data, $characterTotals);
        gc_collect_cycles();

        return $result;
    }

    /**
     * 특정 게임 ID 이후의 모든 게임 결과 데이터 삭제
     * @param int $fromGameId
     * @return void
     */
    private function deleteGameResultsFrom(int $fromGameId): void
    {
        try {
            // 버전 히스토리를 cursor()로 읽어서 메모리 최적화
            $versionHistories = VersionHistory::cursor();

            foreach ($versionHistories as $version) {
                $filters = [
                    'version_season' => $version->version_season,
                    'version_major' => $version->version_major,
                    'version_minor' => $version->version_minor,
                ];

                $gameResultTableName = VersionedGameTableManager::getTableName('game_results', $filters);
                $gameResultSkillBuildTableName = VersionedGameTableManager::getTableName('game_result_skill_builds', $filters);
                $gameResultEquipmentOrderTableName = VersionedGameTableManager::getTableName('game_result_equipment_orders', $filters);
                $gameResultFirstEquipmentOrderTableName = VersionedGameTableManager::getTableName('game_result_first_equipment_orders', $filters);
                $gameResultTraitOrderTableName = VersionedGameTableManager::getTableName('game_result_trait_orders', $filters);

                // 테이블이 존재하는지 확인
                if (DB::getSchemaBuilder()->hasTable($gameResultTableName)) {
                    // 청크 단위로 삭제 (메모리 최적화)
                    $chunkSize = 1000;
                    $totalDeleted = 0;

                    do {
                        // 청크로 ID 가져오기
                        $gameResultIds = DB::table($gameResultTableName)
                            ->where('game_id', '>=', $fromGameId)
                            ->limit($chunkSize)
                            ->pluck('id');

                        if ($gameResultIds->isEmpty()) {
                            break;
                        }

                        // 관련 테이블 먼저 삭제
                        if (DB::getSchemaBuilder()->hasTable($gameResultSkillBuildTableName)) {
                            DB::table($gameResultSkillBuildTableName)
                                ->whereIn('game_result_id', $gameResultIds)
                                ->delete();
                        }

                        if (DB::getSchemaBuilder()->hasTable($gameResultEquipmentOrderTableName)) {
                            DB::table($gameResultEquipmentOrderTableName)
                                ->whereIn('game_result_id', $gameResultIds)
                                ->delete();
                        }

                        if (DB::getSchemaBuilder()->hasTable($gameResultFirstEquipmentOrderTableName)) {
                            DB::table($gameResultFirstEquipmentOrderTableName)
                                ->whereIn('game_result_id', $gameResultIds)
                                ->delete();
                        }

                        if (DB::getSchemaBuilder()->hasTable($gameResultTraitOrderTableName)) {
                            DB::table($gameResultTraitOrderTableName)
                                ->whereIn('game_result_id', $gameResultIds)
                                ->delete();
                        }

                        // 메인 테이블 삭제
                        $deletedCount = DB::table($gameResultTableName)
                            ->whereIn('id', $gameResultIds)
                            ->delete();

                        $totalDeleted += $deletedCount;

                        // 메모리 정리
                        unset($gameResultIds);
                        gc_collect_cycles();

                    } while ($deletedCount > 0);

                    if ($totalDeleted > 0) {
                        Log::channel('fetchGameResultData')->info("Deleted {$totalDeleted} game results from {$gameResultTableName} (game_id >= {$fromGameId})");
                    }
                }
            }
        } catch (\Exception $e) {
            Log::channel('fetchGameResultData')->error('Error deleting game results: ' . $e->getMessage());
        }
    }

    /**
     * 특성별 통계 (메인/서브 구분) - 특성 메인 페이지용
     * @param array $filters
     * @return array
     */
    public function getGameResultTraitMain(array $filters): array
    {
        DB::disableQueryLog();

        $gameResultTableName = VersionedGameTableManager::getTableName('game_results', $filters);
        $gameResultTraitOrderTableName = VersionedGameTableManager::getTableName('game_result_trait_orders', $filters);

        // 특성별 집계 쿼리
        $results = DB::table($gameResultTableName . ' as gr')
            ->where('gr.matching_mode', 3) // 랭크모드만
            ->when(isset($filters['version_major']), function($query) use ($filters) {
                return $query->where('gr.version_major', $filters['version_major']);
            })
            ->when(isset($filters['version_minor']), function($query) use ($filters) {
                return $query->where('gr.version_minor', $filters['version_minor']);
            })
            ->when(isset($filters['min_tier']), function($query) use ($filters) {
                return $query->where('gr.mmr_before', '>=', $filters['min_score']);
            })
            ->join($gameResultTraitOrderTableName . ' as grt', 'gr.id', '=', 'grt.game_result_id')
            ->join('traits as t', 't.id', '=', 'grt.trait_id')
            ->select(
                'grt.trait_id',
                'grt.is_main',
                DB::raw('MAX(t.name) as name'),
                DB::raw('COUNT(*) as game_count'),
                DB::raw('SUM(CASE WHEN (gr.mmr_gain + gr.mmr_cost) > 0 THEN 1 ELSE 0 END) as positive_count'),
                DB::raw('SUM(CASE WHEN (gr.mmr_gain + gr.mmr_cost) < 0 THEN 1 ELSE 0 END) as negative_count'),
                DB::raw('AVG(gr.mmr_gain) as avg_mmr_gain'),
                DB::raw('SUM(gr.mmr_gain * gr.mmr_gain) as sum_sq_mmr_gain'),
                DB::raw('AVG(CASE WHEN (gr.mmr_gain + gr.mmr_cost) > 0 THEN (gr.mmr_gain + gr.mmr_cost) END) as avg_positive_mmr_gain'),
                DB::raw('AVG(CASE WHEN (gr.mmr_gain + gr.mmr_cost) < 0 THEN (gr.mmr_gain + gr.mmr_cost) END) as avg_negative_mmr_gain'),
                DB::raw('AVG(gr.team_kill_score) as avg_team_kill_score'),
                DB::raw('SUM(CASE WHEN gr.game_rank <= 4 THEN 1 ELSE 0 END) AS top4_count'),
                DB::raw('SUM(CASE WHEN gr.game_rank <= 2 THEN 1 ELSE 0 END) AS top2_count'),
                DB::raw('SUM(CASE WHEN gr.game_rank = 1 THEN 1 ELSE 0 END) AS top1_count')
            )
            ->groupBy('grt.trait_id', 'grt.is_main')
            ->orderBy('game_count', 'desc');

        $gameResults = $results->get();

        // 메인/서브 분리하여 데이터 구성
        $mainData = [];
        $subData = [];
        $mainTotal = [];
        $subTotal = [];
        $mainTotalAll = 0;
        $subTotalAll = 0;

        foreach ($gameResults as $item) {
            $key = $item->trait_id . '_' . ($item->is_main ? 'main' : 'sub');
            $itemData = [
                'traitId' => $item->trait_id,
                'isMain' => (bool) $item->is_main,
                'name' => $item->name,
                'gameCount' => $item->game_count,
                'positiveGameCount' => $item->positive_count,
                'negativeGameCount' => $item->negative_count,
                'avgMmrGain' => round($item->avg_mmr_gain, 1),
                'avgTeamKillScore' => $item->avg_team_kill_score !== null ? round($item->avg_team_kill_score, 2) : 0,
                'top1Count' => $item->top1_count,
                'top2Count' => $item->top2_count,
                'top4Count' => $item->top4_count,
                'positiveAvgMmrGain' => round($item->avg_positive_mmr_gain ?? 0, 1),
                'negativeAvgMmrGain' => round($item->avg_negative_mmr_gain ?? 0, 1),
            ];

            if ($item->is_main) {
                $mainData[$key] = $itemData;
                $mainTotal[$key] = $item->game_count;
                $mainTotalAll += $item->game_count;
            } else {
                $subData[$key] = $itemData;
                $subTotal[$key] = $item->game_count;
                $subTotalAll += $item->game_count;
            }
        }

        if (count($mainData) == 0 && count($subData) == 0) {
            Log::channel('updateGameResultTraitMainSummary')->info($filters['min_tier'] . ' : game result trait main summary not found DATA');
            return [
                'total' => [],
                'data' => [],
            ];
        }

        // 메인 특성 메타스코어 계산
        if (count($mainData) > 0) {
            $mainMetaStandard = [
                'avgMmrGain' => array_sum(array_column($mainData, 'avgMmrGain')) / count($mainData),
                'gameCount' => $mainTotalAll / count($mainData),
                'gameCountPercent' => (1 / count($mainData)) * 100 * 1.3,
                'dataCount' => count($mainData),
            ];
            $mainMetaStandard = array_merge($mainMetaStandard, $this->getMetaScoreBaseline(
                $gameResults->filter(fn ($r) => (bool) $r->is_main),
                $mainTotalAll
            ));

            foreach ($mainData as $key => $item) {
                $gameCountPercent = $item['gameCount'] ? round(($item['gameCount'] / $mainTotalAll) * 100, 2) : 0;
                $positiveGameCountPercent = $item['gameCount'] ? round(($item['positiveGameCount'] / $item['gameCount']) * 100, 2) : 0;
                $negativeGameCountPercent = $item['gameCount'] ? round(($item['negativeGameCount'] / $item['gameCount']) * 100, 2) : 0;
                $top1CountPercent = $item['top1Count'] ? round(($item['top1Count'] / $mainTotal[$key]) * 100, 2) : 0;
                $top2CountPercent = $item['top2Count'] ? round(($item['top2Count'] / $mainTotal[$key]) * 100, 2) : 0;
                $top4CountPercent = $item['top4Count'] ? round(($item['top4Count'] / $mainTotal[$key]) * 100, 2) : 0;
                $endgameWinPercent = $item['top2Count'] ? round(($item['top1Count'] / $item['top2Count']) * 100, 2) : 0;

                $mainData[$key]['gameCountPercent'] = $gameCountPercent;
                $mainData[$key]['positiveGameCountPercent'] = $positiveGameCountPercent;
                $mainData[$key]['negativeGameCountPercent'] = $negativeGameCountPercent;
                $mainData[$key]['top1CountPercent'] = $top1CountPercent;
                $mainData[$key]['top2CountPercent'] = $top2CountPercent;
                $mainData[$key]['top4CountPercent'] = $top4CountPercent;
                $mainData[$key]['endgameWinPercent'] = $endgameWinPercent;

                $metaData = $this->getTraitMetaData($mainData[$key], $mainMetaStandard);
                $mainData[$key]['metaScore'] = $metaData['metaScore'];
                $mainData[$key]['metaTier'] = $metaData['metaTier'];
            }
            $this->applyOutlierTiers($mainData);
        }

        // 서브 특성 메타스코어 계산
        if (count($subData) > 0) {
            $subMetaStandard = [
                'avgMmrGain' => array_sum(array_column($subData, 'avgMmrGain')) / count($subData),
                'gameCount' => $subTotalAll / count($subData),
                'gameCountPercent' => (1 / count($subData)) * 100 * 1.3,
                'dataCount' => count($subData),
            ];
            $subMetaStandard = array_merge($subMetaStandard, $this->getMetaScoreBaseline(
                $gameResults->filter(fn ($r) => !$r->is_main),
                $subTotalAll
            ));

            foreach ($subData as $key => $item) {
                $gameCountPercent = $item['gameCount'] ? round(($item['gameCount'] / $subTotalAll) * 100, 2) : 0;
                $positiveGameCountPercent = $item['gameCount'] ? round(($item['positiveGameCount'] / $item['gameCount']) * 100, 2) : 0;
                $negativeGameCountPercent = $item['gameCount'] ? round(($item['negativeGameCount'] / $item['gameCount']) * 100, 2) : 0;
                $top1CountPercent = $item['top1Count'] ? round(($item['top1Count'] / $subTotal[$key]) * 100, 2) : 0;
                $top2CountPercent = $item['top2Count'] ? round(($item['top2Count'] / $subTotal[$key]) * 100, 2) : 0;
                $top4CountPercent = $item['top4Count'] ? round(($item['top4Count'] / $subTotal[$key]) * 100, 2) : 0;
                $endgameWinPercent = $item['top2Count'] ? round(($item['top1Count'] / $item['top2Count']) * 100, 2) : 0;

                $subData[$key]['gameCountPercent'] = $gameCountPercent;
                $subData[$key]['positiveGameCountPercent'] = $positiveGameCountPercent;
                $subData[$key]['negativeGameCountPercent'] = $negativeGameCountPercent;
                $subData[$key]['top1CountPercent'] = $top1CountPercent;
                $subData[$key]['top2CountPercent'] = $top2CountPercent;
                $subData[$key]['top4CountPercent'] = $top4CountPercent;
                $subData[$key]['endgameWinPercent'] = $endgameWinPercent;

                $metaData = $this->getTraitMetaData($subData[$key], $subMetaStandard);
                $subData[$key]['metaScore'] = $metaData['metaScore'];
                $subData[$key]['metaTier'] = $metaData['metaTier'];
            }
            $this->applyOutlierTiers($subData);
        }

        // 메인/서브 데이터 합치기
        $data = array_merge($mainData, $subData);
        $total = array_merge($mainTotal, $subTotal);

        $result = [
            'total' => $total,
            'data' => $data,
        ];

        // 메모리 정리
        unset($gameResults, $mainData, $subData, $mainTotal, $subTotal);
        gc_collect_cycles();

        return $result;
    }

    /**
     * 특성 메타점수 = 캐릭터/장비와 같은 식 (2026-12 개편)
     *
     * 메인 특성, 서브 특성을 따로 그룹으로 보고 기준값(getMetaScoreBaseline)과 OP/RIP 울타리를 그룹마다 계산한다.
     * 특성도 장비처럼 어떤 캐릭터가 고르는지가 크게 섞여 평균획득 편차가 캐릭터보다 크므로, 장비와 같이 그룹 편차로 스케일을 맞춘다.
     * 픽률은 기준(1/특성 수) 대비 비율이라 예전 /3(슬롯 수) 정규화는 필요 없다.
     */
    private function getTraitMetaData(array $data, array $metaStandard): array
    {
        return $this->getSpreadScaledMetaData($data, $metaStandard);
    }

    /**
     * 캐릭터+무기 시너지 통계 조회
     * 같은 game_id + game_rank = 같은 팀
     * 기준 캐릭터+무기(gr1) 관점에서 파트너 캐릭터+무기(gr2)와 함께할 때의 통계
     */
    public function getGameResultSynergy(array $filters): array
    {
        DB::disableQueryLog();

        $gameResultTableName = VersionedGameTableManager::getTableName('game_results', $filters);
        $weaponTypeCaseGr1 = $this->getWeaponTypeCaseStatement('gr1', 'e1');
        $weaponTypeCaseGr2 = $this->getWeaponTypeCaseStatement('gr2', 'e2');

        $results = DB::table($gameResultTableName . ' as gr1')
            ->join($gameResultTableName . ' as gr2', function ($join) {
                $join->on('gr1.game_id', '=', 'gr2.game_id')
                    ->on('gr1.game_rank', '=', 'gr2.game_rank')
                    ->whereColumn('gr1.id', '!=', 'gr2.id');
            })
            ->join('characters as c1', 'gr1.character_id', '=', 'c1.id')
            ->join('characters as c2', 'gr2.character_id', '=', 'c2.id')
            ->leftJoin('equipments as e1', 'gr1.weapon_id', '=', 'e1.id')
            ->leftJoin('equipments as e2', 'gr2.weapon_id', '=', 'e2.id')
            ->select(
                'gr1.character_id',
                DB::raw('MAX(c1.name) as character_name'),
                DB::raw("{$weaponTypeCaseGr1} AS weapon_type"),
                'gr2.character_id as synergy_character_id',
                DB::raw('MAX(c2.name) as synergy_character_name'),
                DB::raw("{$weaponTypeCaseGr2} AS synergy_weapon_type"),
                DB::raw('COUNT(*) as game_count'),
                DB::raw('SUM(CASE WHEN (gr1.mmr_gain + gr1.mmr_cost) > 0 THEN 1 ELSE 0 END) as positive_count'),
                DB::raw('SUM(CASE WHEN (gr1.mmr_gain + gr1.mmr_cost) < 0 THEN 1 ELSE 0 END) as negative_count'),
                DB::raw('AVG(gr1.mmr_gain) as avg_mmr_gain'),
                DB::raw('SUM(gr1.mmr_gain * gr1.mmr_gain) as sum_sq_mmr_gain'),
                DB::raw('AVG(CASE WHEN (gr1.mmr_gain + gr1.mmr_cost) > 0 THEN (gr1.mmr_gain + gr1.mmr_cost) END) as avg_positive_mmr_gain'),
                DB::raw('AVG(CASE WHEN (gr1.mmr_gain + gr1.mmr_cost) < 0 THEN (gr1.mmr_gain + gr1.mmr_cost) END) as avg_negative_mmr_gain'),
                DB::raw('AVG(gr1.team_kill_score) as avg_team_kill_score'),
                DB::raw('SUM(CASE WHEN gr1.game_rank <= 4 THEN 1 ELSE 0 END) AS top4_count'),
                DB::raw('SUM(CASE WHEN gr1.game_rank <= 2 THEN 1 ELSE 0 END) AS top2_count'),
                DB::raw('SUM(CASE WHEN gr1.game_rank = 1 THEN 1 ELSE 0 END) AS top1_count'),
                ...DamageStats::selects('gr1'),
            )
            ->where('gr1.matching_mode', 3)
            ->whereNotNull('e1.item_type2')
            ->whereNotNull('e2.item_type2')
            ->groupBy(
                'gr1.character_id',
                DB::raw($weaponTypeCaseGr1),
                'gr2.character_id',
                DB::raw($weaponTypeCaseGr2)
            )
            ->orderBy('game_count', 'desc');

        if (isset($filters['min_score'])) {
            $results = $results->where('gr1.mmr_before', '>=', $filters['min_score']);
        }

        $gameResults = $results->get();

        // 기준 캐릭터+무기별 전체 게임 수 계산 (game_count_percent용)
        $characterTotalGames = [];
        foreach ($gameResults as $item) {
            $key = $item->character_id . '-' . $item->weapon_type;
            if (!isset($characterTotalGames[$key])) {
                $characterTotalGames[$key] = 0;
            }
            $characterTotalGames[$key] += $item->game_count;
        }

        $synergyScores = $this->getSynergyScores($gameResults);

        $data = [];
        foreach ($gameResults as $index => $item) {
            $key = $item->character_id . '-' . $item->weapon_type;
            $total = $characterTotalGames[$key] ?? 1;
            $gameCountPercent = round(($item->game_count / $total) * 100, 2);
            $positiveGameCountPercent = $item->game_count ? round(($item->positive_count / $item->game_count) * 100, 2) : 0;
            $negativeGameCountPercent = $item->game_count ? round(($item->negative_count / $item->game_count) * 100, 2) : 0;
            $top1CountPercent = $item->game_count ? round(($item->top1_count / $item->game_count) * 100, 2) : 0;
            $top2CountPercent = $item->game_count ? round(($item->top2_count / $item->game_count) * 100, 2) : 0;
            $top4CountPercent = $item->game_count ? round(($item->top4_count / $item->game_count) * 100, 2) : 0;
            $endgameWinPercent = $item->top2_count ? round(($item->top1_count / $item->top2_count) * 100, 2) : 0;

            $data[] = [
                'synergyScore' => $synergyScores[$index] ?? 0,
                'characterId' => $item->character_id,
                'characterName' => $item->character_name,
                'weaponType' => $item->weapon_type,
                'synergyCharacterId' => $item->synergy_character_id,
                'synergyCharacterName' => $item->synergy_character_name,
                'synergyWeaponType' => $item->synergy_weapon_type,
                'gameCount' => $item->game_count,
                'positiveGameCount' => $item->positive_count,
                'negativeGameCount' => $item->negative_count,
                'gameCountPercent' => $gameCountPercent,
                'positiveGameCountPercent' => $positiveGameCountPercent,
                'negativeGameCountPercent' => $negativeGameCountPercent,
                'top1Count' => $item->top1_count,
                'top2Count' => $item->top2_count,
                'top4Count' => $item->top4_count,
                'top1CountPercent' => $top1CountPercent,
                'top2CountPercent' => $top2CountPercent,
                'top4CountPercent' => $top4CountPercent,
                'endgameWinPercent' => $endgameWinPercent,
                'avgMmrGain' => round($item->avg_mmr_gain, 1),
                'positiveAvgMmrGain' => round($item->avg_positive_mmr_gain ?? 0, 1),
                'negativeAvgMmrGain' => round($item->avg_negative_mmr_gain ?? 0, 1),
                'avgTeamKillScore' => $item->avg_team_kill_score !== null ? round($item->avg_team_kill_score, 2) : 0,
                'avgDamage' => $item->avg_damage !== null ? round($item->avg_damage, 1) : null,
                'avgDamagePerMin' => $item->avg_damage_per_min !== null ? round($item->avg_damage_per_min, 1) : null,
            ];
        }

        unset($gameResults, $characterTotalGames);
        gc_collect_cycles();

        return $data;
    }

    /**
     * 시너지 점수 = 두 캐릭터가 같은 팀일 때 평균획득 - 두 캐릭터 각자 평균의 절반씩 (점)
     *
     * - 현재 캐릭터 50%, 대상 캐릭터 50% 로 계산해 A 에서 본 B 와 B 에서 본 A 의 점수가 같다
     *   - 같은 팀 평균획득: A 쪽 행(A 의 획득)과 B 쪽 행(B 의 획득)을 합쳐 평균
     *   - 기준값: (A 의 평균 + B 의 평균) / 2. 각 캐릭터 평균은 같은 집계의 파트너 행 게임수 가중평균
     *     (한 게임에 팀원이 2명이라 모든 게임이 두 번씩 들어가므로 가중평균이 곧 그 캐릭터의 평균이다)
     * - 티어 필터(mmr_before)는 gr1 쪽에만 걸려 방향마다 판수가 조금 다를 수 있어서, 양쪽 판수를 합쳐 평균을 낸다
     * - 판수가 적은 조합은 운이 크게 섞이므로 n / (n + k) 만큼만 인정한다 (메타점수와 같은 축소 추정).
     *   n = 양쪽 판수 평균, k = 판당 잡음 분산 / 조합 간 실제 분산 (전체 조합으로 한 번 계산)
     *
     * @return array<int, float> $gameResults 인덱스 => 점수
     */
    private function getSynergyScores($gameResults): array
    {
        $base = [];
        $pairs = [];
        $sumNoise = 0.0;
        $totalGames = 0;
        foreach ($gameResults as $item) {
            $key = $item->character_id . '-' . $item->weapon_type;
            $partner = $item->synergy_character_id . '-' . $item->synergy_weapon_type;
            $n = (int) $item->game_count;
            $avg = (float) $item->avg_mmr_gain;
            $base[$key]['n'] = ($base[$key]['n'] ?? 0) + $n;
            $base[$key]['s'] = ($base[$key]['s'] ?? 0) + $avg * $n;
            $pairKey = strcmp($key, $partner) <= 0 ? "$key|$partner" : "$partner|$key";
            $pairs[$pairKey]['n'] = ($pairs[$pairKey]['n'] ?? 0) + $n;
            $pairs[$pairKey]['s'] = ($pairs[$pairKey]['s'] ?? 0) + $avg * $n;
            $pairs[$pairKey]['rows'] = ($pairs[$pairKey]['rows'] ?? 0) + 1;
            $sumNoise += max(0, (float) ($item->sum_sq_mmr_gain ?? 0) - $n * $avg * $avg);
            $totalGames += $n;
        }
        if ($totalGames === 0) {
            return [];
        }
        $noiseVar = $sumNoise > 0 ? $sumNoise / $totalGames : 54.5 ** 2;
        $baseAvg = fn (string $key): float => isset($base[$key]) && $base[$key]['n'] > 0
            ? $base[$key]['s'] / $base[$key]['n']
            : 0.0;

        // 조합별 (양방향 합산) 향상치와 판수
        $pairLift = [];
        $pairGames = [];
        foreach ($pairs as $pairKey => $pair) {
            [$a, $b] = explode('|', $pairKey);
            $pairLift[$pairKey] = $pair['s'] / $pair['n'] - ($baseAvg($a) + $baseAvg($b)) / 2;
            $pairGames[$pairKey] = $pair['n'] / $pair['rows'];
        }

        // 표시 대상(10판 이상)으로 조합 간 실제 분산을 추정한다
        $lifts = [];
        $noise = [];
        foreach ($pairLift as $pairKey => $lift) {
            if ($pairGames[$pairKey] < 10) {
                continue;
            }
            $lifts[] = $lift;
            // 같은 게임의 두 사람 획득은 거의 같이 움직이므로 양방향 합산 판수가 아니라 한쪽 판수로 본다
            $noise[] = $noiseVar / $pairGames[$pairKey];
        }
        $tau = count($lifts) > 1
            ? $this->varianceOf($lifts) - array_sum($noise) / count($noise)
            : 0.0;
        $k = min(5000, $noiseVar / max($tau, 0.5));

        $scores = [];
        foreach ($gameResults as $index => $item) {
            $key = $item->character_id . '-' . $item->weapon_type;
            $partner = $item->synergy_character_id . '-' . $item->synergy_weapon_type;
            $pairKey = strcmp($key, $partner) <= 0 ? "$key|$partner" : "$partner|$key";
            $n = $pairGames[$pairKey];
            $scores[$index] = round($pairLift[$pairKey] * $n / ($n + $k), 2);
        }

        return $scores;
    }
}
