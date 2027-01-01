<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

class VersionedGameTableManager
{
    public static function getTableName($tableName, $filters = array())
    {
        $versionSeason = $filters['version_season'] ?? '';
        $versionMajor = $filters['version_major'] ?? '';
        $versionMinor = $filters['version_minor'] ?? '';
        // 핫픽스는 공식 API에 없어 수기 관리하며, 붙으면 별도 테이블로 통계가 분리된다.
        // 예) 12.2.0 -> game_results_v12_2_0 / 12.2.0b -> game_results_v12_2_0b
        $versionHotfix = (string) ($filters['version_hotfix'] ?? '');

        // 버전 정보 검증 - 숫자와 언더스코어만 허용
        if (!preg_match('/^[0-9_]+$/', $versionSeason) ||
            !preg_match('/^[0-9_]+$/', $versionMajor) ||
            !preg_match('/^[0-9_]+$/', $versionMinor)) {
            throw new \InvalidArgumentException('Invalid version format. Only numbers and underscores are allowed.');
        }

        // 핫픽스 검증 - 알파벳 1~2자만 허용
        if ($versionHotfix !== '' && !preg_match('/^[a-z]{1,2}$/', $versionHotfix)) {
            throw new \InvalidArgumentException('Invalid version hotfix format. Only 1-2 lowercase letters are allowed.');
        }

        // 테이블명 검증 - 영문자, 숫자, 언더스코어만 허용
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $tableName)) {
            throw new \InvalidArgumentException('Invalid table name format.');
        }

        return $tableName . '_v' . $versionSeason . '_' . $versionMajor . '_' . $versionMinor . $versionHotfix;
    }
    public function ensureGameResultTableExists(string $tableName): void
    {
        if (!Schema::hasTable($tableName)) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->increments('id');
                $table->integer('game_id')->comment('게임 id');
                $table->string('nickname', 100)->comment('플레이어 닉네임');
                $table->integer('matching_mode')->nullable();
                $table->integer('mmr_before')->nullable()->comment('게임 시작전 점수');
                $table->integer('mmr_after')->nullable()->comment('게임 시작후 점수');
                $table->integer('mmr_gain')->nullable()->comment('점수 변동치');
                $table->integer('mmr_cost')->comment('게임 입장료');
                $table->integer('union_rank')->nullable();
                $table->unsignedInteger('game_rank')->nullable();
                $table->integer('character_id')->comment('캐릭터 id');
                $table->integer('weapon_id')->nullable()->comment('사용무기 id');
                $table->string('tactical_skill_id')->nullable();
                $table->integer('tactical_skill_level')->nullable();
                $table->integer('player_kill_score')->comment('개인 킬수');
                $table->integer('team_kill_score')->comment('팀 총합 킬수');
                $table->integer('player_death_score')->comment('개인 데스수');
                $table->integer('player_assist_score')->comment('개인 어시스트 수');
                $table->timestamp('start_at')->comment('게임 시작시간');
                $table->integer('version_season')->comment('버전(시즌)');
                $table->integer('version_major')->comment('버전(메이저)');
                $table->integer('version_minor')->comment('버전(마이너)');
                $table->timestamp('created_at')->nullable();

                $table->unique(['game_id', 'nickname'], 'game_results_game_id_nickname_unique');

                // Summary 쿼리 최적화: matching_mode가 모든 쿼리의 첫 번째 WHERE 조건
                $table->index(['matching_mode', 'mmr_before', 'character_id'], 'idx_mode_mmr_char');
                $table->index(['matching_mode', 'character_id', 'weapon_id'], 'idx_mode_char_weapon');

                // 최적화된 인덱스 (중복 제거)
                // idx_game_results_version 삭제 - idx_gr_ver_char_rank_id의 서브셋
                // idx_gr_char_rank_mmr 삭제 - idx_game_results_character_weapon_rank의 서브셋
                // idx_gr_version_mmr 삭제 - idx_gr_version_mmr_gain_rank의 서브셋
                $table->index(['character_id', 'weapon_id', 'game_rank', 'mmr_gain'], 'idx_game_results_character_weapon_rank');
                $table->index(['version_season', 'version_major', 'version_minor', 'character_id', 'game_rank', 'id'], 'idx_gr_ver_char_rank_id');
                $table->index(['version_season', 'version_major', 'version_minor', 'weapon_id', 'character_id', 'game_rank', 'id'], 'idx_gr_ver_weapon_char_rank_id');
                $table->index(['version_season', 'version_major', 'version_minor', 'mmr_before', 'mmr_gain', 'game_rank'], 'idx_gr_version_mmr_gain_rank');
            });
        }
    }

    public function ensureGameResultTraitOrderTableExists(string $tableName): void
    {
        if (!Schema::hasTable($tableName)) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->id();
                $table->integer('game_result_id')->comment('게임 id');
                $table->integer('trait_id')->comment('스킬 id');
                $table->string('category', 10)->nullable()->comment('특성분류');
                $table->boolean('is_main')->comment('메인특성여부');
                $table->timestamp('created_at')->nullable();
                // 기존 테이블에는 ALTER 로 맨 뒤에 추가했으므로 컬럼 순서를 맞춘다.
                // (버전 간 데이터 이동 시 INSERT ... SELECT 컬럼 순서가 어긋나지 않도록)
                $table->string('trait_slot', 10)->nullable()->comment('특성 슬롯(main/sub1/sub2)');

                // (game_result_id, trait_id) 단독 인덱스는 이 인덱스의 앞부분과 같아서 두지 않는다
                $table->index(['game_result_id', 'trait_id', 'is_main'], 'idx_grt_game_result_id_trait_main');
            });
        }
    }

    /** 이번 프로세스에서 구조를 확인한 skill_builds 테이블 (수집이 게임마다 호출하므로 1번만 확인한다) */
    private static array $checkedSkillBuildTables = [];

    /**
     * 게임별 스킬 순서 (게임 1건 = 1행)
     *
     * 예전에는 레벨마다 1행씩 game_result_skill_orders 에 쌓고(게임당 ~16행, 버전당 2.3G)
     * 집계 때 여기로 접었는데, 지금은 수집할 때 바로 1행으로 저장한다.
     * 원래 skill_id 도 skill_ids 에 남겨서 슬롯 판정 규칙이 바뀌어도 다시 만들 수 있게 한다.
     */
    public function ensureGameResultSkillBuildTableExists(string $tableName): void
    {
        if (isset(self::$checkedSkillBuildTables[$tableName])) {
            return;
        }

        if (!Schema::hasTable($tableName)) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->unsignedInteger('game_result_id')->primary()->comment('게임 결과 id');
                $table->string('skill_order', 40)->comment('레벨순 스킬 슬롯 (1:T 2:Q 3:W 4:E 5:R, 6~9:변형)');
                $table->string('skill_ids', 255)->nullable()->comment('레벨순 원래 skill_id (콤마 구분)');
            });
        } else {
            // skill_orders 에서 접던 시절의 테이블: 증분 커서를 없애고 원래 id 컬럼을 붙인다
            if (!Schema::hasColumn($tableName, 'skill_ids')) {
                DB::statement("ALTER TABLE `{$tableName}` ADD COLUMN `skill_ids` VARCHAR(255) NULL COMMENT '레벨순 원래 skill_id (콤마 구분)'");
            }
            if (Schema::hasColumn($tableName, 'last_skill_order_id')) {
                DB::statement("ALTER TABLE `{$tableName}` DROP INDEX `idx_grsb_last_skill_order_id`, DROP COLUMN `last_skill_order_id`");
            }
        }

        self::$checkedSkillBuildTables[$tableName] = true;
    }

    public function ensureGameResultEquipmentOrderTableExists(string $tableName): void
    {
        if (!Schema::hasTable($tableName)) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->id();
                $table->integer('game_result_id')->comment('게임 id');
                $table->integer('equipment_id')->comment('장비 id');
                $table->integer('equipment_grade')->comment('장비등급 1-일반, 2-고급, 3-희귀, 4-영웅, 5-전설, 6-신화');
                $table->integer('order_quipment')->comment('아이템 올린 순서, 현재는 미구현');
                $table->timestamp('created_at')->nullable();

                // 최적화된 인덱스 (중복 제거)
                // idx_gre_game_result_id 삭제 - idx_gre_result_equip의 서브셋
                $table->index(['equipment_id', 'game_result_id'], 'idx_gre_equip_result');
                $table->index(['game_result_id', 'equipment_id'], 'idx_gre_result_equip');
            });
        }
    }

    public function ensureGameResultFirstEquipmentOrderTableExists(string $tableName): void
    {
        if (!Schema::hasTable($tableName)) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->id();
                $table->integer('game_result_id')->comment('게임 id');
                $table->integer('equipment_id')->comment('장비 id');
                $table->timestamp('created_at')->nullable();

                // 최적화된 인덱스 (중복 제거)
                // idx_gre_game_result_id 삭제 - idx_gre_result_equip의 서브셋
                $table->index(['equipment_id', 'game_result_id'], 'idx_gre_equip_result');
                $table->index(['game_result_id', 'equipment_id'], 'idx_gre_result_equip');
            });
        }
    }

    /**
     * 피해량 컬럼 (2027-01 추가). 테이블을 새로 만들 때도, 예전 테이블에도 같은 경로로 붙인다.
     * 컬럼은 맨 뒤에 붙어서 MariaDB 가 즉시(INSTANT) 추가한다.
     */
    private static array $columnsChecked = [];

    /**
     * 수집 중에 호출된다. 집계 쿼리가 테이블을 오래 잡고 있으면 ALTER 가 메타데이터 잠금을 기다리며
     * 뒤따르는 INSERT 까지 막으므로 5초만 기다리고, 못 붙이면 false (그 게임은 피해량 없이 저장)
     */
    public function ensureGameResultDamageColumns(string $tableName): bool
    {
        return $this->addMissingColumns($tableName, 5, [
            'damage_to_player' => fn (Blueprint $table) => $table->integer('damage_to_player')->nullable()->comment('플레이어에게 준 총 피해량'),
            'play_time' => fn (Blueprint $table) => $table->integer('play_time')->nullable()->comment('게임을 마칠 때까지의 시간(초)'),
        ]);
    }

    public function ensureSummaryDamageColumns(string $tableName): void
    {
        $this->addMissingColumns($tableName, null, [
            'avg_damage' => fn (Blueprint $table) => $table->decimal('avg_damage', 10, 1)->nullable()->comment('평균 피해량 (플레이어에게 준 피해)'),
            'avg_damage_per_min' => fn (Blueprint $table) => $table->decimal('avg_damage_per_min', 10, 1)->nullable()->comment('분당 피해량'),
        ]);
    }

    /**
     * 수집은 매분 돌므로 프로세스당 한 번만 확인한다.
     * $lockWaitSeconds 를 주면 그만큼만 잠금을 기다리고 실패 시 false, 안 주면 예외를 그대로 던진다
     */
    private function addMissingColumns(string $tableName, ?int $lockWaitSeconds, array $definitions): bool
    {
        if (isset(self::$columnsChecked[$tableName])) {
            return true;
        }
        $missing = array_diff_key($definitions, array_flip(Schema::getColumnListing($tableName)));
        if ($missing) {
            $previousWait = null;
            try {
                if ($lockWaitSeconds !== null) {
                    $previousWait = DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS v')->v;
                    DB::statement('SET SESSION lock_wait_timeout = ' . (int) $lockWaitSeconds);
                }
                Schema::table($tableName, function (Blueprint $table) use ($missing) {
                    foreach ($missing as $define) {
                        $define($table);
                    }
                });
            } catch (\Throwable $e) {
                if ($lockWaitSeconds === null) {
                    throw $e;
                }
                \Illuminate\Support\Facades\Log::warning("add columns to {$tableName} failed: " . $e->getMessage());

                return false;
            } finally {
                if ($previousWait !== null) {
                    DB::statement('SET SESSION lock_wait_timeout = ' . (int) $previousWait);
                }
            }
        }
        self::$columnsChecked[$tableName] = true;

        return true;
    }

    // ==================== Summary Tables ====================

    public function ensureGameResultSummaryTableExists(string $tableName): void
    {
        if (!Schema::hasTable($tableName)) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->id();
                $table->integer('character_id');
                $table->string('character_name');
                $table->string('weapon_type');
                $table->string('meta_tier')->nullable();
                $table->decimal('meta_score', 10, 3)->nullable();
                $table->string('min_tier');
                $table->integer('min_score');
                $table->integer('game_count');
                $table->integer('positive_game_count');
                $table->integer('negative_game_count');
                $table->decimal('game_count_percent', 10, 3);
                $table->decimal('positive_game_count_percent', 10, 3);
                $table->decimal('negative_game_count_percent', 10, 3);
                $table->integer('top1_count');
                $table->integer('top2_count');
                $table->integer('top4_count');
                $table->decimal('top1_count_percent', 10, 3);
                $table->decimal('top2_count_percent', 10, 3);
                $table->decimal('top4_count_percent', 10, 3);
                $table->decimal('endgame_win_percent', 10, 3)->nullable();
                $table->decimal('avg_mmr_gain', 10, 3);
                $table->decimal('positive_avg_mmr_gain', 10, 3);
                $table->decimal('negative_avg_mmr_gain', 10, 3);
                $table->decimal('avg_team_kill_score', 10, 3)->nullable();
                $table->unique(['character_id', 'weapon_type', 'min_tier'], 'summary_unique');
                $table->timestamps();
            });
        }

        $this->ensureSummaryDamageColumns($tableName);
    }

    public function ensureGameResultRankSummaryTableExists(string $tableName): void
    {
        if (!Schema::hasTable($tableName)) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->id();
                $table->integer('character_id')->nullable();
                $table->string('character_name')->nullable();
                $table->string('weapon_type')->nullable();
                $table->integer('game_rank')->nullable();
                $table->integer('game_rank_count')->nullable();
                $table->decimal('avg_mmr_gain', 10, 3)->nullable();
                $table->integer('positive_count')->nullable();
                $table->integer('negative_count')->nullable();
                $table->decimal('positive_avg_mmr_gain', 10, 3)->nullable();
                $table->decimal('negative_avg_mmr_gain', 10, 3)->nullable();
                $table->string('min_tier')->nullable();
                $table->integer('min_score')->nullable();
                $table->decimal('avg_team_kill_score', 10, 3)->nullable();
                $table->unique(['character_id', 'weapon_type', 'min_tier', 'game_rank'], 'rank_summary_unique');
                $table->timestamps();
            });
        }

        $this->ensureSummaryDamageColumns($tableName);
    }

    public function ensureGameResultEquipmentSummaryTableExists(string $tableName): void
    {
        if (!Schema::hasTable($tableName)) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->id();
                $table->integer('equipment_id')->nullable()->comment('장비 id');
                $table->integer('character_id')->nullable()->comment('캐릭터 id');
                $table->string('weapon_type')->nullable()->comment('무기타입');
                $table->integer('game_rank')->nullable()->comment('순위');
                $table->integer('game_rank_count')->nullable()->comment('게임 수');
                $table->integer('positive_count')->nullable()->comment('이득 게임 수');
                $table->integer('negative_count')->nullable()->comment('손실 게임 수');
                $table->decimal('avg_mmr_gain', 10, 3)->nullable()->comment('평균 점수 획득');
                $table->decimal('avg_team_kill_score', 10, 3)->nullable()->comment('평균 TK');
                $table->decimal('positive_avg_mmr_gain', 10, 3)->nullable()->comment('평균 이득 점수 획득');
                $table->decimal('negative_avg_mmr_gain', 10, 3)->nullable()->comment('평균 손실 점수 획득');
                $table->string('min_tier')->nullable();
                $table->integer('min_score')->nullable();
                $table->unique(['character_id', 'weapon_type', 'equipment_id', 'min_tier', 'game_rank'], 'equipment_summary_unique');
                $table->timestamps();
            });
        }

        $this->ensureSummaryDamageColumns($tableName);
    }

    public function ensureGameResultEquipmentMainSummaryTableExists(string $tableName): void
    {
        if (!Schema::hasTable($tableName)) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->id();
                $table->integer('equipment_id');
                $table->string('equipment_name');
                $table->string('meta_tier')->nullable();
                $table->decimal('meta_score', 10, 3)->nullable();
                $table->string('min_tier');
                $table->integer('min_score');
                $table->integer('game_count');
                $table->integer('positive_game_count');
                $table->integer('negative_game_count');
                $table->decimal('game_count_percent', 10, 3);
                $table->decimal('positive_game_count_percent', 10, 3);
                $table->decimal('negative_game_count_percent', 10, 3);
                $table->integer('top1_count');
                $table->integer('top2_count');
                $table->integer('top4_count');
                $table->decimal('top1_count_percent', 10, 3);
                $table->decimal('top2_count_percent', 10, 3);
                $table->decimal('top4_count_percent', 10, 3);
                $table->decimal('endgame_win_percent', 10, 3)->nullable();
                $table->decimal('avg_mmr_gain', 10, 3);
                $table->decimal('avg_team_kill_score', 10, 3)->nullable();
                $table->decimal('positive_avg_mmr_gain', 10, 3);
                $table->decimal('negative_avg_mmr_gain', 10, 3);
                $table->unique(['equipment_id', 'min_tier'], 'equipment_main_summary_unique');
                $table->timestamps();
            });
        }
    }

    public function ensureGameResultFirstEquipmentMainSummaryTableExists(string $tableName): void
    {
        if (!Schema::hasTable($tableName)) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->id();
                $table->integer('equipment_id');
                $table->string('equipment_name');
                $table->string('meta_tier')->nullable();
                $table->decimal('meta_score', 10, 3)->nullable();
                $table->string('min_tier');
                $table->integer('min_score');
                $table->integer('game_count');
                $table->integer('positive_game_count');
                $table->integer('negative_game_count');
                $table->decimal('game_count_percent', 10, 3);
                $table->decimal('positive_game_count_percent', 10, 3);
                $table->decimal('negative_game_count_percent', 10, 3);
                $table->integer('top1_count');
                $table->integer('top2_count');
                $table->integer('top4_count');
                $table->decimal('top1_count_percent', 10, 3);
                $table->decimal('top2_count_percent', 10, 3);
                $table->decimal('top4_count_percent', 10, 3);
                $table->decimal('endgame_win_percent', 10, 3);
                $table->decimal('avg_mmr_gain', 10, 3);
                $table->decimal('avg_team_kill_score', 10, 3)->nullable();
                $table->decimal('positive_avg_mmr_gain', 10, 3);
                $table->decimal('negative_avg_mmr_gain', 10, 3);
                $table->unique(['equipment_id', 'min_tier'], 'first_equipment_main_summary_unique');
                $table->timestamps();
            });
        }
    }

    public function ensureGameResultTacticalSkillSummaryTableExists(string $tableName): void
    {
        if (!Schema::hasTable($tableName)) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->id();
                $table->integer('tactical_skill_id')->nullable()->comment('전술스킬 id');
                $table->integer('tactical_skill_level')->nullable()->comment('전술스킬 레벨');
                $table->integer('character_id')->nullable()->comment('캐릭터 id');
                $table->string('weapon_type')->nullable()->comment('무기타입');
                $table->integer('game_rank')->nullable()->comment('순위');
                $table->integer('game_rank_count')->nullable()->comment('게임 수');
                $table->integer('positive_count')->nullable()->comment('이득 게임 수');
                $table->integer('negative_count')->nullable()->comment('손실 게임 수');
                $table->decimal('avg_mmr_gain', 10, 3)->nullable()->comment('평균 점수 획득');
                $table->decimal('avg_team_kill_score', 10, 3)->nullable()->comment('평균 TK');
                $table->decimal('positive_avg_mmr_gain', 10, 3)->nullable()->comment('평균 이득 점수 획득');
                $table->decimal('negative_avg_mmr_gain', 10, 3)->nullable()->comment('평균 손실 점수 획득');
                $table->string('min_tier')->nullable();
                $table->integer('min_score')->nullable();
                $table->unique(['character_id', 'weapon_type', 'tactical_skill_id', 'tactical_skill_level', 'min_tier', 'game_rank'], 'tactical_skill_summary_unique');
                $table->timestamps();
            });
        }

        $this->ensureSummaryDamageColumns($tableName);
    }

    public function ensureGameResultTraitSummaryTableExists(string $tableName): void
    {
        if (!Schema::hasTable($tableName)) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->id();
                $table->integer('trait_id')->nullable()->comment('특성 id');
                $table->boolean('is_main')->nullable()->comment('메인특성여부');
                $table->integer('character_id')->nullable()->comment('캐릭터 id');
                $table->string('weapon_type')->nullable()->comment('무기타입');
                $table->integer('game_rank')->nullable()->comment('순위');
                $table->integer('game_rank_count')->nullable()->comment('게임 수');
                $table->integer('positive_count')->nullable()->comment('이득 게임 수');
                $table->integer('negative_count')->nullable()->comment('손실 게임 수');
                $table->decimal('avg_mmr_gain', 10, 3)->nullable()->comment('평균 점수 획득');
                $table->decimal('avg_team_kill_score', 10, 3)->nullable()->comment('평균 TK');
                $table->decimal('positive_avg_mmr_gain', 10, 3)->nullable()->comment('평균 이득 점수 획득');
                $table->decimal('negative_avg_mmr_gain', 10, 3)->nullable()->comment('평균 손실 점수 획득');
                $table->string('min_tier')->nullable();
                $table->integer('min_score')->nullable();
                $table->unique(['character_id', 'weapon_type', 'trait_id', 'min_tier', 'game_rank'], 'trait_summary_unique');
                $table->timestamps();
            });
        }

        $this->ensureSummaryDamageColumns($tableName);
    }

    public function ensureGameResultTraitCombinationSummaryTableExists(string $tableName): void
    {
        if (!Schema::hasTable($tableName)) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->id();
                $table->integer('character_id');
                $table->string('character_name');
                $table->string('weapon_type');
                $table->string('trait_ids')->comment('정렬된 특성 ID 조합 (예: 101,205,308)');
                $table->string('min_tier');
                $table->integer('min_score');
                $table->integer('game_count');
                $table->integer('positive_game_count');
                $table->integer('negative_game_count');
                $table->decimal('game_count_percent', 10, 3)->comment('해당 캐릭터 내 픽률');
                $table->decimal('positive_game_count_percent', 10, 3);
                $table->decimal('negative_game_count_percent', 10, 3);
                $table->integer('top1_count');
                $table->integer('top2_count');
                $table->integer('top4_count');
                $table->decimal('top1_count_percent', 10, 3);
                $table->decimal('top2_count_percent', 10, 3);
                $table->decimal('top4_count_percent', 10, 3);
                $table->decimal('endgame_win_percent', 10, 3)->nullable();
                $table->decimal('avg_mmr_gain', 10, 3);
                $table->decimal('positive_avg_mmr_gain', 10, 3);
                $table->decimal('negative_avg_mmr_gain', 10, 3);
                $table->decimal('avg_team_kill_score', 10, 3)->nullable();
                $table->unique(['character_id', 'weapon_type', 'trait_ids', 'min_tier'], 'trait_combination_summary_unique');
                $table->index(['character_id', 'weapon_type'], 'trait_combination_char_weapon_idx');
                $table->timestamps();
            });
        }

        $this->ensureSummaryDamageColumns($tableName);
    }

    public function ensureGameResultSkillOrderSummaryTableExists(string $tableName): void
    {
        if (!Schema::hasTable($tableName)) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->id();
                $table->integer('character_id');
                $table->string('character_name');
                $table->string('weapon_type', 50);
                $table->unsignedTinyInteger('level_cut')->comment('몇 개를 마스터한 순서인지 (2 / 3 / 4)');
                $table->string('skill_order', 30)->comment('마스터한 순서대로의 슬롯 (1:T 2:Q 3:W 4:E, 예: 231)');
                $table->string('min_tier', 50);
                $table->integer('min_score');
                $table->integer('level_game_count')->comment('해당 개수 이상 마스터한 전체 게임 수');
                $table->integer('game_count');
                $table->integer('positive_game_count');
                $table->integer('negative_game_count');
                $table->decimal('game_count_percent', 10, 3)->comment('level_game_count 대비 비율');
                $table->decimal('positive_game_count_percent', 10, 3);
                $table->decimal('negative_game_count_percent', 10, 3);
                $table->integer('top1_count');
                $table->integer('top2_count');
                $table->integer('top4_count');
                $table->decimal('top1_count_percent', 10, 3);
                $table->decimal('top2_count_percent', 10, 3);
                $table->decimal('top4_count_percent', 10, 3);
                $table->decimal('endgame_win_percent', 10, 3)->nullable();
                $table->decimal('avg_mmr_gain', 10, 3);
                $table->decimal('positive_avg_mmr_gain', 10, 3);
                $table->decimal('negative_avg_mmr_gain', 10, 3);
                $table->decimal('avg_team_kill_score', 10, 3)->nullable();
                $table->unique(['character_id', 'weapon_type', 'level_cut', 'skill_order', 'min_tier'], 'skill_order_summary_unique');
                $table->index(['character_id', 'weapon_type', 'min_tier'], 'skill_order_char_weapon_tier_idx');
                $table->timestamps();
            });
        }

        $this->ensureSummaryDamageColumns($tableName);
    }

    public function ensureGameResultSynergySummaryTableExists(string $tableName): void
    {
        if (!Schema::hasTable($tableName)) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->id();
                $table->integer('character_id')->comment('기준 캐릭터 id');
                $table->string('character_name')->comment('기준 캐릭터 이름');
                $table->string('weapon_type')->comment('기준 캐릭터 무기타입');
                $table->integer('synergy_character_id')->comment('파트너 캐릭터 id');
                $table->string('synergy_character_name')->comment('파트너 캐릭터 이름');
                $table->string('synergy_weapon_type')->comment('파트너 캐릭터 무기타입');
                $table->decimal('synergy_score', 10, 3)->default(0)->comment('시너지 점수: 기준 캐릭터 평균 대비 추가 획득점수 (표본 수 보정)');
                $table->string('min_tier');
                $table->integer('min_score');
                $table->integer('game_count');
                $table->integer('positive_game_count');
                $table->integer('negative_game_count');
                $table->decimal('game_count_percent', 10, 3)->comment('기준 캐릭터 전체 게임 대비 비율');
                $table->decimal('positive_game_count_percent', 10, 3);
                $table->decimal('negative_game_count_percent', 10, 3);
                $table->integer('top1_count');
                $table->integer('top2_count');
                $table->integer('top4_count');
                $table->decimal('top1_count_percent', 10, 3);
                $table->decimal('top2_count_percent', 10, 3);
                $table->decimal('top4_count_percent', 10, 3);
                $table->decimal('endgame_win_percent', 10, 3)->nullable();
                $table->decimal('avg_mmr_gain', 10, 3);
                $table->decimal('positive_avg_mmr_gain', 10, 3);
                $table->decimal('negative_avg_mmr_gain', 10, 3);
                $table->decimal('avg_team_kill_score', 10, 3)->nullable();
                $table->unique(['character_id', 'weapon_type', 'synergy_character_id', 'synergy_weapon_type', 'min_tier'], 'synergy_summary_unique');
                $table->index(['character_id', 'weapon_type', 'min_tier'], 'synergy_char_weapon_tier_idx');
                $table->timestamps();
            });
        }

        // 2026-12 시너지 점수 추가. 집계는 이 테이블을 LIKE 로 복사하므로 원본에 컬럼이 있어야 한다
        if (!Schema::hasColumn($tableName, 'synergy_score')) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->decimal('synergy_score', 10, 3)->default(0)->after('synergy_weapon_type')
                    ->comment('시너지 점수: 기준 캐릭터 평균 대비 추가 획득점수 (표본 수 보정)');
            });
        }

        $this->ensureSummaryDamageColumns($tableName);
    }

    public function ensureGameResultTraitMainSummaryTableExists(string $tableName): void
    {
        if (!Schema::hasTable($tableName)) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->id();
                $table->integer('trait_id')->comment('특성 id');
                $table->string('trait_name')->comment('특성 이름');
                $table->boolean('is_main')->comment('메인 특성 여부');
                $table->string('meta_tier')->nullable()->comment('메타 티어');
                $table->decimal('meta_score', 10, 3)->nullable()->comment('메타 점수');
                $table->string('min_tier')->comment('최소 티어');
                $table->integer('min_score')->comment('최소 점수');
                $table->integer('game_count')->comment('게임 수');
                $table->integer('positive_game_count')->comment('이득 게임 수');
                $table->integer('negative_game_count')->comment('손실 게임 수');
                $table->decimal('game_count_percent', 10, 3)->comment('픽률');
                $table->decimal('positive_game_count_percent', 10, 3)->comment('이득 확률');
                $table->decimal('negative_game_count_percent', 10, 3)->comment('손실 확률');
                $table->integer('top1_count')->comment('1위 횟수');
                $table->integer('top2_count')->comment('TOP2 횟수');
                $table->integer('top4_count')->comment('TOP4 횟수');
                $table->decimal('top1_count_percent', 10, 3)->comment('승률');
                $table->decimal('top2_count_percent', 10, 3)->comment('TOP2 비율');
                $table->decimal('top4_count_percent', 10, 3)->comment('TOP4 비율');
                $table->decimal('endgame_win_percent', 10, 3)->nullable()->comment('막금구 승률');
                $table->decimal('avg_mmr_gain', 10, 3)->comment('평균 획득 점수');
                $table->decimal('avg_team_kill_score', 10, 3)->nullable()->comment('평균 TK');
                $table->decimal('positive_avg_mmr_gain', 10, 3)->comment('이득 시 평균 획득 점수');
                $table->decimal('negative_avg_mmr_gain', 10, 3)->comment('손실 시 평균 획득 점수');
                $table->unique(['trait_id', 'is_main', 'min_tier'], 'trait_main_summary_unique');
                $table->timestamps();
            });
        }
    }
}

