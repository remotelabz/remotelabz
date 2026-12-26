(function () {
    var config = document.getElementById('update-page');
    if (!config) {
        return;
    }

    var statusUrl = config.dataset.statusUrl;
    var checkUrl = config.dataset.checkUrl;
    var checkToken = config.dataset.checkToken;
    var updateModal = new bootstrap.Modal(document.getElementById('updateConfirmModal'));
    var sawRunning = false; // a-t-on observé au moins un état « running » ?
    var lastCheckedAt = null;

    function stateBadge(state) {
        var map = {
            running: ['text-bg-warning', 'updating'],
            done: ['text-bg-success', 'done'],
            error: ['text-bg-danger', 'error'],
            idle: ['text-bg-secondary', 'up to date / not started']
        };
        var entry = map[state] || map.idle;
        return [entry[0], entry[1]];
    }

    function renderFrontResult(front) {
        var el = document.getElementById('front-result');
        if (!el) return;
        if (front.state === 'running') {
            el.className = 'alert alert-warning';
            el.textContent = 'Front update in progress…';
        } else if (front.state === 'done') {
            el.className = 'alert alert-success';
            el.textContent = 'Front update completed successfully.';
        } else if (front.state === 'error') {
            el.className = 'alert alert-danger';
            el.textContent = 'Front update failed'
                + (front.exit_code !== undefined && front.exit_code !== null
                    ? ' (exit code ' + front.exit_code + ')' : '')
                + '. See the log below.';
        } else {
            el.style.display = 'none';
            return;
        }
        el.style.display = '';
    }

    function setFrontState(front) {
        var state = front.state;
        var logTail = front.log_tail;
        var badge = stateBadge(state);
        var el = document.getElementById('front-state');
        el.className = 'badge ' + badge[0];
        el.textContent = badge[1];
        renderFrontResult(front);
        if (logTail && state !== 'idle') {
            document.getElementById('front-log').textContent = logTail;
            document.getElementById('front-log-box').style.display = '';
        }
    }

    function setWorkerState(ip, state, logTail) {
        var row = document.getElementById('worker-row-' + ip);
        if (!row) return;
        var badgeEl = row.querySelector('td:nth-child(4) .badge');
        if (badgeEl) {
            var badge = stateBadge(state);
            badgeEl.className = 'badge ' + badge[0];
            badgeEl.textContent = badge[1];
        }
        var logRow = document.getElementById('worker-log-row-' + ip);
        var logEl = document.getElementById('worker-log-' + ip);
        if (!logRow || !logEl) return;
        if (logTail && state !== 'idle') {
            logEl.textContent = logTail;
            logRow.style.display = '';
        } else {
            logRow.style.display = 'none';
        }
    }

    function isAnyRunning(data) {
        if (data.front.front.state === 'running') return true;
        for (var ip in data.front.workers) {
            if (data.front.workers[ip].status.state === 'running') return true;
        }
        return false;
    }

    function renderButtons(data) {
        var frontRunning = data.front.front.state === 'running';
        document.querySelectorAll('button[data-target^="worker_"]').forEach(function (btn) {
            var w = data.front.workers[btn.getAttribute('data-worker-ip')];
            var updatable = w && w.available && w.reachable && w.status.state !== 'running';
            btn.disabled = frontRunning || !updatable;
            btn.title = frontRunning ? 'Update the front first' : '';
        });
        document.getElementById('btn-update-front').disabled = frontRunning;
    }

    // Un seul check au chargement : on n'engage le polling que si une update
    // est effectivement en cours (évite tout reload inutile).
    fetch(statusUrl, { headers: { 'Accept': 'application/json' } })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            lastCheckedAt = data.checked_at ?? null;
            setFrontState(data.front.front);
            for (var ip in data.front.workers) {
                setWorkerState(ip, data.front.workers[ip].status.state, data.front.workers[ip].log_tail);
            }
            renderButtons(data);
            if (isAnyRunning(data)) {
                sawRunning = true;
                setTimeout(check, 5000);
            }
        });

    function check() {
        fetch(statusUrl, { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                lastCheckedAt = data.checked_at ?? lastCheckedAt;
                setFrontState(data.front.front);
                for (var ip in data.front.workers) {
                    setWorkerState(ip, data.front.workers[ip].status.state, data.front.workers[ip].log_tail);
                }
                renderButtons(data);

                if (isAnyRunning(data)) {
                    sawRunning = true;
                    setTimeout(check, 5000);
                } else if (sawRunning) {
                    // Une update s'est terminée : on relance le check de
                    // version (fork, ~2-5 s) puis on resynchronise la page.
                    fetch(checkUrl, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: '_token=' + encodeURIComponent(checkToken)
                    });
                    sawRunning = false;
                    setTimeout(function () { window.location.reload(); }, 4000);
                }
            })
            .catch(function () {
                // Erreur réseau : on réessaie pour ne pas abandonner le suivi.
                if (sawRunning) {
                    setTimeout(check, 5000);
                }
            });
    }

    function pollCheckResult(previousCheckedAt, attempts) {
        fetch(statusUrl, { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data.checked_at && data.checked_at !== previousCheckedAt) {
                    window.location.reload();
                    return;
                }
                if (attempts >= 15) {
                    window.location.reload();
                    return;
                }
                setTimeout(function () { pollCheckResult(previousCheckedAt, attempts + 1); }, 1000);
            })
            .catch(function () {
                setTimeout(function () { pollCheckResult(previousCheckedAt, attempts + 1); }, 1000);
            });
    }

    var checkBtn = document.getElementById('btn-check-update');
    if (checkBtn) {
        checkBtn.addEventListener('click', function () {
            var originalHtml = checkBtn.innerHTML;
            var previousCheckedAt = lastCheckedAt;
            checkBtn.disabled = true;
            checkBtn.innerHTML = '<i class="fas fa-sync-alt fa-spin"></i> Checking…';
            fetch(checkUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: '_token=' + encodeURIComponent(checkToken)
            })
                .then(function () { pollCheckResult(previousCheckedAt, 0); })
                .catch(function () {
                    checkBtn.disabled = false;
                    checkBtn.innerHTML = originalHtml;
                });
        });
    }

    document.querySelectorAll('button[data-target]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var target = btn.getAttribute('data-target');
            var text = document.getElementById('updateConfirmText');
            if (target === 'front') {
                text.textContent = 'Launch the front update? '
                    + 'The web page will be unavailable for a few minutes '
                    + '(composer, migrations, service restart).';
            } else {
                var ip = btn.getAttribute('data-worker-ip');
                text.textContent = 'Launch the update for worker ' + ip + '? '
                    + 'Running instances will not be restarted, '
                    + 'only the remotelabz-worker service will be restarted.';
            }
            document.getElementById('updateTarget').value = target;
            updateModal.show();
        });
    });
})();
