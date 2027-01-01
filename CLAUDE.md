# Lumia Lab V2 프로젝트 구조 분석

## 프로젝트 개요
- **프레임워크**: Laravel (PHP)
- **프로젝트 타입**: 게임 데이터 분석 웹 애플리케이션 (Lumia 게임 관련)

## 데이터베이스 구조

### 주요 테이블

#### 1. 게임 결과 관련
- **game_results**: 게임 결과 메인 테이블
  - 게임 ID, 유저 ID, MMR 정보 (시작전/후/변동치/입장료)
  - 캐릭터 ID, 무기 ID
  - 킬/데스/어시스트 점수
  - 게임 시작 시간, 버전 정보

- **game_result_skill_builds**: 스킬 찍은 순서 (게임별 1행. 예전 `game_result_skill_orders` 는 레벨마다 1행이라 폐지)
- **game_result_trait_orders**: 특성 정보 (메인/서브)
- **game_result_equipment_orders**: 장비 아이템 순서
- **game_result_first_equipment_orders**: 첫 장비 아이템 정보

#### 2. 게임 데이터 관련
- **characters**: 캐릭터 정보
  - HP, MP, 공격력, 방어력 등 스탯
  - 레벨별 증가치
  - 공격속도, 이동속도, 시야 범위

- **equipments**: 장비 아이템 정보
  - 아이템 타입, 등급
  - 각종 스탯 효과 (공격력, 방어력, 스킬 증폭 등)
  - 특수 효과 (생명력 흡수, 치명타, 쿨다운 감소 등)

- **traits**: 특성 정보
- **tactical_skills**: 전술 스킬 정보
- **character_skills**: 캐릭터 스킬 이름/설명 (id = 전적의 skill_id, `character_id`, `slot`)
  - 공식 API 에 스킬 테이블이 없어 l10n 언어 데이터(`Skill/Group/Name|Desc/{skillId}`)에서 가져온다
  - `php artisan fetch:character-skills` (매일 04:35 자동, `/api/skill` 도 같은 동작)

#### 3. 통계/요약 테이블
- **game_results_summary**: 게임 결과 요약
- **game_results_rank_summary**: 랭크별 요약
- **game_results_equipment_summary**: 장비별 요약
- **game_results_equipment_main_summary**: 메인 장비 요약
- **game_results_tactical_skill_summary**: 전술 스킬 요약
- **game_results_trait_summary**: 특성 요약 (개별 특성)
- **game_results_trait_combination_summary**: 특성 조합 요약 (캐릭터별 특성 조합 통계)
- **game_results_first_equipment_main_summary**: 첫 장비 메인 요약

#### 4. 기타
- **users**: 사용자 정보
- **version_history**: 버전 이력
- **rank_ranges**: 랭크 범위 정보
- **job_status**: 작업 상태

## 모델 구조
- **DynamicModel**: 커스텀 베이스 모델
- 각 테이블별 Eloquent 모델 존재
- GameResult 모델이 메인 모델로 사용됨

## 라우팅 구조

### Web 라우트
- `/` , `/main`: 메인 페이지 (MainController)
- `/equipment`: 장비 페이지 (EquipmentController)
- `/equipment-first`: 첫 장비 페이지 (EquipmentFirstController)
- `/detail/{types}`: 상세 페이지

### API 라우트
- `/api/character`: 캐릭터 정보 조회
- `/api/equipment`: 장비 정보 조회
- `/api/item`: 아이템 정보 조회
- `/api/skill`: 스킬 정보 조회
- `/api/trait`: 특성 정보 조회

## 주요 기능
1. 게임 결과 데이터 수집 및 저장
2. 캐릭터/장비/스킬 등 게임 데이터 관리
3. 게임 통계 분석 및 요약
4. MMR 변동 추적
5. 버전별 데이터 관리

## Filament 관리자 패널
- **버전**: Filament 4 (v4.x)
- **중요**: Filament 4 사용 중! v3 문법 사용 금지

### Filament 4 주요 변경사항
1. **Form → Schema**: `Form` 대신 `Schema` 사용
   - `form(Form $form)` → `form(Schema $schema)`
   - `$form->schema([])` → `$schema->components([])`

2. **Actions 네임스페이스**:
   - `Filament\Tables\Actions\*` → `Filament\Actions\*`
   - `->actions([])` → `->recordActions([])`
   - `->bulkActions([])` → `->toolbarActions([])`

3. **Icon 속성 타입**:
   - `protected static ?string $navigationIcon` → `protected static string|BackedEnum|null $navigationIcon`
   - Heroicon enum 사용: `Heroicon::OutlineUser` 등

4. **Get/Set 유틸리티**:
   - `Forms\Get` → `Schemas\Components\Utilities\Get`
   - `Forms\Set` → `Schemas\Components\Utilities\Set`
   - 클로저 내에서 타입 힌트 필수

5. **Section 컴포넌트**:
   - Schema 내부에서는 Section 사용 불가, 평면적인 컴포넌트 구조 사용

### 관리 페이지 구조
- Characters (캐릭터 관리)
- Equipment (장비 관리)
- VersionHistories (버전 관리)
  - PatchNotesRelationManager (패치노트 관계 매니저)

