{{-- 지표 묶음 전환 칩 (public/js/metric-view.js). 표의 지표 칸에 data-metric="rank|combat|gain" 을 단다 --}}
<div class="metric-view-bar" role="group" aria-label="표시할 지표">
    <button type="button" data-view="all" class="active" aria-pressed="true">전체</button>
    <button type="button" data-view="rank" aria-pressed="false">순위</button>
    <button type="button" data-view="combat" aria-pressed="false">전투</button>
    <button type="button" data-view="gain" aria-pressed="false">손익</button>
</div>
