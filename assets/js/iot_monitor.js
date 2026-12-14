// Nature's Touch Connect — Admin IoT Telemetry & RFID Attendance Controller
(function () {
    'use strict';

    let currentRange = '24h';
    let currentDate = '';
    let allAttendanceLogs = [];
    let tempChart = null;
    let humChart = null;
    let pollTimer = null;

    function esc(str) {
        const div = document.createElement('div');
        div.appendChild(document.createTextNode(String(str ?? '')));
        return div.innerHTML;
    }

    function formatShortTime(mysqlTs) {
        if (!mysqlTs) return '--';
        const d = new Date(String(mysqlTs).replace(' ', 'T'));
        if (isNaN(d.getTime())) return String(mysqlTs);
        return d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    }

    function formatFullDateTime(mysqlTs) {
        if (!mysqlTs) return { date: '--', time: '' };
        const d = new Date(String(mysqlTs).replace(' ', 'T'));
        if (isNaN(d.getTime())) return { date: String(mysqlTs), time: '' };
        return {
            date: d.toLocaleDateString([], { month: 'short', day: '2-digit', year: 'numeric' }),
            time: d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' })
        };
    }

    function getInitials(name) {
        const parts = String(name || 'U').trim().split(/\s+/);
        let init = '';
        for (let i = 0; i < parts.length && init.length < 2; i++) {
            if (parts[i]) init += parts[i][0];
        }
        return (init || 'U').toUpperCase();
    }

    window.switchIotTab = function (btnId) {
        const btn = document.getElementById(btnId);
        if (btn && typeof bootstrap !== 'undefined' && bootstrap.Tab) {
            bootstrap.Tab.getOrCreateInstance(btn).show();
        }
    };

    function renderCharts(series) {
        if (typeof Chart === 'undefined') return;
        const labels = (series && series.labels) || [];
        const temps  = (series && series.temperatures) || [];
        const hums   = (series && series.humidities) || [];

        const noDataTip = document.getElementById('iotNoDataTip');
        if (noDataTip) {
            noDataTip.style.display = labels.length === 0 ? 'block' : 'none';
        }

        const reducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        const commonOpts = {
            responsive: true,
            maintainAspectRatio: false,
            animation: reducedMotion ? false : { duration: 420 },
            interaction: { mode: 'index', intersect: false },
            plugins: {
                legend: { display: false },
                tooltip: {
                    backgroundColor: '#0F291E',
                    titleColor: '#FCE9C8',
                    bodyColor: '#FFFDF9',
                    padding: 10,
                    cornerRadius: 10
                }
            },
            scales: {
                x: {
                    grid: { display: false },
                    ticks: {
                        color: '#5A655C',
                        maxTicksLimit: 7,
                        font: { family: "'JetBrains Mono', monospace", size: 11 }
                    }
                }
            }
        };

        const tempCanvas = document.getElementById('iotTempChart');
        if (tempCanvas) {
            const ctx = tempCanvas.getContext('2d');
            const grad = ctx.createLinearGradient(0, 0, 0, 260);
            grad.addColorStop(0, 'rgba(180, 105, 14, 0.26)');
            grad.addColorStop(1, 'rgba(180, 105, 14, 0.01)');

            if (tempChart) {
                tempChart.data.labels = labels;
                tempChart.data.datasets[0].data = temps;
                tempChart.update();
            } else {
                tempChart = new Chart(ctx, {
                    type: 'line',
                    data: {
                        labels: labels,
                        datasets: [{
                            label: 'Temperature (°C)',
                            data: temps,
                            borderColor: '#8C4A27',
                            backgroundColor: grad,
                            borderWidth: 2.5,
                            pointRadius: labels.length <= 20 ? 3.5 : 0,
                            pointHoverRadius: 5,
                            pointBackgroundColor: '#D49A4A',
                            fill: true,
                            tension: 0.35
                        }]
                    },
                    options: Object.assign({}, commonOpts, {
                        scales: Object.assign({}, commonOpts.scales, {
                            y: {
                                grid: { color: 'rgba(27, 67, 50, 0.07)' },
                                ticks: {
                                    color: '#5A655C',
                                    font: { family: "'JetBrains Mono', monospace", size: 11 },
                                    callback: (v) => `${v}°C`
                                }
                            }
                        })
                    })
                });
            }
        }

        const humCanvas = document.getElementById('iotHumChart');
        if (humCanvas) {
            const ctx = humCanvas.getContext('2d');
            const grad = ctx.createLinearGradient(0, 0, 0, 260);
            grad.addColorStop(0, 'rgba(27, 67, 50, 0.26)');
            grad.addColorStop(1, 'rgba(27, 67, 50, 0.01)');

            if (humChart) {
                humChart.data.labels = labels;
                humChart.data.datasets[0].data = hums;
                humChart.update();
            } else {
                humChart = new Chart(ctx, {
                    type: 'line',
                    data: {
                        labels: labels,
                        datasets: [{
                            label: 'Humidity (%)',
                            data: hums,
                            borderColor: '#1B4332',
                            backgroundColor: grad,
                            borderWidth: 2.5,
                            pointRadius: labels.length <= 20 ? 3.5 : 0,
                            pointHoverRadius: 5,
                            pointBackgroundColor: '#7FA065',
                            fill: true,
                            tension: 0.35
                        }]
                    },
                    options: Object.assign({}, commonOpts, {
                        scales: Object.assign({}, commonOpts.scales, {
                            y: {
                                suggestedMin: 20,
                                suggestedMax: 100,
                                grid: { color: 'rgba(27, 67, 50, 0.07)' },
                                ticks: {
                                    color: '#5A655C',
                                    font: { family: "'JetBrains Mono', monospace", size: 11 },
                                    callback: (v) => `${v}%`
                                }
                            }
                        })
                    })
                });
            }
        }
    }

    function renderSummary(data) {
        const latest = data.latest || {};
        const stats = data.stats || {};
        const shift = (data.attendance && data.attendance.summary) || { in_count: 0, enrolled_count: 0, on_duty: [] };
        const comfort = latest.comfort || { label: 'Sensor Standby', tone: 'neutral', icon: 'bi-broadcast', advice: '' };

        const statusBadge = document.getElementById('iotHeaderStatusBadge');
        const statusDot   = document.getElementById('iotHeaderStatusDot');
        const statusText  = document.getElementById('iotHeaderStatusText');
        if (statusBadge && statusText) {
            statusBadge.className = `badge ${latest.online ? 'nt-badge-success' : 'nt-badge-neutral'} rounded-pill px-2 py-1`;
            statusText.textContent = latest.online ? 'ESP32 Online' : 'ESP32 Standby';
            if (statusDot) {
                statusDot.style.background = latest.online ? '' : 'var(--nt-muted)';
                statusDot.style.animation = latest.online ? '' : 'none';
            }
        }

        const kpiTemp = document.getElementById('iotKpiTemp');
        const kpiHum = document.getElementById('iotKpiHum');
        if (kpiTemp) {
            kpiTemp.textContent = (latest.has_reading && latest.temperature_c !== null)
                ? `${Number(latest.temperature_c).toFixed(1)}°C`
                : '--.-°C';
        }
        if (kpiHum) {
            kpiHum.textContent = (latest.has_reading && latest.humidity_pct !== null)
                ? `${Number(latest.humidity_pct).toFixed(1)}%`
                : '--.-%';
        }

        const tempRangeEl = document.getElementById('iotKpiTempRange');
        const humRangeEl = document.getElementById('iotKpiHumRange');
        if (tempRangeEl) {
            tempRangeEl.textContent = stats.temp_min !== null
                ? `${stats.temp_min}° – ${stats.temp_max}°C`
                : 'Min/Max --';
        }
        if (humRangeEl) {
            humRangeEl.textContent = stats.hum_min !== null
                ? `${stats.hum_min}% – ${stats.hum_max}%`
                : 'Min/Max --';
        }

        const tempAvgBadge = document.getElementById('iotTempAvgBadge');
        const humAvgBadge = document.getElementById('iotHumAvgBadge');
        if (tempAvgBadge) tempAvgBadge.textContent = stats.temp_avg !== null ? `Avg ${stats.temp_avg}°C` : 'Avg --';
        if (humAvgBadge) humAvgBadge.textContent = stats.hum_avg !== null ? `Avg ${stats.hum_avg}%` : 'Avg --';

        const kpiComfort = document.getElementById('iotKpiComfort');
        const comfortBadge = document.getElementById('iotComfortBadge');
        const comfortTitle = document.getElementById('iotComfortTitle');
        const comfortAdvice = document.getElementById('iotComfortAdvice');
        if (kpiComfort) kpiComfort.textContent = comfort.label;
        if (comfortBadge) {
            comfortBadge.className = `badge nt-badge-${comfort.tone || 'neutral'} rounded-pill px-3 py-2`;
            const ic = comfortBadge.querySelector('i');
            if (ic) ic.className = `bi ${comfort.icon || 'bi-broadcast'} me-1`;
        }
        if (comfortTitle) comfortTitle.textContent = comfort.label;
        if (comfortAdvice) comfortAdvice.textContent = comfort.advice || '';

        const shiftCount = document.getElementById('iotKpiShiftCount');
        const tabShiftBadge = document.getElementById('iotTabShiftBadge');
        const onDutyPill = document.getElementById('iotOnDutyPill');
        if (shiftCount) shiftCount.textContent = `${shift.in_count}/${shift.enrolled_count}`;
        if (tabShiftBadge) tabShiftBadge.textContent = String(shift.in_count);
        if (onDutyPill) onDutyPill.textContent = `${shift.in_count} on duty`;

        const devState = document.getElementById('iotKpiDeviceState');
        const lastPing = document.getElementById('iotKpiLastPing');
        if (devState) devState.textContent = latest.online ? 'Connected' : 'Standby';
        if (lastPing) {
            const seenTs = (latest.device && latest.device.last_seen_at) || latest.recorded_at;
            lastPing.textContent = seenTs ? formatShortTime(seenTs) : 'No ping yet';
        }
    }

    function renderOnDutyAndUnknown(attendance) {
        const onDutyBox = document.getElementById('iotOnDutyContainer');
        const unknownBox = document.getElementById('iotUnknownCardsContainer');
        const unknownCountBadge = document.getElementById('iotUnknownCountBadge');
        const staffUrl = (window.IOT_ADMIN_CONFIG && window.IOT_ADMIN_CONFIG.manageStaffUrl) || 'manage_staff.php';

        const onDuty = (attendance && attendance.summary && attendance.summary.on_duty) || [];
        if (onDutyBox) {
            if (onDuty.length === 0) {
                onDutyBox.innerHTML = `<div class="text-nt-muted small py-2"><i class="bi bi-info-circle me-1"></i>No staff currently clocked in today. Tap a registered RFID card on the ESP32 terminal to begin a shift.</div>`;
            } else {
                onDutyBox.innerHTML = `<div class="d-flex flex-wrap gap-2">${onDuty.map(s => `
                    <div class="iot-roster-chip">
                        <span class="staff-monogram ${s.role === 'admin' ? 'role-admin' : 'role-cashier'}">${esc(getInitials(s.full_name))}</span>
                        <div>
                            <div class="fw-bold text-nt-dark small lh-sm">${esc(s.full_name)}</div>
                            <div class="text-nt-muted font-monospace" style="font-size: 0.7rem;">
                                <span class="avail-dot" aria-hidden="true"></span>In at ${esc(formatShortTime(s.tapped_at))}
                            </div>
                        </div>
                    </div>
                `).join('')}</div>`;
            }
        }

        const unknowns = (attendance && attendance.unknown_cards) || [];
        if (unknownCountBadge) unknownCountBadge.textContent = String(unknowns.length);
        if (unknownBox) {
            if (unknowns.length === 0) {
                unknownBox.innerHTML = `<div class="text-nt-muted small py-2"><i class="bi bi-check-circle text-nt-primary me-1"></i>No unassigned RFID cards detected. Tap any blank card on the ESP32 to capture its UID here.</div>`;
            } else {
                unknownBox.innerHTML = `<div class="d-flex flex-column gap-2">${unknowns.map(u => `
                    <div class="d-flex justify-content-between align-items-center gap-2 p-2 rounded-3 border bg-warm-surface">
                        <div>
                            <code class="fw-bold text-nt-dark">${esc(u.rfid_uid)}</code>
                            <div class="text-nt-muted" style="font-size: 0.72rem;">Last tapped: ${esc(formatShortTime(u.last_seen))} (${parseInt(u.tap_count, 10) || 1}x)</div>
                        </div>
                        <a href="${esc(staffUrl)}?assign_uid=${encodeURIComponent(u.rfid_uid)}" class="btn btn-sm btn-garden text-nowrap">
                            <i class="bi bi-link-45deg me-1"></i>Assign
                        </a>
                    </div>
                `).join('')}</div>`;
            }
        }
    }

    function renderAttendanceTable() {
        const tbody = document.getElementById('iotAttendanceTableBody');
        const counter = document.getElementById('iotAttVisibleCounter');
        const q = (document.getElementById('iotAttSearch')?.value || '').toLowerCase().trim();
        const actFilter = document.getElementById('iotAttActionFilter')?.value || '';

        const filtered = allAttendanceLogs.filter(row => {
            if (actFilter && row.action !== actFilter) return false;
            if (q) {
                const hay = `${row.staff_name || ''} ${row.username || ''} ${row.rfid_uid || ''} ${row.action || ''}`.toLowerCase();
                if (!hay.includes(q)) return false;
            }
            return true;
        });

        if (counter) counter.textContent = `${filtered.length} log${filtered.length === 1 ? '' : 's'}`;
        if (!tbody) return;

        if (filtered.length === 0) {
            tbody.innerHTML = `<tr><td colspan="5" class="text-center py-5 text-nt-muted">No RFID attendance logs match your filter.</td></tr>`;
            return;
        }

        tbody.innerHTML = filtered.map(row => {
            const dt = formatFullDateTime(row.tapped_at);
            const badgeClass = row.action === 'TIME_IN'
                ? 'nt-badge-success'
                : (row.action === 'TIME_OUT' ? 'nt-badge-gold' : 'nt-badge-danger');
            const badgeLabel = row.action === 'TIME_IN'
                ? 'TIME IN'
                : (row.action === 'TIME_OUT' ? 'TIME OUT' : 'UNKNOWN CARD');
            const badgeIcon = row.action === 'TIME_IN'
                ? 'bi-box-arrow-in-right'
                : (row.action === 'TIME_OUT' ? 'bi-box-arrow-right' : 'bi-exclamation-triangle');

            return `
                <tr class="att-log-row">
                    <td class="ps-3 att-td-time">
                        <div class="fw-semibold text-nt-dark small font-monospace tabular-nums">${esc(dt.date)}</div>
                        <div class="text-nt-muted font-monospace tabular-nums" style="font-size: 0.72rem;"><i class="bi bi-clock me-1"></i>${esc(dt.time)}</div>
                    </td>
                    <td class="att-td-staff">
                        <div class="fw-bold text-nt-dark small">${esc(row.staff_name)}</div>
                        ${row.username ? `<span class="text-nt-muted font-monospace" style="font-size: 0.72rem;">@${esc(row.username)}</span>` : `<span class="text-nt-muted small">Unregistered</span>`}
                    </td>
                    <td class="att-td-uid">
                        <code class="badge nt-badge-neutral font-monospace">${esc(row.rfid_uid)}</code>
                    </td>
                    <td class="att-td-action">
                        <span class="badge ${badgeClass} rounded-pill"><i class="bi ${badgeIcon} me-1"></i>${badgeLabel}</span>
                    </td>
                    <td class="pe-3 text-end att-td-device">
                        <code class="small text-nt-muted">${esc(row.device_key || 'cafe-main-esp32')}</code>
                    </td>
                </tr>
            `;
        }).join('');
    }

    window.refreshIotDashboard = function (spinIcon) {
        const cfg = window.IOT_ADMIN_CONFIG || {};
        if (!cfg.endpoint) return;

        const btn = document.getElementById('btnRefreshIotNow');
        if (spinIcon && btn) btn.disabled = true;

        const params = new URLSearchParams({ range: currentRange });
        if (currentDate) params.set('date', currentDate);

        fetch(`${cfg.endpoint}?${params.toString()}`, { headers: { 'Accept': 'application/json' } })
            .then(r => r.ok ? r.json() : null)
            .then(data => {
                if (!data || !data.ok) return;
                renderSummary(data);
                renderCharts(data.series);
                allAttendanceLogs = (data.attendance && data.attendance.logs) || [];
                renderOnDutyAndUnknown(data.attendance);
                renderAttendanceTable();
            })
            .catch(err => console.error('IoT dashboard refresh error:', err))
            .finally(() => {
                if (btn) btn.disabled = false;
            });
    };

    document.addEventListener('DOMContentLoaded', () => {
        // Honor URL hash (#attendance or #climate)
        if (window.location.hash === '#attendance') {
            window.switchIotTab('tab-iot-attendance');
        }

        // Range switcher buttons
        document.querySelectorAll('#iotRangeSelector button[data-range]').forEach(btn => {
            btn.addEventListener('click', () => {
                document.querySelectorAll('#iotRangeSelector button[data-range]').forEach(b => {
                    b.classList.remove('btn-garden', 'active');
                    b.classList.add('btn-outline-garden-dark');
                });
                btn.classList.add('btn-garden', 'active');
                btn.classList.remove('btn-outline-garden-dark');
                currentRange = btn.getAttribute('data-range') || '24h';
                window.refreshIotDashboard(true);
            });
        });

        const refreshBtn = document.getElementById('btnRefreshIotNow');
        if (refreshBtn) refreshBtn.addEventListener('click', () => window.refreshIotDashboard(true));

        const searchEl = document.getElementById('iotAttSearch');
        const actionEl = document.getElementById('iotAttActionFilter');
        const dateEl = document.getElementById('iotAttDate');
        const resetBtn = document.getElementById('iotAttResetBtn');

        if (searchEl) searchEl.addEventListener('input', renderAttendanceTable);
        if (actionEl) actionEl.addEventListener('change', renderAttendanceTable);
        if (dateEl) {
            dateEl.addEventListener('change', () => {
                currentDate = dateEl.value || '';
                window.refreshIotDashboard(false);
            });
        }
        if (resetBtn) {
            resetBtn.addEventListener('click', () => {
                if (searchEl) searchEl.value = '';
                if (actionEl) actionEl.value = '';
                if (dateEl) dateEl.value = '';
                currentDate = '';
                window.refreshIotDashboard(false);
            });
        }

        window.refreshIotDashboard(false);
        pollTimer = setInterval(() => window.refreshIotDashboard(false), 15000);
        window.addEventListener('beforeunload', () => {
            if (pollTimer) clearInterval(pollTimer);
        });
    });
})();