## 반응형 웹 디자인 (Responsive Web Design)

### 주요 브레이크포인트
- **모바일**: 599px 이하 (일반 스마트폰)
- **태블릿**: 600px ~ 1024px (갤럭시 폴드, 아이패드 등)
- **PC/데스크톱**: 1025px 이상

### 프론트엔드 작업 시 필수 체크사항
**중요**: 프론트엔드 관련 작업(CSS, HTML, UI 변경 등)을 할 때는 반드시 다음 세 가지 환경을 모두 고려해야 합니다:

1. **모바일 환경 (599px 이하)**
   - 햄버거 메뉴 표시 여부
   - 테이블 가로스크롤 작동
   - `hide-on-mobile` 클래스 적용 확인 (599px 이하)
   - 터치 인터랙션 (툴팁, 버튼 등)
   - 좁은 화면에서의 레이아웃
   - 일반 스마트폰 최적화

2. **태블릿 환경 (600px ~ 1024px)**
   - 햄버거 메뉴 표시 여부
   - 테이블 레이아웃
   - `hide-on-tablet` 클래스 적용 확인 (1024px 이하)
   - 중간 크기 화면에서의 레이아웃
   - 갤럭시 폴드, 아이패드 등 폴더블/태블릿 최적화

3. **PC/데스크톱 환경 (1025px 이상)**
   - 일반 네비게이션 메뉴 표시
   - 햄버거 메뉴 숨김 처리
   - 전체 테이블 컬럼 표시
   - 넓은 화면에서의 레이아웃

### 프론트엔드 수정 시 체크리스트
- [ ] 모바일에서 정상 작동하는가?
- [ ] 태블릿에서 정상 작동하는가?
- [ ] PC에서 정상 작동하는가?
- [ ] 각 환경에서 숨겨져야 할 요소들이 제대로 숨겨지는가?
- [ ] 각 환경에서 보여져야 할 요소들이 제대로 보이는가?
- [ ] 가로스크롤이 필요한 경우 올바르게 작동하는가?

## 제약사항
1. **터미널 명령어 실행 제한**: 모든 터미널 명령어는 사용자에게 먼저 요청하여 확인 받아야 함
2. **Filament 버전 주의**: 반드시 Filament 4 문법 사용
3. **반응형 디자인 필수**: 프론트엔드 작업 시 모바일/태블릿/PC 환경 모두 체크 필수
4. **파일 수정 시 자동 stage**: 파일을 생성하거나 수정한 직후 반드시 `git add <파일경로>`로 해당 파일을 stage해야 함

## 스케줄러 설정 (app/Console/Kernel.php)

### 명령어 실행 주기
| 명령어 | 실행 주기 | 실행 시간 | 설명 |
|--------|-----------|-----------|------|
| `fetch:game-results` | 매분 | - | 게임 결과 수집 |
| `update:game-results-summary` | 1시간마다 | 매시 0분 | 메인페이지 데이터 |
| `update:game-results-tactical-skill-summary` | 2시간마다 | 짝수시 10분 | 전술스킬 데이터 |
| `update:game-results-equipment-main-summary` | 2시간마다 | 짝수시 20분 | 장비 메인 데이터 |
| `update:game-results-first-equipment-main-summary` | 2시간마다 | 짝수시 30분 | 초반 장비 데이터 |
| `update:game-results-rank-summary` | 2시간마다 | 짝수시 40분 | 캐릭터별/순위별 데이터 |
| `update:game-results-trait-summary` | 2시간마다 | 짝수시 50분 | 캐릭터별/특성/순위별 데이터 |
| `update:game-results-equipment-summary` | 2시간마다 | 홀수시 10분 | 캐릭터별/장비별 데이터 |
| `update:game-result-trait-combination-summary` | 2시간마다 | 홀수시 30분 | 캐릭터별/특성조합별 데이터 |
| `update:game-results-skill-order-summary` | 2시간마다 | 홀수시 40분 | 캐릭터별/스킬 마스터 순서별 데이터 |
| `fetch:character-skills` | 매일 | 04:35 | 캐릭터 스킬 이름/설명 (l10n) |

**수집이 멈췄을 때**: `fetch:game-results` 는 빈 게임 번호를 만나면 `ER_SEARCH_GAME_NUMBER`(기본 5)개까지만 더 찾고 멈춘다.
그보다 긴 구간이 비면 `php artisan fetch:find-next-game` 으로 데이터가 있는 다음 번호를 찾아 `job_status` 위치를 옮긴다
(`--from`, `--max=3000`, `--apply` 는 확인 없이 적용. 200/404 외 응답은 재시도 후 중단해 게임을 건너뛰지 않는다)

**중요**: 모든 명령어는 최소 10분 이상 간격을 두고 실행되도록 설정. `withoutOverlapping()` 및 `runInBackground()` 옵션 사용.

집계 명령어는 인자 없이 실행하면 **최신 버전(핫픽스 포함)** 을 대상으로 한다.
스케줄러가 인자 없이 돌므로 새 버전이 나오면 자동으로 따라간다.
특정 버전만 다시 집계하려면 `php artisan update:game-results-summary 12 2 0 b` 처럼 인자를 준다.

