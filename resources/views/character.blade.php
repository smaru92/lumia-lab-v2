@extends('layouts.app')

@section('title', '캐릭터 통계 | 아글라이아 연구소')

@section('content')
<div class="container">
    <h2><a href="/character">캐릭터 통계</a></h2>
    <div style="margin-bottom: 15px;">
    <!-- 중앙 정렬 컨테이너 -->
    @php
        $fixedTags = ['공격력-근거리', '공격력-원거리', '스킬증폭-근거리', '스킬증폭-원거리', '탱커'];
        $currentTag = request('tag', 'all');
    @endphp
    <div class="main-filter-container">
        @include('partials.filter-dropdowns')
        {{-- 태그 필터 --}}
        <div class="custom-dropdown-container">
            <label><strong>태그</strong></label>
            <div class="custom-dropdown" id="tag-dropdown">
                <div class="dropdown-selected" data-value="{{ $currentTag }}">
                    {{ $currentTag === 'all' ? '전체' : $currentTag }}
                </div>
                <div class="dropdown-options">
                    <div class="dropdown-option {{ $currentTag === 'all' ? 'selected' : '' }}" data-value="all">전체</div>
                    @foreach($fixedTags as $tagName)
                        <div class="dropdown-option {{ $currentTag === $tagName ? 'selected' : '' }}" data-value="{{ $tagName }}">{{ $tagName }}</div>
                    @endforeach
                </div>
            </div>
        </div>
        <div class="custom-dropdown-container">
            <label><strong>최소 픽률(%)</strong></label>
            <input type="number" id="input-pick-rate" min="0" max="100" step="0.1" value="0.5" style="padding: 8px; font-size: 16px; border: 1px solid #ccc; border-radius: 5px; width: 100px;">
        </div>
    </div>

    <!-- 하단 컨테이너 -->
    <div class="bottom-container" style="display: flex; justify-content: space-between; align-items: center; width: 100%;">
        <!-- 좌측: 최근 업데이트 일자 -->
        <div class="update-info" style="font-size: 14px; color: #777; white-space: nowrap;">
            <strong>최근 업데이트:</strong> {{ $lastUpdate }}
        </div>
        <!-- 우측: 티어표 보기 버튼 -->
        <button id="openTierModal" class="tier-modal-btn" style="padding: 8px 15px; background-color: #007bff; color: white; border: none; border-radius: 5px; cursor: pointer;">티어표 보기</button>
    </div>
