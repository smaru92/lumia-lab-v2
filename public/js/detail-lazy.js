/**
 * Detail Page Lazy Loading
 * 각 섹션을 스크롤 시 동적으로 로드
 */

// 특성 그룹(메인/서브1/서브2) 표시 유틸
// 그룹은 패치마다 바뀔 수 있어 서버에서 해당 버전 기준 값을 내려준다.
const TRAIT_GROUP_LABELS = { main: '메인', sub1: '서브1', sub2: '서브2' };
const TRAIT_GROUP_ORDER = { main: 0, sub1: 1, sub2: 2 };

function traitGroupOf(trait) {
    if (!trait) return null;
    if (trait.trait_group) return trait.trait_group;
    // 그룹 미지정 데이터 폴백
    return trait.is_main == 1 ? 'main' : 'sub1';
}

function traitGroupOrder(trait) {
    const order = TRAIT_GROUP_ORDER[traitGroupOf(trait)];
    return order === undefined ? 99 : order;
}

document.addEventListener('DOMContentLoaded', function() {
    // 현재 URL 파라미터 가져오기
    const urlParams = new URLSearchParams(window.location.search);
    const pathParts = window.location.pathname.split('/');
    const types = pathParts[pathParts.length - 1]; // e.g., "Aya-Bow"

    const version = urlParams.get('version') || document.getElementById('sel-version-filter')?.value || '';
    const minTier = urlParams.get('min_tier') || document.getElementById('sel-tier-filter')?.value || 'Diamond';

    // 로드 상태 추적 (ranks는 서버에서 렌더링하므로 제외)
    const loadedSections = {
        tiers: false,
        tacticalSkills: false,
        equipment: false,
        traitStats: false,
        synergy: false,
        trend: false
    };

    /**
     * Intersection Observer 설정
     * 섹션이 뷰포트에 들어오면 데이터 로드
     */
    const observerOptions = {
        root: null,
        rootMargin: '100px', // 섹션이 뷰포트 100px 전에 로드 시작
        threshold: 0.1
    };

    const observer = new IntersectionObserver((entries) => {
        entries.forEach(entry => {
            if (entry.isIntersecting) {
                const section = entry.target;
                const sectionType = section.dataset.lazySection;

                if (!loadedSections[sectionType]) {
                    loadSection(sectionType, section);
                    loadedSections[sectionType] = true;
                }
            }
        });
    }, observerOptions);

    // 모든 lazy 섹션 관찰 시작 (tiers는 버튼 클릭 시에만 로드하므로 제외)
    const sections = document.querySelectorAll('[data-lazy-section]');
    sections.forEach(section => {
        if (section.dataset.lazySection !== 'tiers') {
            observer.observe(section);
        }
    });

    // 티어 정보는 버튼 클릭 시에만 로드
    const toggleTierBtn = document.getElementById('toggle-tier-info');
    const tierContainer = document.getElementById('tier-info-container');

    if (toggleTierBtn && tierContainer) {
        toggleTierBtn.addEventListener('click', function() {
            const isHidden = tierContainer.style.display === 'none';

            if (isHidden) {
                tierContainer.style.display = 'block';
                toggleTierBtn.textContent = '▲ 접기';

                // 아직 로드되지 않았다면 로드
                if (!loadedSections.tiers) {
                    loadSection('tiers', tierContainer);
                    loadedSections.tiers = true;
                }
            } else {
                tierContainer.style.display = 'none';
                toggleTierBtn.textContent = '▼ 펼치기';
            }
        });
    }

    /**
     * 섹션 데이터 로드
     */
    async function loadSection(sectionType, sectionElement) {
        showLoading(sectionElement);

        try {
            let endpoint = '';
            switch(sectionType) {
                case 'tiers':
                    endpoint = `/api/detail/${types}/tiers?version=${version}&min_tier=${minTier}`;
                    break;
                case 'ranks':
                    endpoint = `/api/detail/${types}/ranks?version=${version}&min_tier=${minTier}`;
                    break;
                case 'tacticalSkills':
                    endpoint = `/api/detail/${types}/tactical-skills?version=${version}&min_tier=${minTier}`;
                    break;
                case 'equipment':
                    endpoint = `/api/detail/${types}/equipment?version=${version}&min_tier=${minTier}`;
                    break;
                case 'synergy':
                    endpoint = `/api/detail/${types}/synergy?version=${version}&min_tier=${minTier}`;
                    break;
                case 'trend':
                    endpoint = `/api/detail/${types}/trend?min_tier=${minTier}`;
                    break;
                case 'traitStats':
                    // 특성 통계는 두 API를 병렬로 호출
                    await loadTraitStats(sectionElement);
                    return;
            }

            const response = await fetch(endpoint);

            if (!response.ok) {
                throw new Error(`HTTP error! status: ${response.status}`);
            }

            const data = await response.json();
            renderSection(sectionType, data, sectionElement);
        } catch (error) {
            console.error(`Error loading ${sectionType}:`, error);
            showError(sectionElement, `데이터를 불러오는데 실패했습니다: ${error.message}`);
        }
    }

    /**
     * 로딩 스피너 표시
     */
    function showLoading(element) {
        element.innerHTML = `
            <div class="loading-skeleton">
                <div class="skeleton-table">
                    <div class="skeleton-row"></div>
                    <div class="skeleton-row"></div>
                    <div class="skeleton-row"></div>
                    <div class="skeleton-row"></div>
                </div>
            </div>
        `;
    }

    /**
     * 에러 메시지 표시
     */
    function showError(element, message) {
        element.innerHTML = `
            <div class="error-message" style="padding: 20px; text-align: center; color: #d32f2f;">
                <p>${message}</p>
            </div>
        `;
    }

    /**
     * 섹션별 데이터 렌더링
     */
    /**
     * 캐릭터 지표 추이 렌더링
     *
     * 지표마다 단위가 달라(티어는 순위, 픽률/승률은 %, 획득점수는 점) 한 축에 못 올린다.
     * 이중 축 대신 지표별로 작은 차트를 따로 그린다.
     */
    const TREND_COLOR = '#2a78d6';
    const TREND_GRID = '#e5e5e2';
    const TREND_AXIS = '#8a8a85';
    const TREND_TEXT = '#52514e';
    // 티어 경계 점수는 고정값이다 (GameResultService::getMetaDataNew)
    // 각 경계선은 "이 선 위부터 해당 티어"를 뜻한다.
    const TIER_BOUNDS = [
        { score: 5, tier: 'OP', color: '#8A2BE2' },
        { score: 3, tier: '1', color: '#E23B3B' },
        { score: 1, tier: '2', color: '#FF8C00' },
        { score: -1, tier: '3', color: '#F4C020' },
        { score: -3, tier: '4', color: '#5CBF6A' },
        { score: -5, tier: '5', color: '#4A9DF0' },
    ];

    function renderTrendSection(data, element) {
        const points = (data && data.points) || [];

        if (points.length < 2) {
            element.innerHTML = '<h3>지표 추이</h3>'
                + '<p style="text-align:center;color:#999;padding:20px;">'
                + '추이를 그리려면 최소 2개 시점이 필요합니다. 데이터가 쌓이면 표시됩니다.</p>';
            return;
        }

        const charts = [
            { key: 'meta_score', title: '티어', type: 'tier', digits: 1 },
            { key: 'pick_rate', title: '픽률', unit: '%', digits: 2 },
            { key: 'avg_mmr_gain', title: '평균획득점수', unit: '', digits: 1 },
            { key: 'win_rate', title: '승률', unit: '%', digits: 2 },
            { key: 'top4_rate', title: 'TOP4', unit: '%', digits: 2 },
            { key: 'avg_team_kill', title: '평균TK', unit: '', digits: 2 },
            { key: 'avg_damage', title: '평균 피해량', unit: '', digits: 0 },
            { key: 'avg_damage_per_min', title: '분당 피해량', unit: '', digits: 0 },
        ];

        let html = '<h3>지표 추이 <span style="font-size:0.8em;font-weight:normal;color:#888;">'
            + '최근 ' + points.length + '개 시점</span></h3>';
        html += '<div class="trend-grid"></div>';

        // 색만으로 정보를 전달하지 않도록 표 보기를 함께 제공한다
        html += '<details class="trend-table-toggle"><summary>표로 보기</summary>'
            + buildTrendTable(points) + '</details>';

        element.innerHTML = html;

        const grid = element.querySelector('.trend-grid');
        const draw = function () {
            const size = measureTrendCell(grid);
            grid.innerHTML = charts.map(function (c) { return buildTrendChart(c, points, size); }).join('');
            attachTrendHover(grid, points, charts);
            return size.W;
        };
        let drawnWidth = draw();

        // 한 줄 칸 수(PC 4 / 태블릿·모바일 2)가 바뀌면 글자 크기가 유지되도록 다시 그린다
        let resizeTimer = null;
        window.addEventListener('resize', function () {
            clearTimeout(resizeTimer);
            resizeTimer = setTimeout(function () {
                if (!grid.isConnected) return;
                if (Math.abs(measureTrendCell(grid).W - drawnWidth) > 24) drawnWidth = draw();
            }, 150);
        });
    }

    /**
     * 차트 한 칸의 실제 폭을 viewBox 폭으로 쓴다.
     * viewBox 를 고정하면 칸이 좁아질수록(4열/모바일 2열) 글자가 같이 줄어 읽을 수 없다.
     */
    function measureTrendCell(grid) {
        const style = getComputedStyle(grid);
        const cols = Math.max(1, style.gridTemplateColumns.split(' ').filter(Boolean).length);
        const gap = parseFloat(style.columnGap) || 0;
        const cellW = (grid.clientWidth - gap * (cols - 1)) / cols;
        // 섹션이 숨겨진 상태 등으로 폭을 못 재면 예전 크기로 그린다
        // figure 좌우 padding + border(약 20px)를 뺀다
        const W = cellW > 0 ? Math.max(140, Math.round(cellW - 20)) : 640;
        const H = Math.round(Math.min(200, Math.max(140, W * 0.62)));
        return { W: W, H: H };
    }

    function buildTrendChart(config, points, size) {
        const W = size.W, H = size.H;
        const narrow = W < 240;
        const padL = narrow ? 38 : 48, padR = narrow ? 8 : 14, padT = 18, padB = 42;
        const innerW = W - padL - padR;
        const innerH = H - padT - padB;

        const isTier = config.type === 'tier';
        // 티어 차트도 등급 계단이 아니라 메타스코어 연속값을 그린다
        const values = points.map(function (p) { return p[config.key]; });

        const valid = values.filter(function (v) { return v !== null && v !== undefined; });
        if (valid.length < 2) {
            return '<figure class="trend-chart"><figcaption>' + config.title
                + '</figcaption><p class="trend-empty">데이터 없음</p></figure>';
        }

        // 티어는 0(OP)이 위로 가도록 축을 뒤집는다
        let min = Math.min.apply(null, valid);
        let max = Math.max.apply(null, valid);
        const span = max - min;
        const pad = span === 0 ? Math.max(Math.abs(max) * 0.1, 1) : span * 0.15;
        min -= pad;
        max += pad;

        // 티어 차트는 데이터가 걸쳐 있는 티어 구간이 온전히 보이도록 경계까지 넓힌다
        if (isTier) {
            const inRange = TIER_BOUNDS.filter(function (b) { return b.score >= min && b.score <= max; });
            if (inRange.length === 0) {
                // 한 티어 안에서만 움직이면 위/아래 경계를 하나씩 끌어온다
                const above = TIER_BOUNDS.filter(function (b) { return b.score > max; }).pop();
                const below = TIER_BOUNDS.filter(function (b) { return b.score < min; })[0];
                if (above) max = above.score;
                if (below) min = below.score;
            }
        }

        const x = function (i) {
            return padL + (points.length === 1 ? innerW / 2 : (i / (points.length - 1)) * innerW);
        };
        const y = function (v) {
            const t = (v - min) / (max - min || 1);
            return padT + (1 - t) * innerH;
        };

        // 눈금 - 티어는 단계값, 나머지는 3등분
        const ticks = isTier
            ? TIER_BOUNDS
                .filter(function (b) { return b.score >= min && b.score <= max; })
                .map(function (b) { return { v: b.score, label: b.tier, color: b.color }; })
            : [0, 0.5, 1].map(function (t) {
                const v = min + (max - min) * t;
                return { v: v, label: formatTrendValue(v, config) };
            });

        let svg = '<svg viewBox="0 0 ' + W + ' ' + H + '" class="trend-svg"'
            + ' data-pad-left="' + padL + '" data-inner-width="' + innerW + '"'
            + ' role="img" aria-label="' + config.title + ' 추이">';

        // 격자/축은 뒤로 물러나게
        ticks.forEach(function (t) {
            const yy = y(t.v).toFixed(1);
            const gridColor = t.color || TREND_GRID;
            svg += '<line x1="' + padL + '" y1="' + yy + '" x2="' + (W - padR) + '" y2="' + yy
                + '" stroke="' + gridColor + '" stroke-width="1"' + (t.color ? ' stroke-opacity="0.55"' : '') + '/>';
            svg += '<text x="' + (padL - 6) + '" y="' + yy + '" text-anchor="end" dominant-baseline="middle"'
                + ' font-size="10" font-weight="' + (t.color ? '700' : '400') + '"'
                + ' fill="' + (t.color || TREND_AXIS) + '">' + t.label + '</text>';
        });

        // 선
        let d = '';
        points.forEach(function (p, i) {
            const v = values[i];
            if (v === null || v === undefined) return;
            d += (d === '' ? 'M' : 'L') + x(i).toFixed(1) + ' ' + y(v).toFixed(1) + ' ';
        });
        svg += '<path d="' + d.trim() + '" fill="none" stroke="' + TREND_COLOR
            + '" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>';

        // 점 - 마지막 점만 강조하고 값을 직접 표기
        points.forEach(function (p, i) {
            const v = values[i];
            if (v === null || v === undefined) return;
            const last = i === points.length - 1;
            svg += '<circle cx="' + x(i).toFixed(1) + '" cy="' + y(v).toFixed(1) + '" r="' + (last ? 4 : 2.5)
                + '" fill="' + TREND_COLOR + '" stroke="#fff" stroke-width="' + (last ? 2 : 1) + '"/>';
        });

        const lastIdx = values.length - 1;
        const lastVal = values[lastIdx];
        if (lastVal !== null && lastVal !== undefined) {
            const lx = Math.min(x(lastIdx), W - padR - 4);
            const ly = Math.max(y(lastVal) - 9, padT + 4);
            // 선 위에 겹쳐도 읽히도록 흰색 외곽선을 두른다
            svg += '<text x="' + lx.toFixed(1) + '" y="' + ly.toFixed(1) + '" text-anchor="end"'
                + ' font-size="12" font-weight="700" fill="' + TREND_TEXT + '"'
                + ' stroke="#fff" stroke-width="3" paint-order="stroke" stroke-linejoin="round">'
                + trendValueLabel(points[lastIdx], lastVal, config, isTier) + '</text>';
        }

        // 크로스헤어 (호버 시 표시)
        svg += '<line class="trend-crosshair" x1="0" y1="' + padT + '" x2="0" y2="' + (H - padB)
            + '" stroke="' + TREND_AXIS + '" stroke-width="1" stroke-dasharray="3 3" style="display:none"/>';

        // 버전이 바뀌는 지점에 경계선과 버전명을 표시한다.
        // 지표가 꺾인 이유가 패치 때문인지 바로 읽히도록 하기 위함이다.
        let lastLabelX = -999;
        points.forEach(function (p, i) {
            if (i > 0 && p.version === points[i - 1].version) return;

            const vx = x(i);

            // 첫 지점은 시작일 뿐이라 경계선을 긋지 않는다
            if (i > 0) {
                svg += '<line x1="' + vx.toFixed(1) + '" y1="' + padT + '" x2="' + vx.toFixed(1)
                    + '" y2="' + (H - padB) + '" stroke="' + TREND_AXIS
                    + '" stroke-width="1" stroke-dasharray="2 3" stroke-opacity="0.5"/>';
            }

            // 라벨이 겹치면 건너뛴다
            if (vx - lastLabelX < 48) return;
            lastLabelX = vx;

            const anchor = i === 0 ? 'start' : (vx > W - padR - 40 ? 'end' : 'middle');
            const lx = i === 0 ? padL : vx;
            svg += '<text x="' + lx.toFixed(1) + '" y="' + (H - 18) + '" text-anchor="' + anchor + '"'
                + ' font-size="10" font-weight="700" fill="' + TREND_TEXT + '">' + p.version + '</text>';
        });

        svg += '<text x="' + padL + '" y="' + (H - 5) + '" font-size="10" fill="' + TREND_AXIS + '">'
            + shortDate(points[0].date) + '</text>';
        svg += '<text x="' + (W - padR) + '" y="' + (H - 5) + '" text-anchor="end" font-size="10" fill="'
            + TREND_AXIS + '">' + shortDate(points[points.length - 1].date) + '</text>';
        svg += '</svg>';

        return '<figure class="trend-chart" data-metric="' + config.key + '">'
            + '<figcaption>' + config.title + '</figcaption>' + svg
            + '<div class="trend-tooltip" style="display:none"></div></figure>';
    }

    /** 티어 차트는 "5티어(-3.6)" 처럼 등급과 점수를 함께 보여준다 */
    function trendValueLabel(point, value, config, isTier) {
        const num = formatTrendValue(value, config);
        if (!isTier) return num;
        return (point.meta_tier ? point.meta_tier + '티어' : '') + '(' + num + ')';
    }

    function formatTrendValue(v, config) {
        const digits = config.digits === undefined ? 1 : config.digits;
        return v.toFixed(digits) + (config.unit || '');
    }

    function shortDate(d) {
        return String(d).slice(5).replace('-', '/');
    }

    function buildTrendTable(points) {
        let html = '<div class="table-wrapper" style="margin:8px 0 0;"><table class="sortable-table">'
            + '<thead><tr><th>일자</th><th>버전</th><th>티어</th><th>픽률</th>'
            + '<th>평균획득점수</th><th>승률</th><th>TOP4</th><th>평균TK</th><th>평균 피해량</th><th>분당 피해량</th>'
            + '<th>게임수</th></tr></thead><tbody>';
        const cell = function (v, digits, unit) {
            return '<td class="number">' + (v === null || v === undefined ? '-' : Number(v).toLocaleString('en-US', {
                minimumFractionDigits: digits, maximumFractionDigits: digits,
            }) + (unit || '')) + '</td>';
        };
        points.slice().reverse().forEach(function (p) {
            html += '<tr><td>' + p.date + '</td><td>' + p.version + '</td>'
                + '<td>' + (p.meta_tier || '-') + '</td>'
                + cell(p.pick_rate, 2, '%')
                + cell(p.avg_mmr_gain, 1)
                + cell(p.win_rate, 2, '%')
                + cell(p.top4_rate, 2, '%')
                + cell(p.avg_team_kill, 2)
                + cell(p.avg_damage, 0)
                + cell(p.avg_damage_per_min, 0)
                + '<td class="number">' + Number(p.game_count).toLocaleString() + '</td></tr>';
        });
        return html + '</tbody></table></div>';
    }

    /** 크로스헤어 + 툴팁 (선 차트는 호버 레이어를 기본 제공) */
    function attachTrendHover(element, points, charts) {
        element.querySelectorAll('.trend-chart').forEach(function (figure) {
            const svg = figure.querySelector('svg');
            const crosshair = figure.querySelector('.trend-crosshair');
            const tooltip = figure.querySelector('.trend-tooltip');
            if (!svg || !tooltip) return;

            const metric = figure.dataset.metric;
            const config = charts.find(function (c) { return c.key === metric; });

            function hide() {
                crosshair.style.display = 'none';
                tooltip.style.display = 'none';
            }

            svg.addEventListener('mousemove', function (e) {
                const rect = svg.getBoundingClientRect();
                const ratio = (e.clientX - rect.left) / rect.width;
                const idx = Math.max(0, Math.min(points.length - 1, Math.round(ratio * (points.length - 1))));
                const p = points[idx];

                // viewBox 좌표로 환산 (차트 폭이 칸 크기마다 달라 svg 에 기록해 둔 값을 쓴다)
                const padL = parseFloat(svg.dataset.padLeft);
                const innerW = parseFloat(svg.dataset.innerWidth);
                const vx = padL + (points.length === 1 ? innerW / 2 : (idx / (points.length - 1)) * innerW);
                crosshair.setAttribute('x1', vx);
                crosshair.setAttribute('x2', vx);
                crosshair.style.display = '';

                const isTierChart = config && config.type === 'tier';
                const value = p[metric] === null || p[metric] === undefined
                    ? '-'
                    : trendValueLabel(p, p[metric], config, isTierChart);

                tooltip.innerHTML = '<strong>' + value + '</strong><br>' + p.date + ' · ' + p.version;
                tooltip.style.display = '';
                tooltip.style.left = Math.min(Math.max(e.clientX - rect.left, 4), rect.width - 110) + 'px';
            });

            svg.addEventListener('mouseleave', hide);
        });
    }

    function renderSection(sectionType, data, element) {
        switch(sectionType) {
            case 'trend':
                renderTrendSection(data, element);
                break;
            case 'tiers':
                renderTiersSection(data, element);
                break;
            case 'ranks':
                renderRanksSection(data, element);
                break;
            case 'tacticalSkills':
                renderTacticalSkillsSection(data, element);
                break;
            case 'equipment':
                renderEquipmentSection(data, element);
                break;
            case 'synergy':
                renderSynergySection(data, element);
                break;
        }
    }

    /**
     * 특성 통계 (조합 + 개별) 로드
     */
    async function loadTraitStats(element) {
        try {
            // 두 API를 병렬로 호출
            const [traitsResponse, combinationsResponse] = await Promise.all([
                fetch(`/api/detail/${types}/traits?version=${version}&min_tier=${minTier}`),
                fetch(`/api/detail/${types}/trait-combinations?version=${version}&min_tier=${minTier}`)
            ]);

            if (!traitsResponse.ok || !combinationsResponse.ok) {
                throw new Error('API 호출 실패');
            }

            const traitsData = await traitsResponse.json();
            const combinationsData = await combinationsResponse.json();

            renderTraitStatsSection(traitsData, combinationsData, element);
        } catch (error) {
            console.error('Error loading trait stats:', error);
            showError(element, `특성 데이터를 불러오는데 실패했습니다: ${error.message}`);
        }
    }

    /**
     * 전체 티어정보 렌더링
     */
    function renderTiersSection(data, element) {
        const byAll = data.byAll || {};

        let html = '<div class="table-wrapper"><table id="tierInfoTable" class="metric-table">';
        html += `
            <thead>
                <tr>
                    <th>최소티어</th>
                    <th>티어</th>
                    <th>픽률</th>
                    <th>평균획득점수<span class="info-icon" data-tooltip="입장료를 차감하지 않고 게임 내에서 획득한 점수를 나타냅니다.">ⓘ</span></th>
                    <th data-metric="rank">승률</th>
                    <th data-metric="rank">TOP2</th>
                    <th data-metric="rank">TOP4</th>
                    <th data-metric="rank">막금구승률</th>
                    <th data-metric="combat">평균TK</th>
                    <th data-metric="combat">평균 피해량<span class="info-icon" data-tooltip="다른 플레이어에게 준 평균 피해량입니다. 피해량을 수집하기 시작한 뒤의 게임만 집계됩니다.">ⓘ</span></th>
                    <th data-metric="combat">분당 피해량</th>
                    <th data-metric="gain">이득확률</th>
                    <th data-metric="gain">이득평균점수</th>
                    <th data-metric="gain">손실확률</th>
                    <th data-metric="gain">손실평균점수</th>
                </tr>
            </thead>
            <tbody>
        `;

        for (const [tierKey, item] of Object.entries(byAll)) {
            if (!item) continue;

            const tierClass = `tier-${(item.meta_tier || '').toLowerCase().replace(' ', '-')}`;

            // 디버깅: 첫 번째 아이템 출력
            if (tierKey === Object.keys(byAll)[0]) {
                console.log('First tier item:', item);
            }

            html += `
                <tr style="cursor: pointer;">
                    <td>${item.tier_name || ''}</td>
                    <td data-score="${item.meta_score || 0}">
                        <span class="tier-badge ${tierClass}">${item.meta_tier || ''}</span>
                        <div class="sub-stat">${formatNumber(item.meta_score_rank || 0)} / ${formatNumber(item.rank_count || 0)}</div>
                    </td>
                    <td class="number">
                        <div>${formatPercent(item.game_count_percent || 0)}%</div>
                        <div class="sub-stat">${formatNumber(item.game_count_rank || 0)} / ${formatNumber(item.rank_count || 0)}</div>
                    </td>
                    <td class="number">
                        ${formatNumber(item.avg_mmr_gain || 0, 1)}
                        <div class="sub-stat">${formatNumber(item.avg_mmr_gain_rank || 0)} / ${formatNumber(item.rank_count || 0)}</div>
                    </td>
                    <td class="number" data-metric="rank">
                        <div>${formatPercent(item.top1_count_percent || 0)}%</div>
                        <div class="sub-stat">${formatNumber(item.top1_count_percent_rank || 0)} / ${formatNumber(item.rank_count || 0)}</div>
                    </td>
                    <td class="number" data-metric="rank">
                        <div>${formatPercent(item.top2_count_percent || 0)}%</div>
                        <div class="sub-stat">${formatNumber(item.top2_count_percent_rank || 0)} / ${formatNumber(item.rank_count || 0)}</div>
                    </td>
                    <td class="number" data-metric="rank">
                        <div>${formatPercent(item.top4_count_percent || 0)}%</div>
                        <div class="sub-stat">${formatNumber(item.top4_count_percent_rank || 0)} / ${formatNumber(item.rank_count || 0)}</div>
                    </td>
                    <td class="number" data-metric="rank">
                        <div>${formatPercent(item.endgame_win_percent || 0)}%</div>
                        <div class="sub-stat">${formatNumber(item.endgame_win_percent_rank || 0)} / ${formatNumber(item.rank_count || 0)}</div>
                    </td>
                    <td class="number" data-metric="combat">
                        ${formatNumber(item.avg_team_kill_score || 0, 2)}
                        <div class="sub-stat">${formatNumber(item.avg_team_kill_score_rank || 0)} / ${formatNumber(item.rank_count || 0)}</div>
                    </td>
                    ${['avg_damage', 'avg_damage_per_min'].map(key => `
                    <td class="number" data-metric="combat">
                        ${item[key] === null || item[key] === undefined ? '-' : `${formatNumber(item[key])}
                        <div class="sub-stat">${formatNumber(item[key + '_rank'] || 0)} / ${formatNumber(item.rank_count || 0)}</div>`}
                    </td>`).join('')}
                    <td class="number" data-metric="gain">
                        <div>${formatPercent(item.positive_game_count_percent || 0)}%</div>
                        <div class="sub-stat">${formatNumber(item.positive_game_count_percent_rank || 0)} / ${formatNumber(item.rank_count || 0)}</div>
                    </td>
                    <td class="number" data-metric="gain">
                        ${formatNumber(item.positive_avg_mmr_gain || 0, 1)}
                        <div class="sub-stat">${formatNumber(item.positive_avg_mmr_gain_rank || 0)} / ${formatNumber(item.rank_count || 0)}</div>
                    </td>
                    <td class="number" data-metric="gain">
                        <div>${formatPercent(item.negative_game_count_percent || 0)}%</div>
                        <div class="sub-stat">${formatNumber(item.negative_game_count_percent_rank || 0)} / ${formatNumber(item.rank_count || 0)}</div>
                    </td>
                    <td class="number" data-metric="gain">
                        ${formatNumber(item.negative_avg_mmr_gain || 0, 1)}
                        <div class="sub-stat">${formatNumber(item.negative_avg_mmr_gain_rank || 0)} / ${formatNumber(item.rank_count || 0)}</div>
                    </td>
                </tr>
            `;
        }

        html += '</tbody></table></div>';
        element.innerHTML = metricViewBarHtml() + html;
    }

    /**
     * 순위 통계 렌더링
     */
    function renderRanksSection(data, element) {
        const byRank = data.byRank || [];

        let html = '<div class="table-wrapper"><table id="rankStatsTable" class="metric-table">';
        html += `
            <thead>
                <tr>
                    <th>순위</th>
                    <th>비율</th>
                    <th>평균획득점수<span class="info-icon" data-tooltip="입장료를 차감하지 않고 게임 내에서 획득한 점수를 나타냅니다.">ⓘ</span></th>
                    <th data-metric="combat">평균TK</th>
                    <th data-metric="combat">피해량<span class="info-icon" data-tooltip="다른 플레이어에게 준 평균 피해량입니다. 아래는 분당 피해량이며, 피해량을 수집하기 시작한 뒤의 게임만 집계됩니다.">ⓘ</span></th>
                    <th data-metric="gain">이득확률</th>
                    <th data-metric="gain">이득평균점수</th>
                    <th data-metric="gain">손실확률</th>
                    <th data-metric="gain">손실평균점수</th>
                </tr>
            </thead>
            <tbody>
        `;

        byRank.forEach(item => {
            html += `
                <tr>
                    <td>${item.game_rank || ''}</td>
                    <td class="number">
                        <div>${formatPercent(item.game_rank_count_percent)}%</div>
                        <div class="sub-stat">${formatNumber(item.game_rank_count)}</div>
                    </td>
                    <td class="number">${formatNumber(item.avg_mmr_gain, 2)}</td>
                    <td class="number" data-metric="combat">${formatNumber(item.avg_team_kill_score, 2)}</td>
                    <td class="number" data-metric="combat">${damageCell(item)}</td>
                    <td class="number" data-metric="gain">
                        <div>${formatPercent(item.positive_count_percent)}%</div>
                        <div class="sub-stat">${formatNumber(item.positive_count)}</div>
                    </td>
                    <td class="number" data-metric="gain">${formatNumber(item.positive_avg_mmr_gain, 1)}</td>
                    <td class="number" data-metric="gain">
                        <div>${formatPercent(item.negative_count_percent)}%</div>
                        <div class="sub-stat">${formatNumber(item.negative_count)}</div>
                    </td>
                    <td class="number" data-metric="gain">${formatNumber(item.negative_avg_mmr_gain, 1)}</td>
                </tr>
            `;
        });

        html += '</tbody></table></div>';
        element.innerHTML = html;
    }

    /**
     * 전술스킬 통계 렌더링 (탭 메뉴: 통합 + 레벨별)
     */
    function renderTacticalSkillsSection(data, element) {
        const aggregatedData = data.aggregatedData || [];
        const aggregatedBySkill = data.aggregatedBySkill || [];

        if (aggregatedData.length === 0 && aggregatedBySkill.length === 0) {
            element.innerHTML = '<p style="text-align: center; color: #999;">집계된 전술스킬 데이터가 없습니다.</p>';
            return;
        }

        let html = '';

        // 탭 메뉴
        html += '<div class="tabs">';
        html += '<button class="tab-link active" onclick="openTacticalSkillTab(event, \'tactical-skill-combined\')">통합</button>';
        html += '<button class="tab-link" onclick="openTacticalSkillTab(event, \'tactical-skill-by-level\')">레벨별</button>';
        html += '</div>';

        // 통합 탭 (기본 활성화)
        html += '<div id="tactical-skill-combined" class="tab-content active">';
        html += renderTacticalSkillCombinedContent(aggregatedBySkill);
        html += '</div>';

        // 레벨별 탭
        html += '<div id="tactical-skill-by-level" class="tab-content">';
        html += renderTacticalSkillByLevelContent(aggregatedData);
        html += '</div>';

        element.innerHTML = metricViewBarHtml() + html;

        // 탭 전환 함수 등록
        window.openTacticalSkillTab = function(evt, tabName) {
            const tabContents = element.querySelectorAll('.tab-content');
            tabContents.forEach(content => {
                content.style.display = 'none';
                content.classList.remove('active');
            });

            const tabLinks = element.querySelectorAll('.tab-link');
            tabLinks.forEach(link => link.classList.remove('active'));

            const targetTab = element.querySelector(`#${tabName}`);
            if (targetTab) {
                targetTab.style.display = 'block';
                targetTab.classList.add('active');
            }
            if (evt && evt.currentTarget) {
                evt.currentTarget.classList.add('active');
            }
        };

        // 툴팁 이벤트 설정
        setupTooltips(element);
    }

    /**
     * 전술스킬 통합 통계 (레벨 구분 없음)
     */
    function renderTacticalSkillCombinedContent(aggregatedBySkill) {
        if (aggregatedBySkill.length === 0) {
            return '<p style="text-align: center; color: #999;">집계된 전술스킬 데이터가 없습니다.</p>';
        }

        let html = '<div class="tactical-skill-scroll-container" style="max-height: 500px; overflow-y: auto; border: 1px solid #333;">';
        html += '<div class="table-wrapper" style="margin: 0;"><table class="sortable-table metric-table">';
        html += `
            <thead style="position: sticky; top: 0; background: #f8f9fa; z-index: 10;">
                <tr>
                    <th>이름</th>
                    <th>사용수</th>
                    <th>평균획득점수<span class="info-icon" data-tooltip="입장료를 차감하지 않고 게임 내에서 획득한 점수를 나타냅니다.">ⓘ</span></th>
                    <th data-metric="rank">승률</th>
                    <th data-metric="rank">TOP2</th>
                    <th data-metric="rank">TOP4</th>
                    <th data-metric="rank">막금구승률</th>
                    <th data-metric="combat">평균TK</th>
                    <th data-metric="combat">피해량<span class="info-icon" data-tooltip="다른 플레이어에게 준 평균 피해량입니다. 아래는 분당 피해량이며, 피해량을 수집하기 시작한 뒤의 게임만 집계됩니다.">ⓘ</span></th>
                    <th data-metric="gain">이득확률</th>
                    <th data-metric="gain">손실확률</th>
                </tr>
            </thead>
            <tbody>
        `;

        aggregatedBySkill.forEach((item) => {
            const skillTooltip = (item.tactical_skill_tooltip || '').replace(/\n/g, '<br>');
            const tooltipContent = skillTooltip
                ? `<strong>${item.tactical_skill_name}</strong><br><br>${skillTooltip}`
                : item.tactical_skill_name;

            html += `
                <tr class="tactical-skill-row">
                    <td>
                        <div style="display: flex; align-items: center; gap: 5px;">
                            <div class="tooltip-wrap">
                                <img src="/storage/TacticalSkill/${item.tactical_skill_id}.png"
                                     alt="${item.tactical_skill_name}"
                                     class="equipment-icon"
                                     onerror="this.style.display='none'">
                                <span class="tooltip-text">${tooltipContent}</span>
                            </div>
                            ${item.tactical_skill_name}
                        </div>
                    </td>
                    <td class="number">${formatNumber(item.game_count)}</td>
                    <td class="number">${formatNumber(item.avg_mmr_gain, 1)}</td>
                    <td class="number" data-metric="rank">
                        <div>${formatPercent(item.top1_count_percent)}%</div>
                        <div class="sub-stat">${formatNumber(item.top1_count)}</div>
                    </td>
                    <td class="number" data-metric="rank">
                        <div>${formatPercent(item.top2_count_percent)}%</div>
                        <div class="sub-stat">${formatNumber(item.top2_count)}</div>
                    </td>
                    <td class="number" data-metric="rank">
                        <div>${formatPercent(item.top4_count_percent)}%</div>
                        <div class="sub-stat">${formatNumber(item.top4_count)}</div>
                    </td>
                    <td class="number" data-metric="rank">${formatPercent(item.endgame_win_percent)}%</td>
                    <td class="number" data-metric="combat">${formatNumber(item.avg_team_kill_score, 2)}</td>
                    <td class="number" data-metric="combat">${damageCell(item)}</td>
                    <td class="number" data-metric="gain">
                        <div>${formatPercent(item.positive_game_count_percent)}%</div>
                        <div class="sub-stat">+${formatNumber(item.positive_avg_mmr_gain, 1)}</div>
                    </td>
                    <td class="number" data-metric="gain">
                        <div>${formatPercent(item.negative_game_count_percent)}%</div>
                        <div class="sub-stat">${formatNumber(item.negative_avg_mmr_gain, 1)}</div>
                    </td>
                </tr>
            `;
        });

        html += '</tbody></table></div></div>';
        return html;
    }

    /**
     * 전술스킬 레벨별 통계
     */
    function renderTacticalSkillByLevelContent(aggregatedData) {
        if (aggregatedData.length === 0) {
            return '<p style="text-align: center; color: #999;">집계된 전술스킬 데이터가 없습니다.</p>';
        }

        let html = '<div class="tactical-skill-scroll-container" style="max-height: 500px; overflow-y: auto; border: 1px solid #333;">';
        html += '<div class="table-wrapper" style="margin: 0;"><table class="sortable-table metric-table">';
        html += `
            <thead style="position: sticky; top: 0; background: #f8f9fa; z-index: 10;">
                <tr>
                    <th>이름</th>
                    <th>사용수</th>
                    <th>평균획득점수<span class="info-icon" data-tooltip="입장료를 차감하지 않고 게임 내에서 획득한 점수를 나타냅니다.">ⓘ</span></th>
                    <th data-metric="rank">승률</th>
                    <th data-metric="rank">TOP2</th>
                    <th data-metric="rank">TOP4</th>
                    <th data-metric="rank">막금구승률</th>
                    <th data-metric="combat">평균TK</th>
                    <th data-metric="combat">피해량<span class="info-icon" data-tooltip="다른 플레이어에게 준 평균 피해량입니다. 아래는 분당 피해량이며, 피해량을 수집하기 시작한 뒤의 게임만 집계됩니다.">ⓘ</span></th>
                    <th data-metric="gain">이득확률</th>
                    <th data-metric="gain">손실확률</th>
                </tr>
            </thead>
            <tbody>
        `;

        aggregatedData.forEach((item) => {
            const skillTooltip = (item.tactical_skill_tooltip || '').replace(/\n/g, '<br>');
            const tooltipContent = skillTooltip
                ? `<strong>${item.tactical_skill_name} Lv ${item.tactical_skill_level}</strong><br><br>${skillTooltip}`
                : `${item.tactical_skill_name} Lv ${item.tactical_skill_level}`;

            html += `
                <tr class="tactical-skill-row">
                    <td>
                        <div style="display: flex; align-items: center; gap: 5px;">
                            <div class="tooltip-wrap">
                                <img src="/storage/TacticalSkill/${item.tactical_skill_id}.png"
                                     alt="${item.tactical_skill_name}"
                                     class="equipment-icon"
                                     onerror="this.style.display='none'">
                                <span class="tooltip-text">${tooltipContent}</span>
                            </div>
                            ${item.tactical_skill_name} Lv ${item.tactical_skill_level}
                        </div>
                    </td>
                    <td class="number">${formatNumber(item.game_count)}</td>
                    <td class="number">${formatNumber(item.avg_mmr_gain, 1)}</td>
                    <td class="number" data-metric="rank">
                        <div>${formatPercent(item.top1_count_percent)}%</div>
                        <div class="sub-stat">${formatNumber(item.top1_count)}</div>
                    </td>
                    <td class="number" data-metric="rank">
                        <div>${formatPercent(item.top2_count_percent)}%</div>
                        <div class="sub-stat">${formatNumber(item.top2_count)}</div>
                    </td>
                    <td class="number" data-metric="rank">
                        <div>${formatPercent(item.top4_count_percent)}%</div>
                        <div class="sub-stat">${formatNumber(item.top4_count)}</div>
                    </td>
                    <td class="number" data-metric="rank">${formatPercent(item.endgame_win_percent)}%</td>
                    <td class="number" data-metric="combat">${formatNumber(item.avg_team_kill_score, 2)}</td>
                    <td class="number" data-metric="combat">${damageCell(item)}</td>
                    <td class="number" data-metric="gain">
                        <div>${formatPercent(item.positive_game_count_percent)}%</div>
                        <div class="sub-stat">+${formatNumber(item.positive_avg_mmr_gain, 1)}</div>
                    </td>
                    <td class="number" data-metric="gain">
                        <div>${formatPercent(item.negative_game_count_percent)}%</div>
                        <div class="sub-stat">${formatNumber(item.negative_avg_mmr_gain, 1)}</div>
                    </td>
                </tr>
            `;
        });

        html += '</tbody></table></div></div>';
        return html;
    }

    /**
     * 장비 통계 렌더링 (특성 통계와 동일한 열 구성)
     */
    function renderEquipmentSection(data, element) {
        const aggregatedData = data.aggregatedData || {};

        const gradeTranslation = {
            'Mythic': '초월',
            'Legend': '전설',
            'Epic': '영웅',
            'Rare': '희귀',
            'Uncommon': '고급',
            'Common': '일반'
        };

        const grades = ['Mythic', 'Legend', 'Epic'];

        const itemTypeTranslation = {
            'Weapon': '무기',
            'Chest': '옷',
            'Head': '머리',
            'Arm': '팔/장식',
            'Leg': '다리'
        };

        const itemType3Translation = {
            'mt': '운석',
            'tl': '생명의나무',
            'ml': '미스릴',
            'fc': '포스코어',
            'vf': '혈액샘플'
        };

        const itemType3Codes = ['mt', 'tl', 'ml', 'fc', 'vf'];

        let html = '';

        // 탭 링크 생성
        html += '<div class="tabs">';
        const types = ['Weapon', 'Chest', 'Head', 'Arm', 'Leg'];
        types.forEach((type, index) => {
            const tabId = type.toLowerCase() + '-stats';
            const activeClass = index === 0 ? 'active' : '';
            html += `<button class="tab-link ${activeClass}" onclick="openEquipmentTab(event, '${tabId}')">${itemTypeTranslation[type]}</button>`;
        });
        html += '</div>';

        // 각 타입별 탭 컨텐츠
        types.forEach((type, typeIndex) => {
            const equipmentList = aggregatedData[type] || [];
            const tabId = type.toLowerCase() + '-stats';
            const activeClass = typeIndex === 0 ? 'active' : '';

            html += `<div id="${tabId}" class="tab-content ${activeClass}">`;
            html += `<h3>${itemTypeTranslation[type]}</h3>`;

            // 등급 필터
            html += '<div class="grade-filter-container" style="margin-bottom: 10px;">';
            html += '<strong>등급 필터:</strong>';
            grades.forEach(gradeEn => {
                html += `
                    <label style="margin-right: 10px;">
                        <input type="checkbox" class="grade-filter-checkbox" value="${gradeEn}" data-tab-key="${tabId}" checked> ${gradeTranslation[gradeEn]}
                    </label>
                `;
            });
            html += '</div>';

            // 재료 필터
            html += '<div class="type3-filter-container" style="margin-bottom: 10px;">';
            html += '<strong>재료 필터:</strong>';
            html += `
                <label style="margin-right: 10px;">
                    <input type="checkbox" class="type3-filter-checkbox" value="__none__" data-tab-key="${tabId}" checked> 없음
                </label>
            `;
            itemType3Codes.forEach(code => {
                html += `
                    <label style="margin-right: 10px;">
                        <input type="checkbox" class="type3-filter-checkbox" value="${code}" data-tab-key="${tabId}" checked> ${itemType3Translation[code]}
                    </label>
                `;
            });
            html += '</div>';

            // 스크롤 가능한 영역으로 감싸기
            html += '<div class="equipment-scroll-container" style="max-height: 500px; overflow-y: auto; border: 1px solid #333;">';
            html += '<div class="table-wrapper" style="margin: 0;"><table class="sortable-table metric-table">';
            html += `
                <thead style="position: sticky; top: 0; background: #f8f9fa; z-index: 10;">
                    <tr>
                        <th>등급</th>
                        <th>이름</th>
                        <th>사용수</th>
                        <th>평균획득점수<span class="info-icon" data-tooltip="입장료를 차감하지 않고 게임 내에서 획득한 점수를 나타냅니다.">ⓘ</span></th>
                        <th data-metric="rank">승률</th>
                        <th data-metric="rank">TOP2</th>
                        <th data-metric="rank">TOP4</th>
                        <th data-metric="rank">막금구승률</th>
                        <th data-metric="combat">평균TK</th>
                        <th data-metric="combat">피해량<span class="info-icon" data-tooltip="다른 플레이어에게 준 평균 피해량입니다. 아래는 분당 피해량이며, 피해량을 수집하기 시작한 뒤의 게임만 집계됩니다.">ⓘ</span></th>
                        <th data-metric="gain">이득확률</th>
                        <th data-metric="gain">손실확률</th>
                    </tr>
                </thead>
                <tbody>
            `;

            equipmentList.forEach(item => {
                // 장비 정보 툴팁 생성
                const hasStats = item.equipment_stats && Array.isArray(item.equipment_stats) && item.equipment_stats.length > 0;
                const hasSkills = item.equipment_skills && Array.isArray(item.equipment_skills) && item.equipment_skills.length > 0;

                let tooltipContent = '';
                if (hasStats) {
                    item.equipment_stats.forEach(stat => {
                        tooltipContent += `${stat.text}: ${stat.value}<br>`;
                    });
                } else {
                    tooltipContent += '장비 정보 없음';
                }

                if (hasSkills) {
                    tooltipContent += '<br>';
                    item.equipment_skills.forEach((skill, idx) => {
                        tooltipContent += `<strong style="color: #ffd700;">${skill.name}</strong><br>`;
                        tooltipContent += `${skill.description}<br>`;
                        if (idx < item.equipment_skills.length - 1) {
                            tooltipContent += '<br>';
                        }
                    });
                }

                html += `
                    <tr data-equipment-id="${item.equipment_id}" data-grade="${item.item_grade}" data-item-type3="${item.item_type3 || ''}">
                        <td>${gradeTranslation[item.item_grade] || item.item_grade}</td>
                        <td>
                            <div style="display: flex; align-items: center; gap: 5px;">
                                <div class="tooltip-wrap">
                                    <img src="/storage/Equipment/${item.equipment_id}.png"
                                         alt="${item.equipment_name}"
                                         class="equipment-icon"
                                         onerror="this.onerror=null; this.src='/storage/Equipment/default.png';">
                                    <span class="tooltip-text">${tooltipContent}</span>
                                </div>
                                ${item.equipment_name}
                            </div>
                        </td>
                        <td class="number">${formatNumber(item.game_count)}</td>
                        <td class="number">${formatNumber(item.avg_mmr_gain, 1)}</td>
                        <td class="number" data-metric="rank">
                            <div>${formatPercent(item.top1_count_percent)}%</div>
                            <div class="sub-stat">${formatNumber(item.top1_count)}</div>
                        </td>
                        <td class="number" data-metric="rank">
                            <div>${formatPercent(item.top2_count_percent)}%</div>
                            <div class="sub-stat">${formatNumber(item.top2_count)}</div>
                        </td>
                        <td class="number" data-metric="rank">
                            <div>${formatPercent(item.top4_count_percent)}%</div>
                            <div class="sub-stat">${formatNumber(item.top4_count)}</div>
                        </td>
                        <td class="number" data-metric="rank">${formatPercent(item.endgame_win_percent)}%</td>
                        <td class="number" data-metric="combat">${formatNumber(item.avg_team_kill_score, 2)}</td>
                        <td class="number" data-metric="combat">${damageCell(item)}</td>
                        <td class="number" data-metric="gain">
                            <div>${formatPercent(item.positive_game_count_percent)}%</div>
                            <div class="sub-stat">+${formatNumber(item.positive_avg_mmr_gain, 1)}</div>
                        </td>
                        <td class="number" data-metric="gain">
                            <div>${formatPercent(item.negative_game_count_percent)}%</div>
                            <div class="sub-stat">${formatNumber(item.negative_avg_mmr_gain, 1)}</div>
                        </td>
                    </tr>
                `;
            });

            html += '</tbody></table></div></div>';
            html += '</div>'; // tab-content 종료
        });

        element.innerHTML = metricViewBarHtml() + html;

        // 장비 탭 전용 함수 등록 (장비 영역 내에서만 탭 전환)
        window.openEquipmentTab = function(evt, tabName) {
            // 장비 영역 내의 탭만 제어
            const equipmentContainer = element;
            const tabContents = equipmentContainer.querySelectorAll('.tab-content');
            tabContents.forEach(content => {
                content.style.display = 'none';
                content.classList.remove('active');
            });

            const tabLinks = equipmentContainer.querySelectorAll('.tab-link');
            tabLinks.forEach(link => link.classList.remove('active'));

            const targetTab = equipmentContainer.querySelector(`#${tabName}`);
            if (targetTab) {
                targetTab.style.display = 'block';
                targetTab.classList.add('active');
            }
            if (evt && evt.currentTarget) {
                evt.currentTarget.classList.add('active');
            }
        };

        // 등급 필터 이벤트 리스너 추가
        setupGradeFilters(element);

        // 툴팁 포지셔닝 이벤트 추가
        setupTooltips(element);
    }

    /**
     * 시너지 통계 렌더링
     */
    function renderSynergySection(data, element) {
        const synergyList = data.data || [];
        const base = window.baseStats || {};

        if (synergyList.length === 0) {
            element.innerHTML = '<p style="text-align: center; color: #999;">시너지 데이터가 없습니다.</p>';
            return;
        }

        // diff 표시 헬퍼 (higher=좋은방향, 기본 true)
        function diffHtml(val, baseVal, decimals, isPercent, higherIsBetter) {
            if (higherIsBetter === undefined) higherIsBetter = true;
            const diff = val - baseVal;
            if (Math.abs(diff) < 0.01) return '';
            const isPositive = higherIsBetter ? diff > 0 : diff < 0;
            const color = isPositive ? '#4caf50' : '#f44336';
            const sign = diff > 0 ? '+' : '';
            const formatted = sign + Number(diff).toFixed(decimals) + (isPercent ? '%' : '');
            return `<div class="sub-stat" style="color: ${color}; font-weight: bold;">${formatted}</div>`;
        }

        let html = '';
        html += '<div class="equipment-scroll-container" style="max-height: 500px; overflow-y: auto; border: 1px solid #333;">';
        html += '<div class="table-wrapper" style="margin: 0;"><table class="sortable-table metric-table" id="synergyTable">';
        html += `
            <thead style="position: sticky; top: 0; background: #f8f9fa; z-index: 10;">
                <tr>
                    <th class="synergy-rank">순위</th>
                    <th style="width: 120px; min-width: 100px;">캐릭터</th>
                    <th>시너지<span class="info-icon" data-tooltip="이 캐릭터의 평균 획득점수보다 이 파트너와 같은 팀일 때 더 얻는 점수입니다. 게임수가 적으면 0에 가깝게 보정합니다.">ⓘ</span></th>
                    <th>게임수</th>
                    <th>평균획득점수<span class="info-icon" data-tooltip="입장료를 차감하지 않고 게임 내에서 획득한 점수를 나타냅니다.">ⓘ</span></th>
                    <th data-metric="rank">승률</th>
                    <th data-metric="rank">TOP2</th>
                    <th data-metric="rank">TOP4</th>
                    <th data-metric="rank">막금구승률</th>
                    <th data-metric="combat">평균TK</th>
                    <th data-metric="combat">피해량<span class="info-icon" data-tooltip="다른 플레이어에게 준 평균 피해량입니다. 아래는 분당 피해량이며, 피해량을 수집하기 시작한 뒤의 게임만 집계됩니다.">ⓘ</span></th>
                    <th data-metric="gain">이득확률</th>
                    <th data-metric="gain">손실확률</th>
                </tr>
            </thead>
            <tbody>
        `;

        synergyList.forEach((item, index) => {
            const charId = String(item.synergy_character_id).padStart(3, '0');
            const score = item.synergy_score === undefined || item.synergy_score === null ? null : Number(item.synergy_score);
            const scoreClass = score === null ? '' : (score > 0 ? 'synergy-score-positive' : (score < 0 ? 'synergy-score-negative' : ''));
            const scoreText = score === null ? '-' : (score > 0 ? '+' : '') + score.toFixed(1);
            const iconPath = `/storage/Character/icon/${charId}.png`;
            const defaultIcon = '/storage/Character/icon/default.png';
            const weaponType = item.synergy_weapon_type || '';
            const weaponTypeEn = item.synergy_weapon_type_en || weaponType;
            const weaponIconPath = `/storage/Weapon/${weaponTypeEn}.png`;
            const defaultWeaponIcon = '/storage/Weapon/icon/default.png';
            const detailPath = weaponTypeEn && weaponTypeEn !== 'All'
                ? `/detail/${item.synergy_character_name}-${weaponTypeEn}?version=${version}&min_tier=${minTier}`
                : `/detail/${item.synergy_character_name}?version=${version}&min_tier=${minTier}`;

            html += `
                <tr style="cursor: pointer;" onclick="window.location.href='${detailPath}'">
                    <td class="number synergy-rank">${index + 1}</td>
                    <td>
                        <div style="display: flex; align-items: center; gap: 5px;">
                            <div class="icon-container">
                                <img src="${iconPath}"
                                     alt="${item.synergy_character_name}"
                                     class="character-icon"
                                     onerror="this.onerror=null; this.src='${defaultIcon}';">
                                ${weaponType && weaponType !== 'All' ? `<img src="${weaponIconPath}"
                                     alt="${weaponType}"
                                     class="weapon-icon"
                                     onerror="this.onerror=null; this.src='${defaultWeaponIcon}';">` : ''}
                            </div>
                            <div class="character-name-weapon">
                                ${item.synergy_character_name}
                                ${weaponType && weaponType !== 'All' ? `<br><small>${weaponType}</small>` : ''}
                            </div>
                        </div>
                    </td>
                    <td class="number"><span class="synergy-score ${scoreClass}">${scoreText}</span></td>
                    <td class="number">${formatNumber(item.game_count)}</td>
                    <td class="number">
                        ${formatNumber(item.avg_mmr_gain, 1)}
                        ${diffHtml(item.avg_mmr_gain, base.avg_mmr_gain, 1, false, true)}
                    </td>
                    <td class="number" data-metric="rank">
                        <div>${formatPercent(item.top1_count_percent)}%</div>
                        ${diffHtml(item.top1_count_percent, base.top1_count_percent, 2, true, true)}
                    </td>
                    <td class="number" data-metric="rank">
                        <div>${formatPercent(item.top2_count_percent)}%</div>
                        ${diffHtml(item.top2_count_percent, base.top2_count_percent, 2, true, true)}
                    </td>
                    <td class="number" data-metric="rank">
                        <div>${formatPercent(item.top4_count_percent)}%</div>
                        ${diffHtml(item.top4_count_percent, base.top4_count_percent, 2, true, true)}
                    </td>
                    <td class="number" data-metric="rank">
                        ${formatPercent(item.endgame_win_percent)}%
                        ${diffHtml(item.endgame_win_percent, base.endgame_win_percent, 2, true, true)}
                    </td>
                    <td class="number" data-metric="combat">
                        ${formatNumber(item.avg_team_kill_score, 2)}
                        ${diffHtml(item.avg_team_kill_score, base.avg_team_kill_score, 2, false, true)}
                    </td>
                    <td class="number" data-metric="combat">${damageCell(item, base)}</td>
                    <td class="number" data-metric="gain">
                        <div>${formatPercent(item.positive_game_count_percent)}%</div>
                        ${diffHtml(item.positive_game_count_percent, base.positive_game_count_percent, 2, true, true)}
                    </td>
                    <td class="number" data-metric="gain">
                        <div>${formatPercent(item.negative_game_count_percent)}%</div>
                        ${diffHtml(item.negative_game_count_percent, base.negative_game_count_percent, 2, true, false)}
                    </td>
                </tr>
            `;
        });

        html += '</tbody></table></div></div>';

        element.innerHTML = metricViewBarHtml() + html;

        // 툴팁 포지셔닝 이벤트 추가
        setupTooltips(element);
    }

    /**
     * 등급 필터 + 재료 필터 설정
     */
    function setupGradeFilters(container) {
        function applyEquipmentFilters(tabKey) {
            const selectedGrades = Array.from(container.querySelectorAll(`.grade-filter-checkbox[data-tab-key="${tabKey}"]:checked`))
                .map(cb => cb.value);
            const selectedType3 = Array.from(container.querySelectorAll(`.type3-filter-checkbox[data-tab-key="${tabKey}"]:checked`))
                .map(cb => cb.value);

            const tabContent = container.querySelector(`#${tabKey}`);
            if (!tabContent) return;

            const rows = tabContent.querySelectorAll('tbody tr[data-grade]');
            rows.forEach(row => {
                const grade = row.dataset.grade;
                const type3 = row.dataset.itemType3 || '';

                const gradeMatch = selectedGrades.includes(grade);
                // type3가 비어있으면(null) '__none__'으로 매칭
                const type3Value = type3 === '' ? '__none__' : type3;
                const type3Match = selectedType3.includes(type3Value);

                row.style.display = (gradeMatch && type3Match) ? '' : 'none';
            });
        }

        const gradeCheckboxes = container.querySelectorAll('.grade-filter-checkbox');
        gradeCheckboxes.forEach(checkbox => {
            checkbox.addEventListener('change', function() {
                applyEquipmentFilters(this.dataset.tabKey);
            });
        });

        const type3Checkboxes = container.querySelectorAll('.type3-filter-checkbox');
        type3Checkboxes.forEach(checkbox => {
            checkbox.addEventListener('change', function() {
                applyEquipmentFilters(this.dataset.tabKey);
            });
        });
    }

    /**
     * 특성 통계 (탭 메뉴: 특성 조합 통계 + 특성 개별 통계)
     */
    function renderTraitStatsSection(traitsData, combinationsData, element) {
        let html = '';

        // 탭 메뉴
        html += '<div class="tabs">';
        html += '<button class="tab-link active" onclick="openTraitTab(event, \'trait-combination-stats\')">특성 조합</button>';
        html += '<button class="tab-link" onclick="openTraitTab(event, \'trait-individual-stats\')">특성 개별</button>';
        html += '</div>';

        // 특성 조합 통계 탭 (기본 활성화)
        html += '<div id="trait-combination-stats" class="tab-content active">';
        html += renderTraitCombinationsContent(combinationsData);
        html += '</div>';

        // 특성 개별 통계 탭
        html += '<div id="trait-individual-stats" class="tab-content">';
        html += renderTraitsContent(traitsData);
        html += '</div>';

        element.innerHTML = metricViewBarHtml() + html;

        // 탭 전환 함수를 전역으로 등록
        window.openTraitTab = function(evt, tabName) {
            const tabContents = element.querySelectorAll('.tab-content');
            tabContents.forEach(content => content.classList.remove('active'));

            const tabLinks = element.querySelectorAll('.tab-link');
            tabLinks.forEach(link => link.classList.remove('active'));

            element.querySelector(`#${tabName}`).classList.add('active');
            evt.currentTarget.classList.add('active');
        };

        // 필터 이벤트 설정
        setupTraitFilters(element);

        // 툴팁 이벤트 설정
        setupTooltips(element);
    }

    /**
     * 특성 조합 통계 컨텐츠 생성 (상위 12개만 표시)
     */
    function renderTraitCombinationsContent(data) {
        const combinationsData = data.data || [];
        const traits = data.traits || {};

        if (combinationsData.length === 0) {
            return '<p style="text-align: center; color: #999;">집계된 특성 조합 데이터가 없습니다.</p>';
        }

        // 상위 12개만 표시
        const displayData = combinationsData.slice(0, 12);

        let html = '<div class="table-wrapper"><table class="sortable-table metric-table">';
        html += `
            <thead>
                <tr>
                    <th>특성 조합</th>
                    <th>사용수</th>
                    <th>평균획득점수<span class="info-icon" data-tooltip="입장료를 차감하지 않고 게임 내에서 획득한 점수를 나타냅니다.">ⓘ</span></th>
                    <th data-metric="rank">승률</th>
                    <th data-metric="rank">TOP2</th>
                    <th data-metric="rank">TOP4</th>
                    <th data-metric="rank">막금구승률</th>
                    <th data-metric="combat">평균TK</th>
                    <th data-metric="combat">피해량<span class="info-icon" data-tooltip="다른 플레이어에게 준 평균 피해량입니다. 아래는 분당 피해량이며, 피해량을 수집하기 시작한 뒤의 게임만 집계됩니다.">ⓘ</span></th>
                    <th data-metric="gain">이득확률</th>
                    <th data-metric="gain">손실확률</th>
                </tr>
            </thead>
            <tbody id="trait-combination-tbody">
        `;

        displayData.forEach((item, index) => {
            const traitIds = item.trait_ids ? item.trait_ids.split(',') : [];

            // 특성 정렬: 메인 그룹(메인 특성과 같은 카테고리) 먼저, 그 안에서 메인 -> 서브1 -> 서브2
            // 결과: 메인 / (메인그룹)서브1 / (메인그룹)서브2 / (서브그룹)서브1 / (서브그룹)서브2
            const mainTrait = traitIds.map(id => traits[id]).find(t => traitGroupOf(t) === 'main');
            const mainCategory = mainTrait ? mainTrait.category : null;

            // 메인 특성과 같은 카테고리면 0, 아니면 1
            const categoryRank = (trait) => {
                if (!mainCategory || !trait) return 1;
                return trait.category === mainCategory ? 0 : 1;
            };

            const sortedTraitIds = [...traitIds].sort((a, b) => {
                const traitA = traits[a];
                const traitB = traits[b];

                const categoryDiff = categoryRank(traitA) - categoryRank(traitB);
                if (categoryDiff !== 0) return categoryDiff;

                return traitGroupOrder(traitA) - traitGroupOrder(traitB);
            });

            // 특성 아이콘들 생성
            let traitIconsHtml = '<div class="trait-icons-container" style="display: flex; gap: 2px; align-items: center;">';
            sortedTraitIds.forEach(traitId => {
                const trait = traits[traitId];
                const traitName = trait ? trait.name : `특성 ${traitId}`;
                const traitTooltip = trait && trait.tooltip ? trait.tooltip.replace(/\n/g, '<br>') : '';
                const group = traitGroupOf(trait);
                const groupLabel = TRAIT_GROUP_LABELS[group] || '';
                const isMain = group === 'main';
                const iconSize = isMain ? '31px' : '23px';
                const borderStyle = isMain ? 'border: 2px solid #ffd700;' : '';
                const tooltipContent = traitTooltip
                    ? `<strong>${traitName}</strong> (${groupLabel})<br><br>${traitTooltip}`
                    : `${traitName} (${groupLabel})`;
                traitIconsHtml += `
                    <div class="tooltip-wrap">
                        <img src="/storage/Trait/${traitId}.png"
                             alt="${traitName}"
                             class="trait-combination-icon"
                             style="width: ${iconSize}; height: ${iconSize}; ${borderStyle}"
                             onerror="this.style.display='none'">
                        <span class="tooltip-text">${tooltipContent}</span>
                    </div>
                `;
            });
            traitIconsHtml += '</div>';

            html += `
                <tr class="trait-combination-row">
                    <td>${traitIconsHtml}</td>
                    <td class="number">${formatNumber(item.game_count)}</td>
                    <td class="number">${formatNumber(item.avg_mmr_gain, 1)}</td>
                    <td class="number" data-metric="rank">
                        <div>${formatPercent(item.top1_count_percent)}%</div>
                        <div class="sub-stat">${formatNumber(item.top1_count)}</div>
                    </td>
                    <td class="number" data-metric="rank">
                        <div>${formatPercent(item.top2_count_percent)}%</div>
                        <div class="sub-stat">${formatNumber(item.top2_count)}</div>
                    </td>
                    <td class="number" data-metric="rank">
                        <div>${formatPercent(item.top4_count_percent)}%</div>
                        <div class="sub-stat">${formatNumber(item.top4_count)}</div>
                    </td>
                    <td class="number" data-metric="rank">${formatPercent(item.endgame_win_percent)}%</td>
                    <td class="number" data-metric="combat">${formatNumber(item.avg_team_kill_score, 2)}</td>
                    <td class="number" data-metric="combat">${damageCell(item)}</td>
                    <td class="number" data-metric="gain">
                        <div>${formatPercent(item.positive_game_count_percent)}%</div>
                        <div class="sub-stat">+${formatNumber(item.positive_avg_mmr_gain, 1)}</div>
                    </td>
                    <td class="number" data-metric="gain">
                        <div>${formatPercent(item.negative_game_count_percent)}%</div>
                        <div class="sub-stat">${formatNumber(item.negative_avg_mmr_gain, 1)}</div>
                    </td>
                </tr>
            `;
        });

        html += '</tbody></table></div>';

        return html;
    }

    /**
     * 특성 개별 통계 컨텐츠 생성 (전체 표시 + 스크롤 영역)
     */
    function renderTraitsContent(data) {
        const aggregatedData = data.aggregatedData || [];
        const traitCategories = data.traitCategories || [];

        if (aggregatedData.length === 0) {
            return '<p style="text-align: center; color: #999;">집계된 특성 데이터가 없습니다.</p>';
        }

        let html = '';

        // 특성 그룹 필터 (메인 / 서브1 / 서브2)
        html += '<div class="trait-group-filter-container" style="margin-bottom: 10px;">';
        html += '<strong>특성 그룹 필터:</strong>';
        ['main', 'sub1', 'sub2'].forEach(group => {
            html += `
            <label style="margin-right: 10px;">
                <input type="checkbox" class="trait-group-filter-checkbox" value="${group}" checked> ${TRAIT_GROUP_LABELS[group]}
            </label>
            `;
        });
        html += '</div>';

        // 특성 분류 필터
        html += '<div class="trait-category-filter-container" style="margin-bottom: 10px;">';
        html += '<strong>특성 분류 필터:</strong>';
        traitCategories.forEach(category => {
            html += `
                <label style="margin-right: 10px;">
                    <input type="checkbox" class="trait-category-filter-checkbox" value="${category}" checked> ${category}
                </label>
            `;
        });
        html += '</div>';

        // 스크롤 가능한 영역으로 감싸기
        html += '<div class="trait-scroll-container" style="max-height: 500px; overflow-y: auto; border: 1px solid #333;">';
        html += '<div class="table-wrapper" style="margin: 0;"><table class="sortable-table metric-table">';
        html += `
            <thead style="position: sticky; top: 0; background: #f8f9fa; z-index: 10;">
                <tr>
                    <th>특성</th>
                    <th>사용수</th>
                    <th>평균획득점수<span class="info-icon" data-tooltip="입장료를 차감하지 않고 게임 내에서 획득한 점수를 나타냅니다.">ⓘ</span></th>
                    <th data-metric="rank">승률</th>
                    <th data-metric="rank">TOP2</th>
                    <th data-metric="rank">TOP4</th>
                    <th data-metric="rank">막금구승률</th>
                    <th data-metric="combat">평균TK</th>
                    <th data-metric="combat">피해량<span class="info-icon" data-tooltip="다른 플레이어에게 준 평균 피해량입니다. 아래는 분당 피해량이며, 피해량을 수집하기 시작한 뒤의 게임만 집계됩니다.">ⓘ</span></th>
                    <th data-metric="gain">이득확률</th>
                    <th data-metric="gain">손실확률</th>
                </tr>
            </thead>
            <tbody id="trait-tbody">
        `;

        // 전체 데이터 표시 (숨김 없음)
        // 메인 -> 서브1 -> 서브2 순으로 정렬하고, 같은 그룹 안에서는 서버가 준 순서(사용수)를 유지한다.
        const sortedAggregatedData = aggregatedData
            .map((item, index) => ({ item, index }))
            .sort((a, b) => {
                const diff = traitGroupOrder(a.item) - traitGroupOrder(b.item);
                return diff !== 0 ? diff : a.index - b.index;
            })
            .map(entry => entry.item);

        sortedAggregatedData.forEach((item, index) => {
            const traitId = item.trait_id;
            const group = traitGroupOf(item);
            const groupLabel = TRAIT_GROUP_LABELS[group] || '';
            const isMain = group === 'main';
            const iconSize = isMain ? '31px' : '23px';
            const borderStyle = isMain ? 'border: 2px solid #ffd700;' : '';
            const traitTooltip = (item.trait_tooltip || '').replace(/\n/g, '<br>');
            const tooltipContent = traitTooltip
                ? `<strong>${item.trait_name}</strong> (${groupLabel})<br>분류: ${item.trait_category}<br><br>${traitTooltip}`
                : `${item.trait_name} (${groupLabel})<br>분류: ${item.trait_category}`;

            html += `
                <tr class="trait-row" data-category="${item.trait_category}" data-trait-group="${group}">
                    <td>
                        <div style="display: flex; align-items: center; gap: 8px;">
                            <div class="tooltip-wrap">
                                <img src="/storage/Trait/${traitId}.png"
                                     alt="${item.trait_name}"
                                     class="equipment-icon"
                                     style="width: ${iconSize}; height: ${iconSize}; ${borderStyle}"
                                     onerror="this.style.display='none'">
                                <span class="tooltip-text">${tooltipContent}</span>
                            </div>
                            <span>${item.trait_name}</span>
                        </div>
                    </td>
                    <td class="number">${formatNumber(item.game_count)}</td>
                    <td class="number">${formatNumber(item.avg_mmr_gain, 1)}</td>
                    <td class="number" data-metric="rank">
                        <div>${formatPercent(item.top1_count_percent)}%</div>
                        <div class="sub-stat">${formatNumber(item.top1_count)}</div>
                    </td>
                    <td class="number" data-metric="rank">
                        <div>${formatPercent(item.top2_count_percent)}%</div>
                        <div class="sub-stat">${formatNumber(item.top2_count)}</div>
                    </td>
                    <td class="number" data-metric="rank">
                        <div>${formatPercent(item.top4_count_percent)}%</div>
                        <div class="sub-stat">${formatNumber(item.top4_count)}</div>
                    </td>
                    <td class="number" data-metric="rank">${formatPercent(item.endgame_win_percent)}%</td>
                    <td class="number" data-metric="combat">${formatNumber(item.avg_team_kill_score, 2)}</td>
                    <td class="number" data-metric="combat">${damageCell(item)}</td>
                    <td class="number" data-metric="gain">
                        <div>${formatPercent(item.positive_game_count_percent)}%</div>
                        <div class="sub-stat">+${formatNumber(item.positive_avg_mmr_gain, 1)}</div>
                    </td>
                    <td class="number" data-metric="gain">
                        <div>${formatPercent(item.negative_game_count_percent)}%</div>
                        <div class="sub-stat">${formatNumber(item.negative_avg_mmr_gain, 1)}</div>
                    </td>
                </tr>
            `;
        });

        html += '</tbody></table></div></div>';

        return html;
    }

    /**
     * 특성 필터 설정
     */
    function setupTraitFilters(container) {
        const groupCheckboxes = container.querySelectorAll('.trait-group-filter-checkbox');
        const categoryCheckboxes = container.querySelectorAll('.trait-category-filter-checkbox');

        function applyFilters() {
            const selectedGroups = Array.from(container.querySelectorAll('.trait-group-filter-checkbox:checked'))
                .map(cb => cb.value);
            const selectedCategories = Array.from(container.querySelectorAll('.trait-category-filter-checkbox:checked'))
                .map(cb => cb.value);

            const rows = container.querySelectorAll('#trait-tbody .trait-row');
            rows.forEach(row => {
                const category = row.dataset.category;
                const group = row.dataset.traitGroup;

                const categoryMatch = selectedCategories.length === 0 || selectedCategories.includes(category);
                const groupMatch = selectedGroups.length === 0 || selectedGroups.includes(group);

                if (categoryMatch && groupMatch) {
                    row.classList.remove('filtered-hidden');
                } else {
                    row.classList.add('filtered-hidden');
                }
            });
        }

        groupCheckboxes.forEach(cb => cb.addEventListener('change', applyFilters));
        categoryCheckboxes.forEach(cb => cb.addEventListener('change', applyFilters));
    }

    /**
     * 툴팁 포지셔닝 - 화면 경계 체크
     */
    function positionTooltip(wrap, tooltip) {
        const rect = wrap.getBoundingClientRect();
        const viewportWidth = window.innerWidth;
        const viewportHeight = window.innerHeight;
        const tooltipWidth = tooltip.offsetWidth || 250;
        const tooltipHeight = tooltip.offsetHeight || 100;

        let left = rect.left + (rect.width / 2);
        let top = rect.top - 10;

        const halfWidth = tooltipWidth / 2;
        const padding = 10;

        if (left - halfWidth < padding) {
            left = padding + halfWidth;
        } else if (left + halfWidth > viewportWidth - padding) {
            left = viewportWidth - padding - halfWidth;
        }

        if (top - tooltipHeight < padding) {
            top = rect.bottom + 10;
            tooltip.style.transform = 'translate(-50%, 0)';
            tooltip.classList.add('tooltip-bottom');
            tooltip.classList.remove('tooltip-top');
        } else {
            tooltip.style.transform = 'translate(-50%, -100%)';
            tooltip.classList.add('tooltip-top');
            tooltip.classList.remove('tooltip-bottom');
        }

        tooltip.style.left = left + 'px';
        tooltip.style.top = top + 'px';
    }

    /**
     * 툴팁 포지셔닝 설정
     */
    function setupTooltips(container) {
        const tooltipWraps = container.querySelectorAll('.tooltip-wrap');
        tooltipWraps.forEach(wrap => {
            const tooltip = wrap.querySelector('.tooltip-text');
            if (!tooltip) return;

            wrap.addEventListener('mouseenter', function(e) {
                positionTooltip(this, tooltip);
            });

            wrap.addEventListener('touchstart', function(e) {
                document.querySelectorAll('.tooltip-text.touch-visible').forEach(t => {
                    if (t !== tooltip) {
                        t.classList.remove('touch-visible');
                    }
                });
                positionTooltip(this, tooltip);
                tooltip.classList.toggle('touch-visible');
            }, { passive: true });
        });
    }

    /**
     * Helper: 숫자 포맷팅
     */
    /** 지표 묶음 전환 칩 (public/js/metric-view.js). 페이지 안 모든 표가 같은 묶음을 따른다 */
    function metricViewBarHtml() {
        return typeof window.metricViewBar === 'function' ? window.metricViewBar() : '';
    }

    /**
     * 피해량 칸: 평균 피해량 + 아래 분당 피해량. 수집 전 게임만 있으면 '-'
     * base 를 주면(시너지 표) 이 캐릭터 평균 대비 차이를 색으로 덧붙인다
     */
    function damageCell(item, base) {
        if (item.avg_damage === null || item.avg_damage === undefined) return '-';
        let html = `<div>${formatNumber(item.avg_damage)}</div>`;
        if (base && base.avg_damage !== null && base.avg_damage !== undefined) {
            const diff = item.avg_damage - base.avg_damage;
            if (Math.abs(diff) >= 1) {
                const color = diff > 0 ? '#4caf50' : '#f44336';
                html += `<div class="sub-stat" style="color: ${color}; font-weight: bold;">${diff > 0 ? '+' : ''}${formatNumber(diff)}</div>`;
            }
        }
        if (item.avg_damage_per_min !== null && item.avg_damage_per_min !== undefined) {
            html += `<div class="sub-stat">분당 ${formatNumber(item.avg_damage_per_min)}</div>`;
        }
        return html;
    }

    function formatNumber(value, decimals = 0) {
        if (value === null || value === undefined) return '0';
        return Number(value).toLocaleString('en-US', {
            minimumFractionDigits: decimals,
            maximumFractionDigits: decimals
        });
    }

    /**
     * Helper: 퍼센트 포맷팅
     */
    function formatPercent(value) {
        return formatNumber(value, 2);
    }

    /**
     * 순위 통계 / 스킬 순서 / 패치 히스토리 탭 전환
     */
    window.openRankSectionTab = function(evt, tabName) {
        const container = document.getElementById('rank-patch-section');
        if (!container) return;

        // 탭 안쪽 요소는 건드리지 않도록 직계 자식만 전환한다
        container.querySelectorAll(':scope > .tab-content').forEach(content => {
            content.classList.remove('active');
        });
        container.querySelectorAll(':scope > .tabs > .tab-link').forEach(link => {
            link.classList.remove('active');
        });

        const target = container.querySelector('#' + tabName);
        if (target) target.classList.add('active');
        if (evt && evt.currentTarget) evt.currentTarget.classList.add('active');

        if (tabName === 'patch-history-content') {
            const patchContainer = container.querySelector('#patch-history-content');
            if (patchContainer && patchContainer.dataset.patchHistoryLoaded !== 'true') {
                loadPatchHistory(patchContainer);
            }
        }

        if (tabName === 'skill-order-content') {
            const skillContainer = container.querySelector('#skill-order-content');
            if (skillContainer && skillContainer.dataset.skillOrderLoaded !== 'true') {
                loadSkillOrders(skillContainer);
            }
        }
    };

    /**
     * 스킬 마스터 순서 통계
     *
     * 순서 문자열은 마스터한 순서대로의 스킬 슬롯 번호다. (1:T 2:Q 3:W 4:E, 예: 231 = Q W T)
     * 마스터 = Q/W/E 5레벨, T 2레벨. R 은 레벨이 고정이라 뺀다.
     */
    const SKILL_SLOT_KEYS = { 1: 'T', 2: 'Q', 3: 'W', 4: 'E' };
    const SKILL_MASTER_TABS = [
        { count: 2, label: '2개 마스터' },
        { count: 3, label: '3개 마스터' },
        { count: 4, label: '4개 마스터' },
    ];
    /** 사용수 상위 몇 개만 보여줄지 (서버도 같은 개수만 준다) */
    const SKILL_ORDER_MAX_ROWS = 10;

    async function loadSkillOrders(element) {
        showLoading(element);
        try {
            const response = await fetch(`/api/detail/${types}/skill-orders?version=${version}&min_tier=${minTier}`);
            if (!response.ok) throw new Error(`HTTP error! status: ${response.status}`);
            const data = await response.json();
            renderSkillOrderSection(data, element);
        } catch (error) {
            console.error('Error loading skill orders:', error);
            showError(element, `스킬 순서를 불러오는데 실패했습니다: ${error.message}`);
        }
    }

    function renderSkillOrderSequence(order) {
        const keys = order.split('').map(slot => SKILL_SLOT_KEYS[slot] || '?');
        const html = keys.map((key, index) => {
            const keyClass = key === '?' ? 'skill-key-unknown' : `skill-key-${key.toLowerCase()}`;
            return `<span class="skill-key ${keyClass}" title="${index + 1}번째 마스터: ${key}">${key}</span>`;
        }).join('<span class="skill-master-arrow">›</span>');
        return `<div class="skill-master-seq">${html}</div>`;
    }

    function renderSkillOrderTable(data) {
        // 서버가 사용수(game_count) 내림차순으로 준다
        const rows = (data.data || []).slice(0, SKILL_ORDER_MAX_ROWS);

        let html = '<div class="table-wrapper"><table class="sortable-table metric-table skill-order-table">';
        html += `
            <thead>
                <tr>
                    <th>마스터 순서</th>
                    <th>픽률</th>
                    <th>평균획득점수<span class="info-icon" data-tooltip="입장료를 차감하지 않고 게임 내에서 획득한 점수를 나타냅니다.">ⓘ</span></th>
                    <th data-metric="rank">승률</th>
                    <th data-metric="rank">TOP2</th>
                    <th data-metric="rank">TOP4</th>
                    <th data-metric="rank">막금구승률</th>
                    <th data-metric="combat">평균TK</th>
                    <th data-metric="combat">피해량<span class="info-icon" data-tooltip="다른 플레이어에게 준 평균 피해량입니다. 아래는 분당 피해량이며, 피해량을 수집하기 시작한 뒤의 게임만 집계됩니다.">ⓘ</span></th>
                    <th data-metric="gain">이득확률</th>
                    <th data-metric="gain">손실확률</th>
                </tr>
            </thead>
            <tbody>
        `;

        rows.forEach(item => {
            html += `
                <tr class="skill-order-row">
                    <td>${renderSkillOrderSequence(String(item.skill_order))}</td>
                    <td class="number">
                        <div>${formatPercent(item.game_count_percent)}%</div>
                        <div class="sub-stat">${formatNumber(item.game_count)}</div>
                    </td>
                    <td class="number">${formatNumber(item.avg_mmr_gain, 1)}</td>
                    <td class="number" data-metric="rank">
                        <div>${formatPercent(item.top1_count_percent)}%</div>
                        <div class="sub-stat">${formatNumber(item.top1_count)}</div>
                    </td>
                    <td class="number" data-metric="rank">
                        <div>${formatPercent(item.top2_count_percent)}%</div>
                        <div class="sub-stat">${formatNumber(item.top2_count)}</div>
                    </td>
                    <td class="number" data-metric="rank">
                        <div>${formatPercent(item.top4_count_percent)}%</div>
                        <div class="sub-stat">${formatNumber(item.top4_count)}</div>
                    </td>
                    <td class="number" data-metric="rank">${formatPercent(item.endgame_win_percent)}%</td>
                    <td class="number" data-metric="combat">${formatNumber(item.avg_team_kill_score, 2)}</td>
                    <td class="number" data-metric="combat">${damageCell(item)}</td>
                    <td class="number" data-metric="gain">
                        <div>${formatPercent(item.positive_game_count_percent)}%</div>
                        <div class="sub-stat">+${formatNumber(item.positive_avg_mmr_gain, 1)}</div>
                    </td>
                    <td class="number" data-metric="gain">
                        <div>${formatPercent(item.negative_game_count_percent)}%</div>
                        <div class="sub-stat">${formatNumber(item.negative_avg_mmr_gain, 1)}</div>
                    </td>
                </tr>
            `;
        });

        html += '</tbody></table></div>';

        return html;
    }

    function renderSkillOrderSection(data, element) {
        const masters = (data && data.masters) || {};
        const tabs = SKILL_MASTER_TABS.filter(tab => masters[tab.count] && (masters[tab.count].data || []).length > 0);

        element.dataset.skillOrderLoaded = 'true';

        if (tabs.length === 0) {
            element.innerHTML = '<p style="text-align: center; color: #999; padding: 20px;">집계된 스킬 순서 데이터가 없습니다.</p>';
            return;
        }

        let html = '<div class="skill-master-switch">';
        tabs.forEach((tab, index) => {
            html += `<button type="button" class="skill-master-button${index === 0 ? ' active' : ''}" data-count="${tab.count}">${tab.label}</button>`;
        });
        html += '</div>';

        tabs.forEach((tab, index) => {
            html += `<div class="skill-order-panel${index === 0 ? ' active' : ''}" data-count="${tab.count}">`;
            html += renderSkillOrderTable(masters[tab.count]);
            html += '</div>';
        });

        element.innerHTML = metricViewBarHtml() + html;

        element.querySelectorAll('.skill-master-button').forEach(button => {
            button.addEventListener('click', function() {
                const count = this.dataset.count;
                element.querySelectorAll('.skill-master-button').forEach(b => b.classList.toggle('active', b === this));
                element.querySelectorAll('.skill-order-panel').forEach(panel => {
                    panel.classList.toggle('active', panel.dataset.count === count);
                });
            });
        });
    }

    /**
     * 패치 히스토리 로드
     */
    async function loadPatchHistory(element) {
        showLoading(element);
        try {
            const response = await fetch(`/api/detail/${types}/patch-history`);
            if (!response.ok) throw new Error(`HTTP error! status: ${response.status}`);
            const data = await response.json();
            renderPatchHistorySection(data, element);
        } catch (error) {
            console.error('Error loading patch history:', error);
            showError(element, `패치 히스토리를 불러오는데 실패했습니다: ${error.message}`);
        }
    }

    /**
     * 패치 히스토리 렌더링
     * 최신 버전부터 연속 버프/너프 streak 계산 후 배지 표시
     */
    function renderPatchHistorySection(data, element) {
        const versions = data.data || [];

        if (versions.length === 0) {
            element.innerHTML = '<p style="text-align: center; color: #999; padding: 20px;">패치 기록이 없습니다.</p>';
            element.dataset.patchHistoryLoaded = 'true';
            return;
        }

        const patchTypeColors = {
            '버프': '#4caf50',
            '너프': '#f44336',
            '조정': '#ff9800',
            '리워크': '#9c27b0',
            '신규': '#2196f3',
            '삭제': '#795548'
        };

        // 현재 페이지의 weapon_type 추출 (URL: "캐릭터명-무기명")
        const urlParts = types.split('-');
        const currentWeaponType = urlParts.length > 1 ? urlParts.slice(1).join('-') : null;

        // 현재 무기에 해당하는 노트만 필터 (weapon_type=null은 전 무기 공통)
        function filterNotes(notes) {
            if (!currentWeaponType) return notes;
            return notes.filter(n => !n.weapon_type_en || n.weapon_type_en === currentWeaponType);
        }

        // 연속 버프/너프 streak 계산 (현재 무기 기준)
        function getVersionType(notes) {
            const relevant = filterNotes(notes);
            const hasBuff = relevant.some(n => n.patch_type === '버프');
            const hasNerf = relevant.some(n => n.patch_type === '너프');
            if (hasBuff && !hasNerf) return '버프';
            if (hasNerf && !hasBuff) return '너프';
            return null;
        }

        let streak = 0;
        let streakType = null;
        for (const ver of versions) {
            if (filterNotes(ver.patch_notes).length === 0) continue;
            const vType = getVersionType(ver.patch_notes);
            if (streak === 0 && vType) {
                streakType = vType;
                streak = 1;
            } else if (vType === streakType) {
                streak++;
            } else {
                break;
            }
        }

        let html = '';

        // streak 배지 (2연속 이상만 표시)
        if (streak >= 2 && streakType) {
            const streakColor = streakType === '버프' ? '#4caf50' : '#f44336';
            html += `
                <div style="margin-bottom: 14px; padding: 10px 14px; background: ${streakColor}18; border: 1px solid ${streakColor}55; border-radius: 6px; display: flex; align-items: center; gap: 10px;">
                    <span style="background: ${streakColor}; color: #fff; padding: 3px 10px; border-radius: 4px; font-weight: bold; font-size: 0.9em;">${streak}연속 ${streakType}</span>
                    <span style="font-size: 0.85em; color: #555;">최근 ${streak}개 패치 연속 ${streakType}</span>
                </div>
            `;
        }

        versions.forEach(ver => {
            const relevantNotes = filterNotes(ver.patch_notes);
            if (relevantNotes.length === 0) return;

            const vType = getVersionType(ver.patch_notes);
            const vTypeColor = vType ? patchTypeColors[vType] : '#888';
            const vTypeBorder = vType ? vTypeColor : '#ccc';

            html += `<div class="patch-history-version" style="margin-bottom: 14px;">`;
            html += `<div style="font-weight: bold; font-size: 0.92em; padding: 6px 10px; background: #f0f0f0; border-left: 3px solid ${vTypeBorder}; margin-bottom: 6px; display: flex; align-items: center; gap: 8px;">`;
            html += `<span>${ver.version}</span>`;
            if (ver.start_date) {
                html += `<span style="font-weight: normal; color: #888; font-size: 0.88em;">${ver.start_date}</span>`;
            }
            if (vType) {
                html += `<span style="background: ${vTypeColor}; color: #fff; padding: 1px 7px; border-radius: 3px; font-size: 0.8em; margin-left: auto;">${vType}</span>`;
            }
            html += `</div>`;

            relevantNotes.forEach(note => {
                const color = patchTypeColors[note.patch_type] || '#555';
                html += `<div style="display: flex; gap: 8px; padding: 5px 10px; border-bottom: 1px solid #eee; align-items: flex-start;">`;
                html += `<span style="background: ${color}; color: #fff; padding: 2px 7px; border-radius: 3px; font-size: 0.78em; white-space: nowrap; flex-shrink: 0; margin-top: 1px;">${note.patch_type}</span>`;
                if (note.weapon_type || note.skill_type) {
                    const tag = note.weapon_type || note.skill_type;
                    html += `<span style="color: #888; font-size: 0.82em; white-space: nowrap; flex-shrink: 0; margin-top: 2px;">[${tag}]</span>`;
                }
                html += `<span style="font-size: 0.88em; line-height: 1.5;">${(note.content || '').replace(/\n/g, '<br>')}</span>`;
                html += `</div>`;
            });

            html += `</div>`;
        });

        element.innerHTML = `<div style="max-height: 500px; overflow-y: auto; border: 1px solid #ddd; padding: 12px;">${html}</div>`;
        element.dataset.patchHistoryLoaded = 'true';
    }

    // 필터 변경 시 페이지 리로드 (기존 동작 유지)
    const versionFilter = document.getElementById('sel-version-filter');
    const tierFilter = document.getElementById('sel-tier-filter');

    if (versionFilter) {
        versionFilter.addEventListener('change', function() {
            const newVersion = this.value;
            const currentTier = tierFilter?.value || minTier;
            window.location.href = `${window.location.pathname}?version=${newVersion}&min_tier=${currentTier}`;
        });
    }

    if (tierFilter) {
        tierFilter.addEventListener('change', function() {
            const newTier = this.value;
            const currentVersion = versionFilter?.value || version;
            window.location.href = `${window.location.pathname}?version=${currentVersion}&min_tier=${newTier}`;
        });
    }
});