### 서버 운영 제약

- **스케줄러는 반드시 `www-data` 로 실행해야 한다.** 운영 서버 크론탭:
  ```
  * * * * * cd /var/www/lumia-lab-v2 && sudo -u www-data php artisan schedule:run >> /dev/null 2>&1
  ```
  `koprad1` 등 다른 계정으로 돌리면 매일 자정에 생기는 로그 파일이 그 계정 소유가 되고,
  php-fpm(`www-data`)이 로그를 쓰지 못해 **예외가 fatal 로 번지면서 사이트 전체가 500** 이 된다.
  (Monolog StreamHandler 가 로그 기록 실패 시 그대로 죽는다)
- 크론탭은 저장소가 관리하지 않으므로 서버 재구축 시 위 형태로 직접 등록해야 한다.
- 배포는 `composer install` 을 쓴다. `composer update` 를 쓰면 서버의 `composer.lock` 이 바뀌어
  이후 모든 `git pull` 이 "local changes would be overwritten" 으로 abort 되고 배포가 조용히 멈춘다.

## 사이트 운영 설정 (관리자 화면)

기본 버전/기본 티어는 **.env 가 아니라 관리자 → 사이트 설정**에서 조절한다.
`settings` 테이블(key-value)에 저장되며, 값이 없으면 `config('erDev.*')`(=.env)로 폴백한다.

| 설정 | 키 | 설명 |
|------|-----|------|
| 버전 선택 방식 | `default_version_mode` | `auto`(기본) / `manual` |
| 수동 지정 버전 | `default_version` | 수동 모드에서만 사용 |
| 승격 대기 시간 | `default_version_delay_hours` | 기본 24시간 |
| 캐릭터 페이지 기본 티어 | `default_tier` | |
| 메인 페이지 기준 티어 | `main_page_tier` | |

- **자동 모드**: "등장한 지 N시간(기본 24시간) 지난 버전 중 가장 최신"이 기본 버전이 된다.
  새 버전이 나오자마자 기본값이 되면 표본이 거의 없어 화면이 비어 보이기 때문.
- **조회는 헬퍼로**: `default_version()` / `default_tier()` / `main_page_tier()`
  (`config('erDev.defaultVersion')` 등 직접 호출은 전부 이 헬퍼로 대체됨)
- `SettingService` / `Setting` 모델. 저장 시 캐시 자동 무효화, 자동 계산값은 5분 캐시

## 최근 변경사항 (2025-11-28)

### 1. 특성 조합 통계 기능 추가
- **테이블**: `game_results_trait_combination_summary`
- **모델**: `GameResultTraitCombinationSummary`
- **서비스**: `GameResultTraitCombinationSummaryService`
- **명령어**: `update:game-result-trait-combination-summary`
- **API**: `/api/detail/{types}/trait-combinations`
- **특징**: 캐릭터별 선택한 특성 조합에 따른 통계 (GROUP_CONCAT으로 trait_ids 정렬 저장)

### 2. 상세페이지 특성 통계 UI 개선
- 특성 조합 통계 + 특성 개별 통계를 탭 메뉴로 통합
- 기본 탭: 특성 조합 통계 (상위 12개만 표시)
- 두 번째 탭: 특성 개별 통계 (전체 표시, 스크롤 영역 max-height: 500px)
- 아이콘 정렬: 메인 그룹(메인 특성과 같은 카테고리) 먼저, 그 안에서 메인 → 서브1 → 서브2
  - 결과: 메인 / (메인그룹)서브1 / (메인그룹)서브2 / (서브그룹)서브1 / (서브그룹)서브2
- 메인 특성: 큰 아이콘 (44px) + 금색 테두리
- 서브 특성: 작은 아이콘 (32px)
- 모바일에서도 평균획득점수 표시

### 3. 게임 결과 저장 시 null 처리
- `mmr_before`가 null이면 0으로 저장
- `mmr_after`가 null이면 `mmr_before + mmr_gain`으로 계산하여 저장
- 위치: `GameResultService::storeGameResult()`

### 4. 인덱스 최적화
- `game_result_trait_orders` 테이블에 인덱스 추가
  - `trait_orders_game_result_id_idx` (game_result_id)
  - `trait_orders_game_result_trait_idx` (game_result_id, trait_id)
- 버전별 테이블에도 동일 인덱스 적용 (`idx_grt_game_result_trait`)
  - → 2026-10-18 삭제. `idx_grt_game_result_id_trait_main (game_result_id, trait_id, is_main)` 의 앞부분과 같아 중복 (버전당 약 0.4G)

### 5. 버그 수정
- 특성 조합 통계 `positive_avg_mmr_gain`, `negative_avg_mmr_gain` 0으로 저장되는 버그
  - 원인: SQL alias와 PHP 변수명 불일치 (`avg_positive_mmr_gain` vs `positive_avg_mmr_gain`)
  - 수정: `GameResultService::getGameResultByTraitCombination()` 내 변수명 수정

## 최근 변경사항 (2026-08-21)