</div>

    @include('partials.metric-view-bar')
    <div class="table-wrapper">
    <table id="gameTable" class="metric-table">
        <thead>
        <tr>
            <th>랭크</th> {{-- 정렬 기능 없음 --}}
            <th class="sortable">이름</th>
            <th class="sortable">티어</th>
            <th class="sortable">픽률</th>
            <th class="sortable">평균획득점수<span class="info-icon" data-tooltip="입장료를 차감하지 않고 게임 내에서 획득한 점수를 나타냅니다.">ⓘ</span></th>
            <th class="sortable" data-metric="rank">승률</th>
            <th class="sortable" data-metric="rank">TOP2</th>
            <th class="sortable" data-metric="rank">TOP4</th>
            <th class="sortable" data-metric="rank">막금구승률</th>
            <th class="sortable" data-metric="combat">평균TK</th>
            <th class="sortable" data-metric="combat">피해량<span class="info-icon" data-tooltip="다른 플레이어에게 준 평균 피해량입니다. 아래는 분당 피해량이며, 피해량을 수집하기 시작한 뒤의 게임만 집계됩니다.">ⓘ</span></th>
            <th class="sortable" data-metric="gain">이득확률</th>
            <th class="sortable" data-metric="gain">손실확률</th>
        </tr>
        </thead>
        <tbody>
        @php
            $preCharacter = '';
        @endphp
        @foreach($data as $item)
                @php
                    $characterName = $item->character_name . ' ' . $item->weapon_type;
                    $tagKey = $item->character_id . '_' . $item->weapon_type_en;
                    $itemTagNames = $weaponTagMap[$tagKey] ?? [];
                @endphp
                <tr style="cursor: pointer;"
                    data-href="/detail/{{ $item->character_name }}-{{ $item->weapon_type }}?min_tier={{ request('min_tier', $defaultTier) }}&version={{ request('version', $defaultVersion) }}"
                    data-tags="{{ implode(',', $itemTagNames) }}">
                    <td>{{ $loop->iteration }}</td> {{-- 랭크 번호 표시 --}}
                    <td class="character-cell">
                        @if($preCharacter != $characterName)
                            @php
                                // Format character ID to 3 digits with leading zeros
                                $formattedCharacterId = str_pad($item->character_id, 3, '0', STR_PAD_LEFT);
                                $characterIconPath = image_asset('storage/Character/icon/' . $formattedCharacterId . '.png');
                                $defaultCharacterIconPath = image_asset('storage/Character/icon/default.png');
                                $weaponIconPath = image_asset('storage/Weapon/' . $item->weapon_type_en . '.png');
                                $defaultWeaponIconPath = image_asset('storage/Weapon/icon/default.png');
                            @endphp
                            <div class="icon-container">
                                <img src="{{ $characterIconPath }}"
                                     alt="{{ $item->character_name }}"
                                     class="character-icon"
                                     loading="lazy"
                                     onerror="this.onerror=null; this.src='{{ $defaultCharacterIconPath }}';">
                                @if($item->weapon_type !== 'All')
                                <img src="{{ $weaponIconPath }}"
                                     alt="{{ $item->weapon_type }}"
                                     class="weapon-icon"
                                     loading="lazy"
                                     onerror="this.onerror=null; this.src='{{ $defaultWeaponIconPath }}';">
                                @endif
                            </div>
                            {{-- Display name and weapon on separate lines --}}
                            <div class="character-name-weapon">
                                {{ $item->character_name }}<br>
                                <small>{{ $item->weapon_type }}</small> {{-- Smaller text for weapon type --}}
                            </div>
                        @endif
                    </td>
                    <td data-score="{{ $item->meta_score }}">
                        @php
                            $tier = $item->meta_tier;
                            $tierClass = 'tier-' . strtolower(str_replace(' ', '-', $tier)); // e.g., tier-op, tier-1, tier-rip
                        @endphp
                        <span class="tier-badge {{ $tierClass }}">{{ $tier }}</span>
                        <div class="sub-stat">{{ number_format($item->meta_score, 2) }}</div>
                    </td>
                    <td class="number">
                        <div>{{ number_format($item->game_count_percent , 2) }}%</div>
                        <div class="sub-stat">{{ $item->game_count }}</div>
                    </td>
                    <td class="number">{{ number_format($item->avg_mmr_gain, 1) }}</td>
                    <td class="number" data-metric="rank">
                        <div>{{ number_format($item->top1_count_percent , 2) }}%</div>
                        <div  class="sub-stat">{{ $item->top1_count }}</div>
                    </td>
                    <td class="number" data-metric="rank">
                        <div>{{ number_format($item->top2_count_percent , 2) }}%</div>
                        <div class="sub-stat">{{ $item->top2_count }}</div>
                    </td>
                    <td class="number" data-metric="rank">
                        <div>{{ number_format($item->top4_count_percent , 2) }}%</div>
                        <div class="sub-stat">{{ $item->top4_count }}</div>
                    </td>
                    <td class="number" data-metric="rank">
                        <div>{{ number_format($item->endgame_win_percent , 2) }}%</div>
                    </td>
                    <td class="number" data-metric="combat">{{ number_format($item->avg_team_kill_score, 2) }}</td>
                    <td class="number" data-metric="combat">
                        @if(isset($item->avg_damage))
                            <div>{{ number_format($item->avg_damage) }}</div>
                            <div class="sub-stat">분당 {{ number_format($item->avg_damage_per_min ?? 0) }}</div>
                        @else
                            <div>-</div>
                        @endif
                    </td>
                    <td class="number" data-metric="gain">
                        <div>{{ number_format($item->positive_game_count_percent , 2) }}%</div>
                        <div class="sub-stat">평균 +{{ number_format($item->positive_avg_mmr_gain, 1) }}점</div>
                    </td>
                    <td class="number" data-metric="gain">
                        <div>{{ number_format($item->negative_game_count_percent , 2) }}%</div>
                        <div class="sub-stat">평균 {{ number_format($item->negative_avg_mmr_gain, 1) }}점</div>
                    </td>
                </tr>
                @php
                    $preCharacter = $characterName;
                @endphp
            @endforeach
        </tbody>
    </table>
    </div>
</div>

