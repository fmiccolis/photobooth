/*
 * Shows the remaining prints (or media level) reported by CUPS on the start and
 * result screens, highlighted when they reach the warning threshold.
 *
 * Needs:
 * - jQuery
 * - the badge rendered by template/components/printremaining.php (one per stage)
 */
const printRemaining = (function () {
    const refreshInterval = 60 * 1000;
    // While printing is blocked the server may read new media straight from the printer
    const blockedRefreshInterval = 15 * 1000;
    // Gutenprint updates CUPS when a job starts and after each printed page
    const afterPrintDelays = [15 * 1000, 45 * 1000];
    const badge = $('[data-print-remaining]');
    const api = {};
    let blockedRefresh = null;

    api.refresh = function () {
        $.ajax({
            url: environment.publicFolders.api + '/printRemaining.php',
            method: 'GET',
            cache: false,
            dataType: 'json'
        })
            .done(api.render)
            .fail(function () {
                badge.addClass('hidden');
            });
    };

    api.render = function (data) {
        if (!data || data.status !== 'ok') {
            badge.addClass('hidden');

            return;
        }

        const isPercent = data.type === 'percent';
        const label =
            isPercent && data.name ? data.name + ':' : badge.data(isPercent ? 'label-percent' : 'label-prints');
        badge.find('.print-remaining__label').text(label);
        // After "Media replaced" the printer reports the new media only with the next job
        const value = data.awaiting ? '–' : data.value;
        badge.find('.print-remaining__value').text(isPercent && !data.awaiting ? value + '%' : value);
        badge.toggleClass('print-remaining--warning', data.warning === true);
        badge.removeClass('hidden');

        clearTimeout(blockedRefresh);
        if (data.awaiting || (data.type === 'prints' && data.value === 0)) {
            blockedRefresh = setTimeout(api.refresh, blockedRefreshInterval);
        }
    };

    api.init = function () {
        if (badge.length === 0) {
            return;
        }

        api.refresh();
        setInterval(api.refresh, refreshInterval);
        document.addEventListener('photobooth.printed', function () {
            afterPrintDelays.forEach((delay) => setTimeout(api.refresh, delay));
        });
    };

    return api;
})();

$(function () {
    printRemaining.init();
});
