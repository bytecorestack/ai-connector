/* ByteCore MCP Manager – Admin JS */
/* global BcsMcp, jQuery */
(function ($) {
    'use strict';

    var nonce = BcsMcp.nonce;

    /* ─── Utils ──────────────────────────────────────────────────────── */
    function escHtml(str) {
        return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function serializeSettings() {
        var data = {};
        data['enabled'] = $('#bcsmcp-enabled').is(':checked') ? '1' : '0';
        return data;
    }

    function showNotice(msg, type) {
        var $n = $('#bcsmcp-save-notice');
        $n.text(msg).removeClass('bcsmcp-notice--success bcsmcp-notice--error')
          .addClass('bcsmcp-notice--' + (type || 'success'))
          .prop('hidden', false);
        clearTimeout($n.data('timer'));
        $n.data('timer', setTimeout(function () { $n.prop('hidden', true); }, 4000));
    }

    /* ─── Auto-save on toggle ────────────────────────────────────────── */
    $(document).on('change', '#bcsmcp-enabled', function () {
        var $toggle = $(this);
        $toggle.prop('disabled', true);
        $.post(BcsMcp.ajaxUrl, {
            action:   'bcs_mcp_save_settings',
            nonce:    nonce,
            settings: serializeSettings()
        }).done(function (r) {
            showNotice(r.success ? BcsMcp.strings.saved : r.data.message, r.success ? 'success' : 'error');
        }).fail(function () {
            showNotice(BcsMcp.strings.error, 'error');
            $toggle.prop('checked', !$toggle.prop('checked')); // revert on failure
        }).always(function () {
            $toggle.prop('disabled', false);
        });
    });

    /* ─── Reset OAuth ────────────────────────────────────────────────── */
    $(document).on('click', '#bcsmcp-reset-oauth', function () {
        if (!confirm(BcsMcp.strings.confirmReset)) return;
        $.post(BcsMcp.ajaxUrl, { action: 'bcs_mcp_reset_oauth', nonce: nonce })
          .done(function (r) {
            showNotice(r.success ? r.data.message : r.data.message, r.success ? 'success' : 'error');
          });
    });

    /* ─── Copy to Clipboard ──────────────────────────────────────────── */
    $(document).on('click', '.bcsmcp-copy-btn', function () {
        var targetId = $(this).data('target');
        var $target  = $('#' + targetId);
        var val      = $target.val();
        if (!val) return;
        var $btn = $(this);
        var orig = $btn.html();
        if (navigator.clipboard) {
            navigator.clipboard.writeText(val).then(function () {
                $btn.html('<svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>');
                setTimeout(function () { $btn.html(orig); }, 1500);
            });
        }
    });

    /* ─── Reveal / Hide ──────────────────────────────────────────────── */
    $(document).on('click', '.bcsmcp-toggle-reveal', function () {
        var targetId = $(this).data('target');
        var $t = $('#' + targetId);
        $t.attr('type', $t.attr('type') === 'password' ? 'text' : 'password');
    });

    /* ─── Guide Tabs ─────────────────────────────────────────────────── */
    $(document).on('click', '.bcsmcp-guide-tab', function () {
        var tab   = $(this).data('tab');
        var $card = $(this).closest('.bcsmcp-card');
        $card.find('.bcsmcp-guide-tab').removeClass('is-active');
        $(this).addClass('is-active');
        $card.find('.bcsmcp-guide-panel').prop('hidden', true);
        $card.find('.bcsmcp-guide-panel[data-panel="' + tab + '"]').prop('hidden', false);
    });


    /* ─── Log Modal ──────────────────────────────────────────────────── */
    var TD_LABEL = 'padding:6px 10px;color:#7e8fa6;width:110px;border-bottom:1px solid #2a3248;font-size:.72rem;font-weight:600;text-transform:uppercase;letter-spacing:.04em;vertical-align:top';
    var TD_VAL   = 'padding:6px 10px;color:#e2e8f0;border-bottom:1px solid #2a3248;word-break:break-all';
    var SECTION  = 'font-size:.72rem;font-weight:600;text-transform:uppercase;letter-spacing:.04em;color:#7e8fa6;margin:16px 0 8px;padding-bottom:4px;border-bottom:1px solid #2a3248';

    function idLabel(key) {
        var map = { id: 'Post / Page ID', post_id: 'Post ID', page_id: 'Page ID', media_id: 'Media ID',
                    comment_id: 'Comment ID', revision_id: 'Revision ID', menu_id: 'Menu ID',
                    menu_item_id: 'Menu Item ID', term_id: 'Term ID', user_id: 'User ID' };
        return map[key] || key.replace(/_/g, ' ').replace(/\b\w/g, function(c){ return c.toUpperCase(); });
    }

    $(document).on('click', '.bcsmcp-log-view', function () {
        var log;
        try { log = JSON.parse($(this).attr('data-log')); } catch (e) { return; }

        var clientDisp = (log.mcp_server === 'ByteCore MCP Manager' || !log.mcp_server) ? 'Unknown' : log.mcp_server;

        var html = '<table style="width:100%;border-collapse:collapse;font-size:.85rem;">';
        html += '<tr><td style="' + TD_LABEL + '">Tool</td><td style="' + TD_VAL + '"><code style="font-family:\'DM Mono\',monospace;font-size:.8rem;background:#1e2434;border:1px solid #2a3248;border-radius:4px;padding:1px 6px;color:#4f8ef7">' + escHtml(log.action || '') + '</code></td></tr>';
        html += '<tr><td style="' + TD_LABEL + '">Client</td><td style="' + TD_VAL + '">' + escHtml(clientDisp) + '</td></tr>';
        html += '<tr><td style="' + TD_LABEL + '">Status</td><td style="' + TD_VAL + '">' + escHtml(log.status || '') + '</td></tr>';
        html += '<tr><td style="' + TD_LABEL + '">Time</td><td style="' + TD_VAL + '">' + escHtml(log.timestamp || '') + '</td></tr>';
        html += '</table>';

        var params = null;
        if (log.request_data) { try { params = JSON.parse(log.request_data); } catch(e) {} }

        html += '<p style="' + SECTION + '">Parameters</p>';
        if (params && typeof params === 'object' && Object.keys(params).length) {
            html += '<table style="width:100%;border-collapse:collapse;font-size:.83rem;">';
            $.each(params, function(k, v) {
                var displayVal = (typeof v === 'object') ? JSON.stringify(v, null, 2) : String(v);
                html += '<tr><td style="' + TD_LABEL + '">' + escHtml(idLabel(k)) + '</td>';
                html += '<td style="' + TD_VAL + ';font-family:\'DM Mono\',monospace;font-size:.78rem">' + escHtml(displayVal) + '</td></tr>';
            });
            html += '</table>';
        } else {
            html += '<p style="font-size:.8rem;color:#7e8fa6;margin:0">No arguments passed to this tool.</p>';
        }

        if (log.response_data) {
            html += '<p style="' + SECTION + '">Response</p>';
            html += '<pre style="font-family:\'DM Mono\',monospace;font-size:.775rem;background:#1e2434;border:1px solid #2a3248;border-radius:6px;padding:12px;color:#e2e8f0;overflow:auto;max-height:160px;white-space:pre-wrap;word-break:break-all;margin:0">' + escHtml(log.response_data) + '</pre>';
        }

        $('#bcsmcp-log-modal-body').html(html);
        $('#bcsmcp-log-modal').prop('hidden', false);
    });

    $(document).on('click', '#bcsmcp-log-modal-close, .bcsmcp-modal__backdrop', function () {
        $('#bcsmcp-log-modal').prop('hidden', true);
    });

    /* ─── Live Log Search ───────────────────────────────────────────── */
    var logSearchTimer  = null;
    var logActiveFilter = '';
    var logSortBy       = 'timestamp';
    var logSortOrder    = 'DESC';
    var LOG_COLORS      = { Claude: '#4f8ef7', ChatGPT: '#10b981', Cursor: '#a855f7', Windsurf: '#0ea5e9', Gemini: '#f59e0b', Copilot: '#f97316', Unknown: '#6b7280' };

    function logDateStr(ts) {
        if (!ts) return '';
        var d = new Date(ts.replace(' ', 'T'));
        var M = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
        return M[d.getMonth()] + ' ' + d.getDate() + ', ' + d.getFullYear();
    }
    function logTimeStr(ts) { return ts ? (ts.split(' ')[1] || '') : ''; }
    function logAgo(ts) {
        var s = Math.max(0, Math.floor((Date.now() - new Date(ts.replace(' ', 'T')).getTime()) / 1000));
        if (s < 60)   return s + 's';
        if (s < 3600) return Math.floor(s / 60) + 'm';
        if (s < 86400) return Math.floor(s / 3600) + 'h';
        if (s < 2592000) return Math.floor(s / 86400) + 'd';
        return Math.floor(s / 2592000) + 'mo';
    }

    function renderSkeleton() {
        var html = '<div class="bcsmcp-table-wrap"><table class="bcsmcp-table bcsmcp-log-table"><thead class="bcsmcp-sticky-head"><tr>';
        html += '<th class="bcsmcp-col-check"></th><th>Time</th><th>Tool / Action</th><th>Client</th><th>Status</th><th>Details</th>';
        html += '</tr></thead><tbody>';
        for (var s = 0; s < 6; s++) {
            html += '<tr class="bcsmcp-skeleton-row"><td></td>';
            html += '<td><div class="bcsmcp-skel bcsmcp-skel--w80"></div><div class="bcsmcp-skel bcsmcp-skel--w50 bcsmcp-skel--sm"></div></td>';
            html += '<td><div class="bcsmcp-skel bcsmcp-skel--w100"></div></td>';
            html += '<td><div class="bcsmcp-skel bcsmcp-skel--w60"></div></td>';
            html += '<td><div class="bcsmcp-skel bcsmcp-skel--w40"></div></td>';
            html += '<td><div class="bcsmcp-skel bcsmcp-skel--w30"></div></td>';
            html += '</tr>';
        }
        html += '</tbody></table></div>';
        $('#bcsmcp-logs-results').html(html);
    }

    function sortIcon(col) {
        if (logSortBy !== col) {
            return '<span class="bcsmcp-sort-icon"><svg width="10" height="10" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" style="opacity:.35"><path stroke-linecap="round" stroke-linejoin="round" d="M7 16V4m0 0L3 8m4-4l4 4M17 8v12m0 0l4-4m-4 4l-4-4"/></svg></span>';
        }
        if (logSortOrder === 'ASC') {
            return '<span class="bcsmcp-sort-icon"><svg width="10" height="10" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 15l7-7 7 7"/></svg></span>';
        }
        return '<span class="bcsmcp-sort-icon"><svg width="10" height="10" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg></span>';
    }

    function renderLogs(data) {
        var logs = data.logs;
        var html = '';

        if (!logs || !logs.length) {
            var hasFilters = logActiveFilter || $('#bcsmcp-client-filter').val() || $('#bcsmcp-status-filter').val() || $('#bcsmcp-date-from').val() || $('#bcsmcp-date-to').val();
            html  = '<div class="bcsmcp-empty-state">';
            html += '<svg width="40" height="40" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>';
            if (hasFilters) {
                html += '<p>No results match your filters. <a href="#" id="bcsmcp-clear-filters">Clear filters</a></p>';
            } else {
                html += '<p>No activity logged yet.</p>';
            }
            html += '</div>';
        } else {
            var cols = [{key:'timestamp',label:'Time'},{key:'action',label:'Tool / Action'},{key:'mcp_server',label:'Client'},{key:'status',label:'Status'}];
            html += '<div class="bcsmcp-table-wrap"><table class="bcsmcp-table bcsmcp-log-table" id="bcsmcp-log-table"><thead class="bcsmcp-sticky-head"><tr>';
            html += '<th class="bcsmcp-col-check"><input type="checkbox" id="bcsmcp-check-all" class="bcsmcp-checkbox" title="Select all"></th>';
            $.each(cols, function(i, c) {
                var active = logSortBy === c.key ? ' is-sorted' : '';
                html += '<th class="bcsmcp-th-sort' + active + '" data-col="' + escHtml(c.key) + '" data-order="' + (logSortBy === c.key ? logSortOrder : '') + '">';
                html += '<span class="bcsmcp-sort-link">' + escHtml(c.label) + sortIcon(c.key) + '</span></th>';
            });
            html += '<th>Details</th></tr></thead><tbody>';

            $.each(logs, function(i, log) {
                var client    = (log.mcp_server === 'ByteCore MCP Manager' || !log.mcp_server) ? 'Unknown' : log.mcp_server;
                var color     = LOG_COLORS[client] || '#7e8fa6';
                var status    = log.status || 'success';
                var badgeType = status === 'success' ? 'success' : (status === 'error' ? 'danger' : 'info');
                html += '<tr data-id="' + escHtml(log.id) + '">';
                html += '<td class="bcsmcp-col-check"><input type="checkbox" class="bcsmcp-checkbox bcsmcp-row-check" value="' + escHtml(log.id) + '"></td>';
                html += '<td class="bcsmcp-table-time"><div class="bcsmcp-table-datetime">' + escHtml(logDateStr(log.timestamp));
                html += '<span class="bcsmcp-table-time-sub">' + escHtml(logTimeStr(log.timestamp)) + ' (' + escHtml(logAgo(log.timestamp)) + ' ago)</span></div></td>';
                html += '<td><code class="bcsmcp-code">' + escHtml(log.action || '') + '</code></td>';
                html += '<td><span class="bcsmcp-client-tag" style="--ct-color:' + escHtml(color) + '">' + escHtml(client) + '</span></td>';
                html += '<td><span class="bcsmcp-badge bcsmcp-badge--' + escHtml(badgeType) + '">' + escHtml(status.charAt(0).toUpperCase() + status.slice(1)) + '</span></td>';
                html += '<td><button class="bcsmcp-btn bcsmcp-btn-ghost bcsmcp-btn-xs bcsmcp-log-view" data-log="' + escHtml(JSON.stringify(log)) + '">View</button></td>';
                html += '</tr>';
            });
            html += '</tbody></table></div>';

            if (data.total_pages > 1) {
                html += '<div class="bcsmcp-pagination">';
                for (var p = 1; p <= data.total_pages; p++) {
                    var active = p === data.current_page ? ' bcsmcp-pagination__item--active' : '';
                    html += '<a href="#" class="bcsmcp-pagination__item' + active + '" data-page="' + p + '">' + p + '</a>';
                }
                html += '</div>';
            }
        }

        $('#bcsmcp-logs-results').html(html);
        $('#bcsmcp-log-count').text(data.total + ' entries');
        $('#bcsmcp-export-logs').prop('disabled', !data.total).toggleClass('bcsmcp-btn--disabled', !data.total);
        updateBulkBar();
    }

    function getLogFilters() {
        return {
            action_filter: $('#bcsmcp-log-search').val() || '',
            client_filter: $('#bcsmcp-client-filter').val() || '',
            status_filter: $('#bcsmcp-status-filter').val() || '',
            date_from:     $('#bcsmcp-date-from').val() || '',
            date_to:       $('#bcsmcp-date-to').val() || '',
            orderby:       logSortBy,
            order:         logSortOrder
        };
    }

    function fetchLogs(page) {
        renderSkeleton();
        var $spinner = $('.bcsmcp-search-spinner');
        $spinner.prop('hidden', false);
        var params = $.extend({ action: 'bcs_mcp_filter_logs', nonce: BcsMcp.nonce, paged: page || 1 }, getLogFilters());
        $.post(BcsMcp.ajaxUrl, params).done(function(r) {
            if (r.success) { renderLogs(r.data); }
        }).always(function() { $spinner.prop('hidden', true); });
    }

    /* ─── Bulk Delete ────────────────────────────────────────────────── */
    function updateBulkBar() {
        var count = $('.bcsmcp-row-check:checked').length;
        if (count > 0) {
            $('#bcsmcp-bulk-bar').prop('hidden', false);
            $('#bcsmcp-bulk-count').text(count + ' selected');
        } else {
            $('#bcsmcp-bulk-bar').prop('hidden', true);
        }
    }

    $(document).on('change', '#bcsmcp-check-all', function () {
        var checked = $(this).prop('checked');
        $('.bcsmcp-row-check').prop('checked', checked);
        updateBulkBar();
    });
    $(document).on('change', '.bcsmcp-row-check', function () {
        var total = $('.bcsmcp-row-check').length;
        var checked = $('.bcsmcp-row-check:checked').length;
        $('#bcsmcp-check-all').prop('indeterminate', checked > 0 && checked < total).prop('checked', checked === total);
        updateBulkBar();
    });
    $(document).on('click', '#bcsmcp-bulk-cancel', function () {
        $('.bcsmcp-row-check, #bcsmcp-check-all').prop('checked', false).prop('indeterminate', false);
        updateBulkBar();
    });
    $(document).on('click', '#bcsmcp-bulk-delete', function () {
        var ids = $('.bcsmcp-row-check:checked').map(function () { return $(this).val(); }).get();
        if (!ids.length || !confirm('Delete ' + ids.length + ' log(s)? This cannot be undone.')) { return; }
        $.post(BcsMcp.ajaxUrl, { action: 'bcs_mcp_bulk_delete_logs', nonce: BcsMcp.nonce, ids: ids })
         .done(function(r) { if (r.success) { fetchLogs(1); } });
    });

    /* ─── Sort Columns ───────────────────────────────────────────────── */
    $(document).on('click', '#bcsmcp-logs-results .bcsmcp-th-sort .bcsmcp-sort-link, #bcsmcp-log-table .bcsmcp-th-sort .bcsmcp-sort-link', function (e) {
        e.preventDefault();
        var $th  = $(this).closest('.bcsmcp-th-sort');
        var col  = $th.data('col');
        if (logSortBy === col) {
            logSortOrder = logSortOrder === 'DESC' ? 'ASC' : 'DESC';
        } else {
            logSortBy    = col;
            logSortOrder = 'DESC';
        }
        fetchLogs(1);
    });
    // Also handle PHP-rendered sort links (on initial page load)
    $(document).on('click', '#bcsmcp-log-table .bcsmcp-sort-link', function (e) {
        if ($(this).attr('href') && $(this).attr('href') !== '#') { return; } // let it navigate
        e.preventDefault();
    });

    /* ─── Filter Controls ────────────────────────────────────────────── */
    $(document).on('input', '#bcsmcp-log-search', function () {
        var val = $(this).val();
        $('#bcsmcp-search-clear').prop('hidden', !val.length);
        clearTimeout(logSearchTimer);
        logSearchTimer = setTimeout(function () {
            logActiveFilter = val;
            fetchLogs(1);
        }, 300);
    });

    $(document).on('click', '#bcsmcp-search-clear', function () {
        $('#bcsmcp-log-search').val('').trigger('input').focus();
    });

    $(document).on('change', '#bcsmcp-client-filter, #bcsmcp-status-filter, #bcsmcp-date-from, #bcsmcp-date-to', function () {
        fetchLogs(1);
    });

    $(document).on('click', '#bcsmcp-clear-filters', function (e) {
        e.preventDefault();
        $('#bcsmcp-log-search').val('');
        $('#bcsmcp-client-filter').val('');
        $('#bcsmcp-status-filter').val('');
        $('#bcsmcp-date-from').val('');
        $('#bcsmcp-date-to').val('');
        $('#bcsmcp-search-clear').hide();
        logActiveFilter = '';
        fetchLogs(1);
    });

    $(document).on('submit', '#bcsmcp-log-filter-form', function (e) {
        e.preventDefault();
        logActiveFilter = $('#bcsmcp-log-search').val();
        fetchLogs(1);
    });

    $(document).on('click', '#bcsmcp-logs-results .bcsmcp-pagination__item', function (e) {
        e.preventDefault();
        var page = parseInt($(this).data('page'), 10);
        if (page) { fetchLogs(page); }
    });

    /* ─── Escape: clear search ───────────────────────────────────────── */
    $(document).on('keydown', function (e) {
        if (e.key === 'Escape') {
            if (!$('#bcsmcp-log-modal').prop('hidden')) {
                $('#bcsmcp-log-modal').prop('hidden', true);
            } else if ($('#bcsmcp-log-search').is(':focus') && $('#bcsmcp-log-search').val()) {
                $('#bcsmcp-log-search').val('').trigger('input').blur();
            }
        }
    });

    /* ─── Export Logs ────────────────────────────────────────────────── */
    $(document).on('click', '#bcsmcp-export-logs', function () {
        if ($(this).prop('disabled') || $(this).hasClass('bcsmcp-btn--disabled')) return;
        var filters   = getLogFilters();
        var hasFilter = filters.action_filter || filters.client_filter || filters.status_filter || filters.date_from || filters.date_to;
        var baseUrl   = BcsMcp.ajaxUrl + '?nonce=' + encodeURIComponent($(this).data('nonce'));
        if (hasFilter) {
            var params = $.param($.extend({ action: 'bcs_mcp_export_filtered_logs' }, filters));
            window.location.href = baseUrl + '&' + params;
        } else {
            window.location.href = baseUrl + '&action=bcs_mcp_export_logs';
        }
    });

    /* ─── Clear Logs ─────────────────────────────────────────────────── */
    $(document).on('click', '#bcsmcp-clear-logs', function () {
        if (!confirm(BcsMcp.strings.confirmClear)) return;
        $.post(BcsMcp.ajaxUrl, { action: 'bcs_mcp_clear_logs', nonce: $(this).data('nonce') })
          .done(function (r) { if (r.success) location.reload(); });
    });

    /* ─── Tool Accordion ────────────────────────────────────────────── */
    $(document).on('click', '.bcsmcp-accordion-header', function () {
        var $header = $(this);
        var $item   = $header.closest('.bcsmcp-accordion-item');
        var $body   = $item.find('.bcsmcp-accordion-body');
        var isOpen  = $header.hasClass('is-open');
        var $btn    = $('#bcsmcp-expand-tools');

        if (!$btn.data('expanded')) {
            $('.bcsmcp-accordion-header').removeClass('is-open');
            $('.bcsmcp-accordion-body').prop('hidden', true);
        }

        if (isOpen) {
            $header.removeClass('is-open');
            $body.prop('hidden', true);
        } else {
            $header.addClass('is-open');
            $body.prop('hidden', false);
        }

        if ($btn.data('expanded')) {
            $btn.data('expanded', false).text('Expand all');
        }
    });

    $(document).on('click', '#bcsmcp-expand-tools', function () {
        var $btn     = $(this);
        var expanded = $btn.data('expanded');
        if (expanded) {
            $('.bcsmcp-accordion-header').removeClass('is-open');
            $('.bcsmcp-accordion-body').prop('hidden', true);
            $btn.data('expanded', false).text('Expand all');
        } else {
            $('.bcsmcp-accordion-header').addClass('is-open');
            $('.bcsmcp-accordion-body').prop('hidden', false);
            $btn.data('expanded', true).text('Collapse all');
        }
    });

    /* ─── Tools Search ───────────────────────────────────────────────── */
    (function () {
        var $search = $('#bcsmcp-tools-search');
        var $noRes  = $('#bcsmcp-tools-no-results');
        if (!$search.length) return;

        function escRe(s) { return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }

        function runSearch(q) {
            var acc    = $('#bcsmcp-tools-accordion');
            var needle = q.trim().toLowerCase();
            var totalVisible = 0;

            $noRes.hide();

            acc.find('.bcsmcp-accordion-item').each(function () {
                var $item  = $(this);
                var $rows  = $item.find('.bcsmcp-tool-row');
                var groupVisible = 0;

                if (!needle) {
                    $rows.removeAttr('data-hidden').find('mark').contents().unwrap();
                    $item.removeAttr('data-hidden');
                    return;
                }

                $rows.each(function () {
                    var $row  = $(this);
                    var name  = $row.find('code').text().toLowerCase();
                    var desc  = $row.find('.bcsmcp-tool-row__desc').text().toLowerCase();
                    var match = name.indexOf(needle) !== -1 || desc.indexOf(needle) !== -1;

                    if (match) {
                        $row.removeAttr('data-hidden');
                        groupVisible++;
                        $row.find('code, .bcsmcp-tool-row__desc').each(function () {
                            var $el = $(this);
                            var txt = $el.text();
                            var re  = new RegExp('(' + escRe(q.trim()) + ')', 'gi');
                            $el.html(txt.replace(re, '<mark>$1</mark>'));
                        });
                    } else {
                        $row.attr('data-hidden', '1').find('mark').contents().unwrap();
                    }
                });

                if (groupVisible > 0) {
                    $item.removeAttr('data-hidden');
                    $item.find('.bcsmcp-accordion-body').removeAttr('hidden');
                    $item.find('.bcsmcp-accordion-header').addClass('is-open');
                    totalVisible += groupVisible;
                } else {
                    $item.attr('data-hidden', '1');
                }
            });

            if (needle && totalVisible === 0) $noRes.show();
        }

        var debounceTimer;
        $search.on('input', function () {
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(function () { runSearch($search.val()); }, 180);
        });
    }());

    /* ─── Init ───────────────────────────────────────────────────────── */
    $(function () {});

}(jQuery));