<!-- Tier Modal -->
<div id="tierModal" class="modal">
    <div class="modal-content">
        <span class="close-button">&times;</span>
        <div class="tier-capture-area">
        {{-- 태그 필터가 걸려 있으면 "티어표 - {태그}" 로 표시 (캡처 영역 안이라 다운로드 이미지에도 반영됨) --}}
        <h3 id="tier-modal-title">티어표{{ $currentTag && $currentTag !== 'all' ? ' - ' . $currentTag : '' }}</h3>
        <table class="tier-table">
            <tbody>
                @php
                    $tiers = ['OP', '1', '2', '3', '4', '5', 'RIP'];
                    $groupedByTier = $data->groupBy('meta_tier');
                    $tierColors = [
                        'OP' => '#8A2BE2', '1' => '#E23B3B', '2' => '#FF8C00',
                        '3' => '#F4C020', '4' => '#5CBF6A', '5' => '#4A9DF0', 'RIP' => '#6B6B6B',
                    ];
                @endphp
                @foreach($tiers as $tier)
                    @php
                        $hasItems = isset($groupedByTier[$tier]) && count($groupedByTier[$tier]) > 0;
                        $isSpecialTier = in_array($tier, ['OP', 'RIP']); // OP and RIP tiers should be hidden when empty
                        $tierColor = $tierColors[$tier] ?? '#6B6B6B';
                    @endphp
                    @if($hasItems)
                        @php
                            $tierClass = 'tier-' . strtolower(str_replace(' ', '-', $tier)); // e.g., tier-op, tier-1, tier-rip
                        @endphp
                        <tr>
                            <td class="tier-label-cell" style="text-align: center; vertical-align: middle; background-color: {{ $tierColor }};"><span class="tier-badge {{ $tierClass }} ">{{ $tier }}</span></td>
                            <td>
                                @foreach($groupedByTier[$tier] as $item)
                                    @php
                                        $modalTagKey = $item->character_id . '_' . $item->weapon_type_en;
                                        $modalTagNames = $weaponTagMap[$modalTagKey] ?? [];
                                    @endphp
                                    <div class="tier-character-icon-container"
                                         data-pick-rate="{{ $item->game_count_percent }}"
                                         data-tags="{{ implode(',', $modalTagNames) }}">
                                    @php
                                        $formattedCharacterId = str_pad($item->character_id, 3, '0', STR_PAD_LEFT);
                                        $characterIconPath = image_asset('storage/Character/icon/' . $formattedCharacterId . '.png');
                                        $defaultCharacterIconPath = image_asset('storage/Character/icon/default.png');
                                        $weaponIconPath = image_asset('storage/Weapon/' . $item->weapon_type_en . '.png');
                                        $defaultWeaponIconPath = image_asset('storage/Weapon/icon/default.png');
                                    @endphp

                                    <div class="tier-icon-thumb">
                                    <img src="{{ $characterIconPath }}"
                                             alt="{{ $item->character_name }}"
                                             class="tier-character-icon"
                                             loading="lazy"
                                             onerror="this.onerror=null; this.src='{{ $defaultCharacterIconPath }}';">
                                    @if($item->weapon_type !== 'All')
                                    <img src="{{ $weaponIconPath }}"
                                             alt="{{ $item->weapon_type }}"
                                             class="tier-weapon-icon"
                                             loading="lazy"
                                             onerror="this.onerror=null; this.src='{{ $defaultWeaponIconPath }}';">
                                    @endif
                                    </div>
                                    <div class="tier-icon-caption">
                                        <span class="tier-icon-name">{{ $item->character_name }}</span>
                                        @if($item->weapon_type !== 'All')<span class="tier-icon-weapon">{{ $item->weapon_type }}</span>@endif
                                    </div>
                                    </div>
                                @endforeach
                            </td>
                        </tr>
                    @elseif(!$isSpecialTier)
                        {{-- Show empty tier row with proper height only for regular tiers (1,2,3,4,5) --}}
                        @php
                            $tierClass = 'tier-' . strtolower(str_replace(' ', '-', $tier)); // e.g., tier-1, tier-2, etc.
                        @endphp
                        <tr class="empty-tier-row">
                            <td class="tier-label-cell" style="text-align: center; vertical-align: middle; background-color: {{ $tierColor }};"><span class="tier-badge {{ $tierClass }}">{{ $tier }}</span></td>
                            <td class="empty-tier-content">&nbsp;</td>
                        </tr>
                    @endif
                @endforeach
            </tbody>
        </table>
        <div class="tier-modal-watermark">aglaia.dev</div>
        </div>
        <div class="modal-btn-row">
            <button class="tier-download-btn" type="button">이미지 다운로드</button>
            <button class="modal-close-btn-bottom close-modal">닫기</button>
        </div>
    </div>
</div>
@endsection

@push('scripts')
    <script src="{{ asset('js/main.js') }}?v={{ time() }}"></script>
@endpush