### 1. 버전 핫픽스 알파벳 수기 관리 + 통계 분리
- 공식 API에 없는 핫픽스 알파벳(12.2.0b)을 관리자에서 직접 입력
- **컬럼**: `version_histories.version_hotfix` (nullable, 2자)
- **핫픽스는 별도 통계다.** 버전 키에 알파벳이 포함되고, 그대로 테이블 접미사가 된다
  - `12.2.0` -> `game_results_v12_2_0` / `12.2.0b` -> `game_results_v12_2_0b`
  - 전적/요약 테이블 전부 동일하게 분리됨
- **버전 필터 배열이 전 구간의 운반체**: `version_season/major/minor/hotfix` 4개를 묶어서
  `VersionedGameTableManager::getTableName()` 까지 그대로 흘려보낸다
  - `$filters` 를 `where()` 에 넘기기 전 `unset()` 할 때 `version_hotfix` 도 반드시 같이 제거
- **파싱**: `parse_version_key('12.2.0b')` 헬퍼 (형식/범위 검증 + 폴백 포함)
  - 반환: `version_season/major/minor/hotfix`, `key`(12.2.0b), `cache_key`(12_2_0b)
  - 컨트롤러의 `explode('.', $version)` 는 전부 이 헬퍼로 대체됨
- **수집**: ER API가 핫픽스를 안 주므로 `GameResultService::resolveVersionHotfix()` 가
  게임 시작 시각(`startDtm`)을 `version_histories.start_date` 와 대조해 판정
- **집계 명령어**: `update:game-results-summary {season?} {major?} {minor?} {hotfix?}`
  - 인자 없이 실행하면 최신 버전(핫픽스 포함)이 대상. 스케줄러는 인자 없이 돌므로 자동 추종
  - 인자를 일부만 주면 핫픽스는 폴백하지 않는다 (다른 버전을 덮어쓰지 않도록)
- **기존 데이터 분리**: `php artisan versions:split-hotfix [--dry-run]`
  - 핫픽스 등록 전에 기본 테이블에 쌓인 데이터를 시작 시각 기준으로 옮긴다. 반복 실행 안전
  - `INSERT ... SELECT` 는 컬럼명을 명시한다 (ALTER로 추가된 컬럼 때문에 순서가 다를 수 있음)
- **기본 표시 버전**: 관리자 → 사이트 설정에서 관리 (자동 모드면 24시간 뒤 자동 승격)

### 2. 특성 그룹(메인/서브1/서브2) 관리
- 그룹 역시 공식 API에 없어 수기 관리하며, **패치마다 바뀔 수 있음**
- **마스터**: `traits.trait_group` (main/sub1/sub2) — 현재 그룹. 관리자 특성 폼에서 지정
  - `is_main`은 `trait_group`에서 서버가 파생시킨다 (두 값이 어긋나지 않도록)
- **이력**: `trait_version_groups` — 바뀐 특성만 기록. 조회 시 "대상 버전 이하 최근 기록", 없으면 마스터 값
- **서비스**: `TraitGroupService::getGroupMap($versionFilters)` → `[trait_id => group]`
- **전적**: `game_result_trait_orders.trait_slot` — 수집 시점의 슬롯을 기록
  - `traitFirstCore` → `main`, `traitFirstSub` → `sub1`, `traitSecondSub` → `sub2`
  - 버전별 테이블에도 동일 컬럼 (`VersionedGameTableManager`)
- **화면**: 특성 통계 페이지 타입 필터(전체/메인/서브 전체/서브1/서브2), 캐릭터 상세 그룹 필터
- **조합 아이콘 정렬**: 카테고리(메인 그룹 우선) → 그룹(메인/서브1/서브2) 2단 정렬

### 3. TOP4 상세 지표 (관리자 전용)

- **화면**: 관리자 → TOP4 지표 (`/admin/top-rank-stats`)
- **API**: `GET /api/admin/top-rank-stats`, `/options`
- 캐릭터 x 무기 x (특성 | 아이템 | 전술스킬) 단위로,
  **TOP4(1~4위)** 와 **전체(1~8위)** 지표를 나란히 보여준다
  (게임수 / 평균획득점수 / 평균TK / 이득률·점수 / 손실률·점수 + TOP4율)
  - **캐릭터 필터가 없으면 항목 단위로 전 캐릭터를 합친 평균**, 캐릭터를 고르면 그 캐릭터의 무기별 행 (2026-11-23)
    무기군만 고르면 그 무기군을 쓰는 캐릭터 전체 합산. 응답 `meta.per_character` 로 캐릭터/무기 열 표시 여부를 정한다
  - **주 사용 캐릭터** (전 캐릭터 합산일 때만): 게임수가 아니라 **캐릭터 사용률** 순
    - 사용률 = 그 캐릭터·무기가 이 항목을 쓴 게임수 / 그 캐릭터·무기의 전체 게임수 (분모는 같은 버전·티어의 `game_results_rank_summary`)
    - 표본이 적으면 튀므로 캐릭터별 최소 게임수 필터(기본 10). 상위 10명을 내려주고 화면은 3명 + 더보기
    - 별도로 만들었던 "장비 지표" 페이지는 이 기능으로 합치고 삭제했다
