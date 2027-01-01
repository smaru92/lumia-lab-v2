/**
 * 지표 묶음 전환 (전체 / 순위 / 전투 / 손익)
 *
 * 표의 지표 칸(th/td)에 data-metric="rank|combat|gain" 을 달아 두면,
 * 고른 묶음 외의 칸은 CSS 로 숨긴다 (common.css, html[data-metric-view]).
 * 이름·티어·픽률·평균획득점수처럼 data-metric 이 없는 칸은 항상 보인다.
 *
 * - 한 페이지의 모든 표가 같은 묶음을 따른다 (어느 표의 칩을 눌러도 같이 바뀐다)
 * - 고른 묶음은 브라우저에 저장돼 다음 방문에도 유지된다
 * - 칸을 지우지 않고 숨기기만 하므로 cellIndex 기반 정렬은 그대로 동작한다
 */
(function () {
    var STORAGE_KEY = 'metricView';
    var VIEWS = [
        { key: 'all', label: '전체' },
        { key: 'rank', label: '순위' },
        { key: 'combat', label: '전투' },
        { key: 'gain', label: '손익' },
    ];
    var VALID = VIEWS.map(function (v) { return v.key; });

    function currentView() {
        var saved = null;
        try {
            saved = window.localStorage.getItem(STORAGE_KEY);
        } catch (e) { /* 저장소를 못 쓰는 환경 */ }
        return VALID.indexOf(saved) >= 0 ? saved : 'all';
    }

    function applyView(view) {
        document.documentElement.setAttribute('data-metric-view', view);
        var buttons = document.querySelectorAll('.metric-view-bar button[data-view]');
        for (var i = 0; i < buttons.length; i++) {
            var active = buttons[i].getAttribute('data-view') === view;
            buttons[i].classList.toggle('active', active);
            buttons[i].setAttribute('aria-pressed', active ? 'true' : 'false');
        }
    }

    /** 동적으로 그리는 표(detail-lazy.js)에서 쓰는 칩 HTML */
    window.metricViewBar = function () {
        var view = currentView();
        return '<div class="metric-view-bar" role="group" aria-label="표시할 지표">'
            + VIEWS.map(function (v) {
                var active = v.key === view;
                return '<button type="button" data-view="' + v.key + '"'
                    + (active ? ' class="active"' : '')
                    + ' aria-pressed="' + (active ? 'true' : 'false') + '">' + v.label + '</button>';
            }).join('')
            + '</div>';
    };

    document.addEventListener('click', function (e) {
        var button = e.target.closest ? e.target.closest('.metric-view-bar button[data-view]') : null;
        if (!button) return;
        var view = button.getAttribute('data-view');
        try {
            window.localStorage.setItem(STORAGE_KEY, view);
        } catch (err) { /* 저장 못 해도 이번 화면에는 적용 */ }
        applyView(view);
    });

    applyView(currentView());
})();