- **집계 테이블을 새로 만들지 않는다.** 기존 요약 테이블이 이미
  `character_id + weapon_type + 항목 + game_rank` 단위라, 순위 8행을 1행으로 접기만 하면 된다
  - 측정: 특성 502ms / 아이템 960ms(콜드) → 워밍 후 199ms, 캐릭터 필터 시 2ms
  - `GROUP BY` 는 **항목 우선** 순서가 인덱스 순서보다 3배 빠르다 (측정으로 확인)
  - 관리자 전용이라 호출이 드물어 10분 캐시만 붙였다
- **서비스**: `TopRankStatService` (조건부 집계로 TOP4/전체를 한 쿼리에 계산)

### 4. 전체 지표 변동 (관리자 전용)

- **화면**: 관리자 → 전체 지표 변동 (`/admin/version-comparison`)
- **API**: `GET /api/admin/version-comparison`, `/options`
- 메인 페이지의 패치 비교(`PatchComparisonService`)는 **패치노트에 언급된 캐릭터만** 보여준다.
  여기서는 두 버전의 `game_results_summary` 를 통째로 맞춰서 **모든 캐릭터**를 비교한다
  (직접 패치가 없는데 움직인 캐릭터 = 간접 버프/너프 확인용)
- 지표: 메타점수 / 픽률 / 승률 / TOP2율 / TOP4율 / 평균획득 / 평균TK / 게임수 (현재값 + 변동값)
- **집계 테이블을 새로 만들지 않는다.** 티어 하나 기준이면 행이 수백 개라 PHP 에서 맞춘다
  - 필터: 버전 2개, 티어, 집계 단위(캐릭터+무기 / 캐릭터 합산), 캐릭터, 무기군,
    태그(`character_weapon_character_tag`), 패치 여부 토글, 티어 점수 상승/하락 토글, 최소 게임수
  - 캐릭터 합산은 **게임수 가중평균** (픽률·게임수만 합계, meta_score 는 근사치)
  - 버전별 테이블은 만들어진 시점에 따라 컬럼이 다르므로(`avg_team_kill_score` 는 2025-10 추가)
    `Schema::getColumnListing()` 으로 확인 후 없는 컬럼은 NULL 로 채운다
  - 관리자 전용이라 10분 캐시
- **서비스**: `VersionComparisonService`

## 최근 변경사항 (2026-09-11)

### 1. 스킬 순서 통계 (→ 2026-10-16 "마스터 순서"로 변경)
- **화면**: 캐릭터 상세 → 순위 통계 탭 옆 "스킬 순서" 탭 (탭 클릭 시 로드).
  "2개 마스터 / 3개 마스터 / 4개 마스터" 탭, 각 탭은 사용수 상위 10개 (예: Q › W › T)
  - 처음엔 9/13/20레벨까지의 레벨 단위 순서였는데, 1레벨 차이로 갈라져 의미가 없어서 마스터 순서로 바꿨다
- **마스터 판정** (`GameResultSkillOrderSummaryService::masteredSlots()`)
  - 마스터 = Q/W/E 5레벨, T 2레벨. R 은 6/11/16 고정이라 제외. 변형 슬롯(6~9)은 원래 키에 합산
  - **캐릭터마다 마스터 기준이 다르다** → `detectMasterLevels()` 가 만렙 게임에서 키별 포인트 수를 보고 자동으로 정한다
    - 마스터 레벨 자체가 다른 캐릭터: 띠아 W 3 / T 4, 블레어 W 2, 셀린 Q 4 / T 1 등
    - 시작할 때 자동으로 찍히는 스킬(`Character.strUsePointLearnStartSkill`, 아드리아나 E 등 11명)은
      그 1포인트가 전적의 스킬 순서·최종 스킬 레벨 양쪽에서 빠져 있어 기록상 4가 최대다 (만렙도 19포인트)
    - 판정: 20 → 19 → 18 포인트 순으로, 게임 10건 이상 + 같은 조합 80% 이상 + 더 긴 길이의 게임이 5% 이하일 때 채택.
      못 찾으면 기본값. 집계 로그에 캐릭터별 결과가 `[T2 Q5 W5 E4]` 형태로 찍힌다
  - N개 탭 = 실제로 N개 이상 마스터한 게임만, 앞의 N개 순서로 묶는다 (중간 탈락 게임도 2개 탭에는 남는다)
  - 랭크 표본 45명 기준: 2개 44명 / 3개 32명 / 4개 4명. 4개는 Q/W/E/T 17포인트 + R 3 = 만렙이라 표본이 매우 적다
  - 요약 테이블에는 `level_cut` = 마스터 개수(2/3/4), `skill_order` = 슬롯 N자리(`231` = Q W T)로 저장한다
- **API**: `GET /api/detail/{types}/skill-orders`
- **명령어**: `update:game-results-skill-order-summary {season?} {major?} {minor?} {hotfix?}`
- **서비스**: `GameResultSkillOrderSummaryService`
- **슬롯 표기**: `skill_id` 백의 자리가 슬롯이다 (`1033200` → 2). `skill_builds` 에는 이 원래 슬롯 숫자를 저장한다
  - 대부분 `1:T(패시브) 2:Q 3:W 4:E 5:R` 이지만 **캐릭터마다 다르다** → 집계 시 `slotKeyMap()` 으로 키로 바꾼다
    - `character_skills`(l10n 스킬 이름)에서 슬롯 순으로 첫 번째 = T, 이후 이름이 다른 스킬 4개 = Q/W/E/R
    - 띠아: 1·4·5·6·7 = T·Q·W·E·R / 제니: 6·7·8 은 Q·W·E 와 이름이 같아 변형으로 합산
    - 블레어 시프트 러시, 실비아 바이크 스킬, 알렉스 변신 스킬, 카티야 스캔, 펜리르 발악 종료 같은 별도 스킬은 순서에서 뺀다
      (알렉스·실비아는 포인트가 별도 스킬로 나뉘어 3개 이상 마스터가 거의 안 잡힌다)
    - `fetch:character-skills` 를 돌리기 전이거나 정보가 없으면 기본 매핑 (6~9 → Q/W/E/R 변형).
      단 6~9번 슬롯을 쓰는 캐릭터는 기본 매핑이면 키가 어긋나므로(띠아가 E›T›W›Q 로 보였던 원인) 집계에서 제외한다.
      로그에 `skill slot map fallback` 경고가 찍힌다
    - **배포 순서**: `fetch:character-skills` → `update:game-results-skill-order-summary`.
      상세 API 는 30분 캐시라 재집계 직후 바로 안 바뀌면 캐시 만료를 기다리거나 비운다
  - 같은 슬롯의 변형 id(`1055220` 등)는 같은 키로 묶는다
  - 숫자로 저장하는 이유: 대소문자 구분 없는 콜레이션에서 유니크 키 충돌을 피하기 위해
- **2단계 구조**
  1. `game_result_skill_builds_v*` : 게임 1건 = 1행. **수집할 때 바로 저장** (2026-10-18 변경)
     - `skill_order` = 슬롯 숫자 문자열, `skill_ids` = 원래 skill_id 콤마 목록 (슬롯 규칙이 바뀌면 여기서 다시 만든다)
     - 예전에는 `game_result_skill_orders_v*` 에 레벨마다 1행(게임당 ~16행, 버전당 2.3G)을 쌓고
       집계 때 접었는데, 디스크가 가득 차 DB 가 죽은 뒤(2026-10-18) 원본 저장을 없앴다
     - 남아 있는 skill_orders 는 `php artisan skill-builds:migrate-orders [버전...] [--drop]` 으로 옮긴다
       (덮어쓰기라 반복 실행 안전, 게임 수가 맞을 때만 `--drop` 이 테이블을 지운다)
  2. `game_results_skill_order_summary_v*` : 캐릭터 x 무기 x 마스터 개수(2/3/4) x 순서 x 티어, **사용수 상위 10개만** 저장 (화면도 10개만 표시, 더보기 없음)
     - 티어마다 다시 조회하지 않고 점수 구간(band)별로 캐릭터당 1번 조회 후 PHP 에서 판정·누적
     - 캐릭터 단위로 삭제/삽입하므로 집계 중에도 화면이 비지 않는다
     - 무기 전체로 조회하면 같은 순서를 무기 간에 합쳐서(게임수 가중) 다시 상위 10개를 고른다
- **집계 기준**: 탭마다 N개 이상 마스터한 게임만 포함 (`level_game_count` = 그 모수, 픽률의 분모)
  - 개수가 늘수록 오래 생존한 게임만 남아 성적이 높게 나온다 (화면 안내 문구는 두지 않는다)
- **반응형**: 최대 4칸 + 화살표라 모든 화면에서 한 줄. 1024px 이하 18px, 599px 이하 16px 칸.
  모바일은 탭 3개를 가로 폭에 꽉 채운다

### 무기군 패치노트 (2026-11-27)
- 패치노트 구분이 `캐릭터`인데 **캐릭터 없이 무기군만** 저장하면 그 무기군 캐릭터 전체에 적용되는 노트다 (1행으로 저장, 수정/삭제도 1건)
- 읽는 쪽에서 캐릭터별로 펼친다: `PatchNoteWeaponGroupService::expand()`
  - 메인 패치 비교·연속 버프/너프(`PatchComparisonService`), 관리자 전체 지표 변동(`VersionComparisonService`), 캐릭터 상세 패치 이력
- 캐릭터별 사용 무기군은 버전별 `game_results_summary` 에 실제로 집계된 (캐릭터, 무기군) 조합이다.
  그 버전 표본이 없으면 이전 버전을 최대 5개까지 거슬러 본다. `All`(무기 구분 없는 캐릭터)은 제외. 10분 캐시
- 관리자 입력 화면은 캐릭터를 고르면 그 캐릭터의 무기군만 선택지로 보여준다 (`GET /api/admin/version-histories/{id}/character-weapons`)

## 최근 변경사항 (2026-12-31)

### 1. 메타점수 식 개편 (`GameResultService::getMetaDataNew`)
- 전제가 되는 랭크 점수 규칙(순위점수/킬당점수/입장료): `docs/er-rank-point-rules.md`
- **메타점수 = 성능 + 픽률**, 티어 경계(5/3/1/-1/-3/-5)는 그대로
- **성능 = (평균획득 − 티어 평균) × n/(n+k)**, 단위는 판당 RP, × 1.5 (`META_PERFORMANCE_SCALE`), 저픽률이면 장인 보정
  - 평균획득(입장료 제외)에 순위점수와 순위 배율이 붙은 킬점수가 다 들어 있다.
    TOP2/TOP4/막금구 같은 순위율 항은 같은 것을 두 번 세므로 넣지 않는다
  - 로그 압축도 없앴다. 판당 +4 는 +2 보다 정확히 2배 잘 오르는데, 로그는 0 근처(잡음)를 키우고 상위권을 눌러 OP 가 안 나왔다
  - 이득확률 항도 검토했지만 평균획득과 상관 0.86~0.88 이고, 평균획득으로 설명 안 되는 안정성은 잡음 수준(실제 편차 0%p)이라 넣지 않았다
  - 입장료가 커져도(상위 티어) 매 판 고정으로 빠지므로 캐릭터 간 기대 RP 순서는 바뀌지 않는다. 바뀌는 건 손익분기 순위(6400+ 는 4위부터 손해)뿐
  - 기준점은 그 티어의 실제 평균(게임수 가중, `getMetaScoreBaseline`). 예전엔 픽률 기준 1% 가 실제 평균(1/조합 수 ≈ 0.84%)보다 높아 대부분이 감점부터 받았다
  - **표본 축소** `n/(n+k)`: k = 판당 분산 / 조합 간 실제 분산 (메테오라이트+ 약 720판). 판당 분산은 쿼리의 `sum_sq_mmr_gain`
  - **장인 보정**: 픽률이 기준(1/조합 수)보다 낮으면 **플러스 성능만** `(픽률/기준)^2` 배로 줄인다 (`META_SELECTION_DAMP_POWER`). 마이너스는 그대로
    - 같은 플레이어의 다른 캐릭터 성적으로 재 보니(기준 픽률 근처 조합 = 0) 픽률 10배 낮을 때 약 2.8점 부풀려짐 (13.3/13.4). 원챔이 아니라 고MMR 플레이어가 비주류를 고르는 효과
    - 빼는 방식(10배당 1점)은 자히르/피오라처럼 평균획득이 아주 높은 저픽 조합이 그대로 1티어에 남았고, `0.3 + 0.7×비율` 도 고티어 1티어의 절반이 저픽이라 제곱으로 바꿨다
    - 아주 예전 방식(성능 점수 전체 × 0.3~1)은 약한 비주류까지 덜 약하게 만들었다
- **픽률 = `log10(픽률/기준) × 5.9`, ±5** (`META_PICK_RATE_SCALE`). 예전 식과 같은 비중. 4.5/±3 으로 줄였더니 체감 티어리스트와 덜 맞았다
- **장비 메타점수도 같은 식** (`getEquipmentMetaDataNew` → `getMetaDataNew`)
  - 픽률은 기준(1/장비 수) 대비 비율이라 예전 `/5` 정규화는 없앴다. 부위별 전설 장비는 부위마다 기준값을 따로 계산
  - 장비는 평균획득 차이가 캐릭터보다 훨씬 크다(같은 부위 실제 편차 약 7~8점, 캐릭터는 약 2점. 살아남아서 산 장비인지, 누가 쓰는지가 섞임).
    그래서 성능 배율을 `1.5 × 2.0 / 그룹 실제 편차`(`gainSpread`)로 맞춰 캐릭터와 같은 비율로 티어가 나뉘게 한다
  - 장인 보정은 적용하지 않는다. 캐릭터에서만 쟀고, 비주류 장비/특성은 상황용이라 덜 쓰일 뿐이며 픽률 항에서 이미 감점된다.
    편차가 작은 그룹(특성)은 성능 배율이 커서 RP 단위 보정값이 부풀려지기도 했다 (평균 성적인 후방 보급이 RIP)
- **특성 메타점수도 같은 식** (`getTraitMetaData` → `getSpreadScaledMetaData`, 장비와 공용). 메인/서브를 각각 한 그룹으로 기준값과 OP/RIP 울타리를 계산.
  픽률은 기준(1/특성 수) 대비 비율이라 예전 `/3` 정규화는 없앴다
- **OP / RIP 는 이상치에만** (`applyOutlierTiers`): 점수 ±5 를 넘고 **Tukey 울타리(Q3 + 1.5×IQR / Q1 − 1.5×IQR)** 까지 넘어야 OP/RIP.
  못 넘으면 1티어 / 5티어. 그룹(티어 버킷, 장비 종류·부위) 단위로 판정 (`META_OUTLIER_IQR`)
  - 13.3 메테오라이트+ OP 는 로지 권총 하나 → 13.4 에서 실제로 하향됐다
- 결과 (13.4): 메테오라이트+ 캐릭터 OP 1 / 1티어 12 / 2티어 20 / 3티어 45 / 4티어 23 / 5티어 16 / RIP 2, 다이아+ OP 2 / RIP 3
- 지표 추이 스냅샷: 13.4 는 `snapshot:backfill-daily 13.4.0` 으로 새 식으로 다시 만들었다. 13.3 이하는 예전 식

### 2. 시너지 점수 (`GameResultService::getSynergyScores`)
- 시너지 점수 = 두 캐릭터가 같은 팀일 때 평균획득 − (현재 캐릭터 평균 + 대상 캐릭터 평균) / 2, 메타점수와 같은 축소 추정 적용
  - **현재 캐릭터 50% / 대상 캐릭터 50%** 라 A 에서 본 B 와 B 에서 본 A 의 점수가 같다 (13.4 메테오라이트+ 13,702쌍 차이 0)
  - 같은 팀 평균획득은 양방향 행(A 의 획득, B 의 획득)을 합쳐 계산. 티어 필터가 gr1 쪽에만 걸려 방향마다 판수가 조금 달라서다
  - 각 캐릭터 평균은 같은 집계의 파트너 행 가중평균 (팀원 2명이라 게임이 두 번씩 들어가 그대로 평균이 됨)
- 컬럼 `game_results_synergy_summary_v*.synergy_score` (없으면 `ensureGameResultSynergySummaryTableExists` 가 추가)
- 상세 페이지 시너지 표: 점수순 정렬 + 순위 / 시너지 열

### 알려진 이슈
- `InfoController::getTraits()` (`/api/trait`), `getItems()` (`/api/item`)가 `getCharacters()` 복사본 상태라 `v2/data/Character`를 호출해 `characters` 테이블에 upsert한다. `traits` 테이블은 갱신되지 않음

## 최근 변경사항 (2027-01-01)

### 피해량 지표 + 지표 묶음 전환
- **수집**: API `damageToPlayer`(플레이어에게 준 총 피해) / `playTime`(그 플레이어가 게임을 마칠 때까지의 초) →
  `game_results_v*.damage_to_player`, `play_time`. 2027-01-01 배포 이후 게임부터 저장되고 그 전 게임은 NULL
  - 수집 중 컬럼이 없으면 `VersionedGameTableManager::ensureGameResultDamageColumns()` 가 붙인다.
    집계 쿼리가 테이블을 잡고 있으면 5초만 기다리고, 실패하면 그 게임은 피해량 없이 저장 (INSERT 가 막히지 않게)
- **집계**: `DamageStats` (SELECT / 저장값 / PHP 가중평균 합산 공용)
  - 평균 피해량 = `AVG(damage_to_player)` (NULL 제외), 분당 피해량 = 총 피해량 × 60 / 총 생존 시간 (게임별 비율의 평균 아님)
  - 요약 컬럼 `avg_damage`, `avg_damage_per_min`: 캐릭터 단위 요약 8종 (summary / rank / equipment / tactical_skill / trait /
    trait_combination / skill_order / synergy) + 지표 추이 스냅샷(누적·일일)
  - 캐릭터 구분 없는 공통 지표(장비 메인, 초반 장비, 특성 메인)에는 넣지 않는다
  - 예전 버전 테이블은 마이그레이션 `2027_01_01_000001_add_damage_columns_to_versioned_tables` 가 컬럼만 붙인다 (값은 '-')
- **화면**: 캐릭터 목록 / 캐릭터 상세 (기본정보, 전체 티어정보, 순위 카드, 전술스킬, 특성, 아이템, 시너지, 스킬 순서, 지표 추이)
  - 순위가 sub-stat 에 들어가는 표(기본정보·전체 티어정보)는 평균 / 분당을 두 칸으로, 나머지는 한 칸(평균 + 아래 "분당 N")
- **지표 묶음 전환 칩** (`public/js/metric-view.js`, `partials/metric-view-bar`): 전체 / 순위 / 전투 / 손익
  - 표에 `metric-table` 클래스, 지표 칸에 `data-metric="rank|combat|gain"`. 이름·티어·픽률·평균획득은 항상 표시
  - 기본은 전체(모든 지표 표시, 좁은 화면은 가로 스크롤). 한 페이지의 모든 표가 같은 묶음을 따르고 localStorage 에 저장
  - 이 표들에서는 `hide-on-mobile` / `hide-on-tablet` 을 뺐다 (묶음 전환으로 대신한다)
- **예전 게임 백필**: `php artisan backfill:game-damage 13.4.0 [--concurrency=5] [--limit=N]`
  - 피해량이 NULL 인 게임만 API 에서 다시 받아 채운다. 멈춰도 다시 실행하면 이어서 한다 (약 10게임/초)
  - 수집기와 같은 API 키를 쓰는데, 수집기는 요청 제한(403/429)에 걸린 게임을 없는 게임으로 보고 건너뛰어 버린다.
    그래서 수집기 스케줄 뮤텍스(`cache_locks`)가 있는 동안과 매분 58~3초에는 쉰다. 403/429 를 받으면 1분 쉬고, 10번 연속이면 중단
  - 백필 후 정기 집계가 돌면 요약에 반영된다. 지표 추이는 `snapshot:backfill-daily` 로 다시 만들어야 과거 날짜에도 값이 생긴다
