/* ByteCoreStack - MCP Connector for AI Tools – Admin JS */
/* global BcsMcp, jQuery */
(function ($) {
    'use strict';

    var nonce = BcsMcp.nonce;

    /* ─── Utils ──────────────────────────────────────────────────────── */
    function escHtml(str) {
        return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    /* ─── Truncated pagination: 1 2 3 … 8 9 10 instead of every page ────── */
    function paginationSequence(current, total) {
        var delta = 1;
        var range = [];
        for (var i = 1; i <= total; i++) {
            if (i === 1 || i === total || (i >= current - delta && i <= current + delta)) {
                range.push(i);
            }
        }
        var withDots = [];
        var last = null;
        range.forEach(function (i) {
            if (last !== null) {
                if (i - last === 2) {
                    withDots.push(last + 1);
                } else if (i - last > 2) {
                    withDots.push('...');
                }
            }
            withDots.push(i);
            last = i;
        });
        return withDots;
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
    function setEnableBanner(enabled) {
        var $banner = $('#bcsmcp-enable-banner');
        if (!$banner.length) return;
        $banner.toggleClass('is-on', enabled).toggleClass('is-off', !enabled);
        $('#bcsmcp-enable-banner-desc').text(enabled ? BcsMcp.strings.enabledDesc : BcsMcp.strings.disabledDesc);
    }

    $(document).on('change', '#bcsmcp-enabled', function () {
        var $toggle = $(this);
        var isEnabled = $toggle.is(':checked');
        $toggle.prop('disabled', true);
        setEnableBanner(isEnabled);
        $.post(BcsMcp.ajaxUrl, {
            action:   'bcs_mcp_save_settings',
            nonce:    nonce,
            settings: serializeSettings()
        }).done(function (r) {
            showNotice(r.success ? BcsMcp.strings.saved : (r.data && r.data.message ? r.data.message : BcsMcp.strings.error), r.success ? 'success' : 'error');
            if (!r.success) {
                $toggle.prop('checked', !isEnabled);
                setEnableBanner(!isEnabled);
            }
        }).fail(function () {
            showNotice(BcsMcp.strings.error, 'error');
            $toggle.prop('checked', !isEnabled); // revert on failure
            setEnableBanner(!isEnabled);
        }).always(function () {
            $toggle.prop('disabled', false);
        });
    });

    $(document).on('change', '#bcsmcp-require-confirmation', function () {
        var $toggle = $(this);
        var isChecked = $toggle.is(':checked');
        $toggle.prop('disabled', true);
        $.post(BcsMcp.ajaxUrl, {
            action:   'bcs_mcp_save_settings',
            nonce:    nonce,
            settings: { require_confirmation_for_destructive: isChecked ? '1' : '0' }
        }).done(function (r) {
            showNotice(r.success ? BcsMcp.strings.saved : r.data.message, r.success ? 'success' : 'error');
        }).fail(function () {
            showNotice(BcsMcp.strings.error, 'error');
            $toggle.prop('checked', !isChecked);
        }).always(function () {
            $toggle.prop('disabled', false);
        });
    });

    $(document).on('click', '#bcsmcp-save-ip-allowlist', function () {
        var $btn = $(this);
        $btn.prop('disabled', true);
        $.post(BcsMcp.ajaxUrl, {
            action:   'bcs_mcp_save_settings',
            nonce:    nonce,
            settings: { ip_allowlist: $('#bcsmcp-ip-allowlist').val() }
        }).done(function (r) {
            if (r.success && r.data && typeof r.data.ip_allowlist === 'string') {
                $('#bcsmcp-ip-allowlist').val(r.data.ip_allowlist); // show the cleaned list
            }
            showNotice(r.success ? BcsMcp.strings.saved : r.data.message, r.success ? 'success' : 'error');
        }).fail(function () {
            showNotice(BcsMcp.strings.error, 'error');
        }).always(function () {
            $btn.prop('disabled', false);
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

    /* ─── Test Connection ────────────────────────────────────────────── */
    var STATUS_ICON = {
        pass: '<svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>',
        warn: '<svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>',
        fail: '<svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>'
    };

    function setDiagnosticsState(state, message, passed, total) {
        var $summary = $('#bcsmcp-diag-summary');
        $summary.removeClass('is-idle is-running is-ready is-attention is-error').addClass('is-' + state);
        var stateLabels = {
            idle: BcsMcp.strings.diagStateIdle,
            running: BcsMcp.strings.diagStateRunning,
            ready: BcsMcp.strings.diagStateReady,
            attention: BcsMcp.strings.diagStateAttention,
            error: BcsMcp.strings.diagStateError
        };
        $('#bcsmcp-diag-state-label').removeClass('is-idle is-running is-ready is-attention is-error').addClass('is-' + state).text(stateLabels[state] || stateLabels.idle);
        $('#bcsmcp-diag-status-text').text(message);
        $('#bcsmcp-diag-pass-count').text(typeof passed === 'number' ? passed : '—');
        if (typeof total === 'number') $('#bcsmcp-diag-total-count').text(total);
        var pct = (typeof passed === 'number' && typeof total === 'number' && total > 0) ? Math.round(passed / total * 100) : 0;
        $summary.find('.bcsmcp-diag-ring').css('--pct', pct);
    }

    // Problems first (failures, then warnings), then passed checks.
    function renderDiagnosticsGroups(checks) {
        var chip = { pass: BcsMcp.strings.diagChipPass, warn: BcsMcp.strings.diagChipWarn, fail: BcsMcp.strings.diagChipFail };
        var groups = { attention: [], pass: [] };
        $.each(checks, function (i, c) {
            var status = STATUS_ICON[c.status] ? c.status : 'warn';
            groups[status === 'pass' ? 'pass' : 'attention'].push($.extend({}, c, { status: status }));
        });
        groups.attention.sort(function (a, b) { return (b.status === 'fail') - (a.status === 'fail'); });
        var html = '';
        $.each([['attention', BcsMcp.strings.diagStateAttention], ['pass', BcsMcp.strings.diagGroupPassed]], function (i, g) {
            var items = groups[g[0]];
            if (!items.length) return;
            html += '<div class="bcsmcp-check-group bcsmcp-check-group--' + g[0] + '">';
            html += '<h3 class="bcsmcp-check-group__title">' + escHtml(g[1]) + ' <span>' + items.length + '</span></h3><ul class="bcsmcp-test-list">';
            $.each(items, function (j, c) {
                html += '<li class="bcsmcp-test-item bcsmcp-test-item--' + c.status + '">';
                html += '<span class="bcsmcp-test-item__icon">' + STATUS_ICON[c.status] + '</span>';
                html += '<span class="bcsmcp-test-item__body"><strong>' + escHtml(c.label) + '</strong><span>' + escHtml(c.detail) + '</span></span>';
                html += '<span class="bcsmcp-test-item__chip">' + escHtml(chip[c.status] || '') + '</span>';
                html += '</li>';
            });
            html += '</ul></div>';
        });
        return html;
    }

    $(document).on('click', '.bcsmcp-diag-copy', function () {
        var $btn = $(this);
        var $field = $('#' + $btn.data('target'));
        var $label = $btn.find('span');
        var orig = $label.text();
        var done = function () { $label.text(BcsMcp.strings.wizardCopied); setTimeout(function () { $label.text(orig); }, 1500); };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText($field.val()).then(done, function () { $field.trigger('focus').trigger('select'); });
        } else {
            $field.trigger('focus').trigger('select');
            if (document.execCommand('copy')) done();
        }
    });

    function showDiagnosticsMessage($out, message) {
        $out.html('<div class="bcsmcp-diag-empty"><strong>' + escHtml(message) + '</strong></div>');
    }

    $(document).on('click', '#bcsmcp-test-connection', function () {
        var $btn = $(this);
        var $out = $('#bcsmcp-test-results');
        $btn.prop('disabled', true);
        setDiagnosticsState('running', BcsMcp.strings.testing);
        showDiagnosticsMessage($out, BcsMcp.strings.testing);
        $('#bcsmcp-test-timestamp').prop('hidden', true);

        $.post(BcsMcp.ajaxUrl, { action: 'bcs_mcp_test_connection', nonce: nonce })
          .done(function (r) {
            if (!r || !r.success || !r.data || !Array.isArray(r.data.checks) || !r.data.checks.length) {
                var message = r && r.data && r.data.message ? r.data.message : BcsMcp.strings.diagError;
                setDiagnosticsState('error', BcsMcp.strings.diagError);
                showDiagnosticsMessage($out, message);
                return;
            }
            var passed = 0;
            var total = r.data.checks.length;
            $.each(r.data.checks, function (i, c) { if (c.status === 'pass') passed++; });
            $out.html(renderDiagnosticsGroups(r.data.checks));
            setDiagnosticsState(passed === total ? 'ready' : 'attention', passed === total ? BcsMcp.strings.diagReady : BcsMcp.strings.diagAttention, passed, total);

            var $ts = $('#bcsmcp-test-timestamp');
            if ($ts.length && r.data.timestamp_display) {
                $ts.text(BcsMcp.strings.lastTested + ' ' + r.data.timestamp_display).prop('hidden', false);
            }

            $('#bcsmcp-test-connection-label').text(BcsMcp.strings.retestConnection);
          })
          .fail(function () {
            setDiagnosticsState('error', BcsMcp.strings.diagError);
            showDiagnosticsMessage($out, BcsMcp.strings.diagError);
          })
          .always(function () {
            $btn.prop('disabled', false);
          });
    });

    /* ─── Disconnect AI Client ───────────────────────────────────────── */
    $(document).on('click', '.bcsmcp-disconnect-client', function () {
        var $btn = $(this);
        var clientId = $btn.data('client-id');
        if (!clientId) return;
        if (!confirm(BcsMcp.strings.confirmDisconnect)) return;

        $btn.prop('disabled', true);
        $.post(BcsMcp.ajaxUrl, { action: 'bcs_mcp_revoke_client', nonce: nonce, client_id: clientId })
          .done(function (r) {
            if (!r.success) {
                showNotice(r.data && r.data.message ? r.data.message : BcsMcp.strings.error, 'error');
                $btn.prop('disabled', false);
                return;
            }
            showNotice(r.data.message, 'success');
            var $row = $('[data-client-row]').filter(function () {
                return $(this).attr('data-client-id') === String(clientId);
            });
            var $list = $row.closest('#bcsmcp-connected-clients, #bcsmcp-dash-connected-clients, .bcsmcp-health-clients');
            $row.fadeOut(200, function () {
                $(this).remove();
                if ($list.is('#bcsmcp-connected-clients')) {
                    $('#bcsmcp-connected-clients-count').text($list.find('[data-client-row]').length);
                }
                if (!$list.length || !$list.find('[data-client-row]').length) {
                    location.reload();
                }
            });
          })
          .fail(function () {
            showNotice(BcsMcp.strings.error, 'error');
            $btn.prop('disabled', false);
          });
    });

    /* ─── Review Notice ──────────────────────────────────────────────── */
    function dismissReviewNotice(noticeAction) {
        var $notice = $('#bcsmcp-review-notice');
        $.post(BcsMcp.ajaxUrl, {
            action:        'bcs_mcp_review_notice',
            nonce:         $notice.data('nonce'),
            notice_action: noticeAction
        });
        $notice.fadeOut(200, function () { $(this).remove(); });
    }

    $(document).on('click', '#bcsmcp-review-notice-review', function () {
        dismissReviewNotice('reviewed');
    });
    $(document).on('click', '#bcsmcp-review-notice-later', function () {
        dismissReviewNotice('later');
    });
    $(document).on('click', '#bcsmcp-review-notice-dismiss', function () {
        dismissReviewNotice('dismiss');
    });

    /* ─── Select URL Field on Click ──────────────────────────────────── */
    $(document).on('click focus', '#bcsmcp-dash-mcp-url', function () {
        this.select();
    });

    /* ─── Overview: "Browse tools" opens the tool catalog ────────────── */
    $(document).on('click', '.bcsmcp-open-catalog', function (e) {
        var catalog = document.getElementById('bcsmcp-tool-catalog');
        if (!catalog) return;
        e.preventDefault();
        catalog.open = true;
        catalog.scrollIntoView({ behavior: 'smooth', block: 'start' });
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
                $btn.addClass('is-copied').html('<svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>');
                setTimeout(function () { $btn.removeClass('is-copied').html(orig); }, 1500);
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
        $card.find('.bcsmcp-guide-tab[aria-pressed]').attr('aria-pressed', 'false');
        $(this).filter('[aria-pressed]').attr('aria-pressed', 'true');
        $card.find('.bcsmcp-guide-panel').prop('hidden', true);
        $card.find('.bcsmcp-guide-panel[data-panel="' + tab + '"]').prop('hidden', false);
        $card.find('#bcsmcp-selected-app-step1, #bcsmcp-selected-app-step2').text($(this).find('strong').first().text());
        if ($card.is('#bcsmcp-connection-wizard')) {
            $.post(BcsMcp.ajaxUrl, {
                action: 'bcs_mcp_save_preferred_client',
                nonce: nonce,
                client: tab
            });
        }
    });

    /* Guided first connection */
    var wizardPoll = null;
    var wizardDeadline = null;
    var wizardAutoCheck = false;
    var wizardChecking = false;
    var wizardAttempt = 0;
    var wizardStepIndex = 0;
    var wizardWasVerified = $('#bcsmcp-connection-wizard').attr('data-verified') === '1';
    var wizardCompleted = [wizardWasVerified, wizardWasVerified, wizardWasVerified];
    var wizardCurrentVerified = false;

    function updateWizardProgress() {
        $('#bcsmcp-connection-wizard .bcsmcp-setup-flow li').each(function (index) {
            $(this).toggleClass('is-current', index === wizardStepIndex)
                .toggleClass('is-complete', wizardCompleted[index]);
            if (index === wizardStepIndex) $(this).attr('aria-current', 'step');
            else $(this).removeAttr('aria-current');
        });
    }

    function setVerifyStage(index) {
        $('#bcsmcp-connection-wizard .bcsmcp-verify-step')
            .removeClass('bcsmcp-verify-step--important')
            .eq(index).addClass('bcsmcp-verify-step--important');
    }

    function showWizardStep(index, moveFocus) {
        var $wizard = $('#bcsmcp-connection-wizard');
        var $steps = $wizard.find('.bcsmcp-wizard-step');
        if (!$steps.length) return;
        wizardStepIndex = Math.max(0, Math.min(index, $steps.length - 1));
        $steps.prop('hidden', true);
        var $current = $steps.eq(wizardStepIndex).prop('hidden', false);
        updateWizardProgress();
        $wizard.find('#bcsmcp-wizard-previous').prop('disabled', wizardStepIndex === 0);
        $wizard.find('#bcsmcp-wizard-next')
            .prop('disabled', wizardStepIndex === $steps.length - 1 && !wizardCurrentVerified)
            .text(wizardStepIndex === 0 ? BcsMcp.strings.wizardNextConnect : (wizardStepIndex === 1 ? BcsMcp.strings.wizardNextVerify : BcsMcp.strings.wizardFinish));
        $wizard.find('#bcsmcp-wizard-position').text([
            BcsMcp.strings.wizardStep1Of3,
            BcsMcp.strings.wizardStep2Of3,
            BcsMcp.strings.wizardStep3Of3
        ][wizardStepIndex]);
        if (moveFocus) {
            var heading = $current.find('h3').get(0);
            if (heading) heading.focus({ preventScroll: true });
            var main = $wizard.find('.bcsmcp-wizard-main').get(0);
            if (main) main.scrollIntoView({ behavior: 'auto', block: 'start' });
        }
    }

    $(document).on('click', '#bcsmcp-wizard-next', function () {
        if (wizardStepIndex === 2) {
            if (wizardCurrentVerified) {
                try { window.sessionStorage.setItem('bcsmcp_show_connection_success', '1'); } catch (e) { /* Continue to the refreshed page. */ }
                location.reload();
            }
            return;
        }
        wizardCompleted[wizardStepIndex] = true;
        showWizardStep(wizardStepIndex + 1, true);
    });
    $(document).on('click', '#bcsmcp-wizard-previous', function () { showWizardStep(wizardStepIndex - 1, true); });

    // Progress bar: jump back to any step, or forward to the first step not yet completed.
    $(document).on('click', '#bcsmcp-connection-wizard .bcsmcp-step-jump', function () {
        var target = parseInt($(this).data('step'), 10) || 0;
        var reachable = 0;
        while (reachable < wizardCompleted.length - 1 && wizardCompleted[reachable]) reachable++;
        if (target === wizardStepIndex || target > Math.max(reachable, wizardStepIndex)) return;
        if (target > wizardStepIndex) wizardCompleted[wizardStepIndex] = true;
        showWizardStep(target, true);
    });

    // Step 1: choosing an app moves straight on to its setup steps.
    $(document).on('click', '#bcsmcp-connection-wizard .bcsmcp-guide-tab', function () {
        if (wizardStepIndex !== 0) return;
        wizardCompleted[0] = true;
        setTimeout(function () { showWizardStep(1, true); }, 180);
    });

    function setWizardResultState(state) {
        $('#bcsmcp-wizard-test-result').removeClass('is-waiting is-verified is-warn').addClass(state ? 'is-' + state : '');
    }
    $(document).on('click', '#bcsmcp-connect-another', function () {
        wizardAttempt++;
        stopWizardPolling();
        $('#bcsmcp-connection-success').prop('hidden', true);
        $('#bcsmcp-wizard-main').prop('hidden', false);
        wizardCompleted = [false, false, false];
        wizardCurrentVerified = false;
        wizardChecking = false;
        showWizardStep(0, true);
    });
    showWizardStep(0, false);
    if ($('#bcsmcp-connection-success').is(':visible')) {
        try {
            if (window.sessionStorage.getItem('bcsmcp_show_connection_success') === '1') {
                window.sessionStorage.removeItem('bcsmcp_show_connection_success');
                $('#bcsmcp-connection-success').get(0).scrollIntoView({ behavior: 'auto', block: 'start' });
            }
        } catch (e) { /* The success card remains visible without scroll restoration. */ }
    }

    function stopWizardPolling() {
        wizardAutoCheck = false;
        clearTimeout(wizardPoll);
        clearTimeout(wizardDeadline);
        wizardPoll = null;
        wizardDeadline = null;
    }

    function copyWizardField($field, onSuccess, onFailure) {
        var value = $field.val();
        if (!value) { onFailure(); return; }
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(value).then(onSuccess, onFailure);
        } else {
            $field.trigger('focus').trigger('select');
            if (document.execCommand('copy')) onSuccess();
            else onFailure();
        }
    }

    $(document).on('click', '.bcsmcp-wizard-copy', function () {
        var $button = $(this);
        // Keep any icon markup: save and restore the button's HTML, not just its text.
        var original = $button.data('original-html') || $button.html();
        $button.data('original-html', original);
        copyWizardField($('#' + $button.data('copy-target')), function () {
            $button.text(BcsMcp.strings.wizardCopied).addClass('is-copied-label');
            if ($button.data('copy-target') === 'bcsmcp-wizard-prompt') {
                setVerifyStage(1);
                showNotice(BcsMcp.strings.wizardPromptCopied, 'success');
            }
            setTimeout(function () { $button.html(original).removeClass('is-copied-label'); }, 1500);
        }, function () { showNotice(BcsMcp.strings.error, 'error'); });
    });

    $(document).on('click', '.bcsmcp-wizard-launch', function () {
        var $link = $(this);
        // Let the browser open the official portal. The clipboard action happens
        // in the same user gesture, and the endpoint is never put in a URL query.
        copyWizardField($('#' + $link.data('copy-target')), function () {
            showNotice(BcsMcp.strings.wizardPortalCopied, 'success');
        }, function () {
            showNotice(BcsMcp.strings.wizardPortalCopyFailed, 'error');
        });
    });

    function wizardCheckCall() {
        if (wizardChecking) return;
        wizardChecking = true;
        var attempt = wizardAttempt;
        var $checkAgain = $('#bcsmcp-wizard-check-again');
        $checkAgain.prop('disabled', true);
        $.ajax({
            url: BcsMcp.ajaxUrl,
            type: 'POST',
            data: { action: 'bcs_mcp_wizard_check_test', nonce: nonce },
            timeout: 5000
        })
          .done(function (response) {
            if (attempt !== wizardAttempt) return;
            var $result = $('#bcsmcp-wizard-test-result');
            if (!response.success) {
                stopWizardPolling();
                setWizardResultState('warn');
                $result.text(response.data && response.data.message ? response.data.message : BcsMcp.strings.error);
                $checkAgain.prop('hidden', false);
                return;
            }
            if (response.data.status === 'verified') {
                stopWizardPolling();
                wizardCurrentVerified = true;
                wizardCompleted = [true, true, true];
                updateWizardProgress();
                $('#bcsmcp-wizard-next').prop('disabled', false);
                var connectedCount = Number(response.data.connected_client_count) || 0;
                $('#bcsmcp-connected-clients').html(response.data.connected_clients_html || '').prop('hidden', connectedCount === 0);
                $('#bcsmcp-connected-clients-count').text(connectedCount);
                $('#bcsmcp-connected-clients-empty').prop('hidden', connectedCount > 0);
                setVerifyStage(3);
                $checkAgain.prop('hidden', true);
                setWizardResultState('verified');
                $result.text(BcsMcp.strings.wizardVerified + (response.data.client ? ' (' + response.data.client + ')' : ''));
            } else if (response.data.status === 'expired') {
                stopWizardPolling();
                setVerifyStage(1);
                $checkAgain.prop('hidden', true);
                setWizardResultState('warn');
                $result.text(BcsMcp.strings.wizardExpired);
            } else if (wizardAutoCheck) {
                wizardPoll = setTimeout(wizardCheckCall, 3000);
            } else {
                setVerifyStage(3);
                setWizardResultState('warn');
                $result.text(BcsMcp.strings.wizardTimedOut);
                $checkAgain.prop('hidden', false);
            }
          })
          .fail(function () {
              if (attempt !== wizardAttempt) return;
              stopWizardPolling();
              setWizardResultState('warn');
              $('#bcsmcp-wizard-test-result').text(BcsMcp.strings.error);
              $checkAgain.prop('hidden', false);
          })
          .always(function () {
              if (attempt !== wizardAttempt) return;
              wizardChecking = false;
              $checkAgain.prop('disabled', false);
          });
    }

    $(document).on('click', '#bcsmcp-wizard-start-test', function () {
        var $button = $(this);
        var $result = $('#bcsmcp-wizard-test-result');
        stopWizardPolling();
        wizardCurrentVerified = false;
        $('#bcsmcp-wizard-next').prop('disabled', true);
        setVerifyStage(1);
        wizardAttempt++;
        var attempt = wizardAttempt;
        wizardChecking = false;
        $('#bcsmcp-wizard-check-again').prop('hidden', true);
        $button.prop('disabled', true);
        setWizardResultState('waiting');
        $result.text(BcsMcp.strings.wizardStarting);
        $.ajax({
            url: BcsMcp.ajaxUrl,
            type: 'POST',
            data: { action: 'bcs_mcp_wizard_start_test', nonce: nonce },
            timeout: 10000
        })
          .done(function (response) {
            if (attempt !== wizardAttempt) return;
            if (!response.success) {
                setWizardResultState('warn');
                $result.text(response.data && response.data.message ? response.data.message : BcsMcp.strings.error);
                return;
            }
            setVerifyStage(2);
            $result.text(BcsMcp.strings.wizardWaiting);
            wizardAutoCheck = true;
            wizardDeadline = setTimeout(function () {
                stopWizardPolling();
                setVerifyStage(3);
                setWizardResultState('warn');
                $result.text(BcsMcp.strings.wizardTimedOut);
                $('#bcsmcp-wizard-check-again').prop('hidden', false);
            }, 30000);
            wizardCheckCall();
          })
          .fail(function () { if (attempt === wizardAttempt) { setWizardResultState('warn'); $result.text(BcsMcp.strings.error); } })
          .always(function () { $button.prop('disabled', false); });
    });

    $(document).on('click', '#bcsmcp-wizard-check-again', wizardCheckCall);


    /* ─── Log Modal ──────────────────────────────────────────────────── */
    var TD_LABEL = 'padding:6px 10px;color:var(--bcsmcp-text-muted);width:110px;border-bottom:1px solid var(--bcsmcp-border);font-size:.72rem;font-weight:600;text-transform:uppercase;letter-spacing:.04em;vertical-align:top';
    var TD_VAL   = 'padding:6px 10px;color:var(--bcsmcp-text-primary);border-bottom:1px solid var(--bcsmcp-border);word-break:break-all';
    var SECTION  = 'font-size:.72rem;font-weight:600;text-transform:uppercase;letter-spacing:.04em;color:var(--bcsmcp-text-muted);margin:16px 0 8px;padding-bottom:4px;border-bottom:1px solid var(--bcsmcp-border)';

    function idLabel(key) {
        var map = { id: 'Post / Page ID', post_id: 'Post ID', page_id: 'Page ID', media_id: 'Media ID',
                    comment_id: 'Comment ID', revision_id: 'Revision ID', menu_id: 'Menu ID',
                    menu_item_id: 'Menu Item ID', term_id: 'Term ID', user_id: 'User ID' };
        return map[key] || key.replace(/_/g, ' ').replace(/\b\w/g, function(c){ return c.toUpperCase(); });
    }

    $(document).on('click', '.bcsmcp-log-view', function () {
        var log;
        try { log = JSON.parse($(this).attr('data-log')); } catch (e) { return; }

        var clientDisp = (log.mcp_server === 'ByteCoreStack - MCP Connector for AI Tools' || !log.mcp_server) ? 'Unknown' : log.mcp_server;
        var isError = log.status === 'error';
        var reason = logReason(log);

        var html = '<div class="bcsmcp-log-detail">';
        html += '<div class="bcsmcp-log-detail__head"><code class="bcsmcp-code">' + escHtml(log.action || '') + '</code>';
        html += '<span class="bcsmcp-status-pill is-' + (isError ? 'danger' : 'success') + '">' + escHtml(log.status ? log.status.charAt(0).toUpperCase() + log.status.slice(1) : '') + '</span></div>';
        if (reason) { html += '<p class="bcsmcp-log-detail__reason">' + escHtml(reason) + '</p>'; }
        if (log.undo_state === 'available') {
            html += '<div class="bcsmcp-log-detail__undo"><div><strong>' + escHtml(BcsMcp.strings.undoAvailableUntil || 'Can be undone until') + '</strong><span>' + escHtml(logDateStr(log.undo_expires_local || utcToLocal(log.undo_expires_at))) + ' · ' + escHtml(logTimeStr(log.undo_expires_local || utcToLocal(log.undo_expires_at))) + '</span></div>';
            html += '<button type="button" class="bcsmcp-btn bcsmcp-log-undo" data-log-id="' + escHtml(log.id) + '">' + UNDO_ICON + escHtml(BcsMcp.strings.undoButton || 'Undo') + '</button></div>';
        } else if (log.undo_state === 'used') {
            html += '<p class="bcsmcp-log-detail__undone">' + escHtml(BcsMcp.strings.undoUsedNote || 'This change has already been undone.') + '</p>';
        }
        html += '<dl class="bcsmcp-log-detail__meta">';
        html += '<div><dt>Client</dt><dd>' + escHtml(clientDisp) + '</dd></div>';
        html += '<div><dt>Time</dt><dd>' + escHtml(logDateStr(log.timestamp)) + ' · ' + escHtml(logTimeStr(log.timestamp)) + '</dd></div>';
        html += '<div><dt>When</dt><dd>' + escHtml(logAgo(log)) + ' ago</dd></div>';
        html += '<div><dt>Entry</dt><dd>#' + escHtml(log.id || '') + '</dd></div>';
        html += '</dl>';

        var params = null;
        if (log.request_data) { try { params = JSON.parse(log.request_data); } catch(e) {} }

        html += '<h4 class="bcsmcp-log-detail__section">Parameters</h4>';
        if (params && typeof params === 'object' && Object.keys(params).length) {
            html += '<table class="bcsmcp-log-detail__params"><tbody>';
            $.each(params, function(k, v) {
                var displayVal = (typeof v === 'object') ? JSON.stringify(v, null, 2) : String(v);
                html += '<tr><th scope="row">' + escHtml(idLabel(k)) + '</th><td>' + escHtml(displayVal) + '</td></tr>';
            });
            html += '</tbody></table>';
        } else {
            html += '<p class="bcsmcp-log-detail__empty">No arguments passed to this tool.</p>';
        }

        if (log.response_data) {
            var pretty = log.response_data;
            try { pretty = JSON.stringify(JSON.parse(log.response_data), null, 2); } catch (e) {}
            html += '<h4 class="bcsmcp-log-detail__section">Response</h4>';
            html += '<pre class="bcsmcp-log-detail__pre">' + escHtml(pretty) + '</pre>';
        }
        html += '</div>';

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
    var logPerPage      = parseInt($('#bcsmcp-per-page').val(), 10) || 20;
    var LOG_COLORS      = { Claude: '#4f8ef7', ChatGPT: '#10b981', Cursor: '#a855f7', Windsurf: '#0ea5e9', Gemini: '#f59e0b', Copilot: '#f97316', Unknown: '#6b7280' };

    function logDateStr(ts) {
        if (!ts) return '';
        var d = new Date(ts.replace(' ', 'T'));
        var M = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
        return M[d.getMonth()] + ' ' + d.getDate() + ', ' + d.getFullYear();
    }
    function logTimeStr(ts) { return ts ? (ts.split(' ')[1] || '') : ''; }
    // Uses the server-computed Unix time; log.timestamp is in the site's time zone, not the browser's.
    function logAgo(log) {
        var then = log && log.unix ? log.unix * 1000 : new Date(String(log && log.timestamp || '').replace(' ', 'T')).getTime();
        var s = Math.max(0, Math.floor((Date.now() - then) / 1000));
        if (s < 60)   return s + 's';
        if (s < 3600) return Math.floor(s / 60) + 'm';
        if (s < 86400) return Math.floor(s / 3600) + 'h';
        if (s < 2592000) return Math.floor(s / 86400) + 'd';
        return Math.floor(s / 2592000) + 'mo';
    }

    // Short failure reason saved with an error entry (mirrors the PHP template).
    function logReason(log) {
        if (log.status !== 'error' || !log.response_data) return '';
        var data;
        try { data = JSON.parse(log.response_data); } catch (e) { return ''; }
        if (!data || typeof data !== 'object') return '';
        var r = data.reason || data.error || data.message || '';
        if (r && typeof r === 'object') r = r.message || '';
        r = String(r).replace(/<[^>]*>/g, '');
        return r.length > 110 ? r.slice(0, 107) + '…' : r;
    }

    /* ─── Quick filter chips ─────────────────────────────────────────── */
    function syncQuickFilters() {
        var $wrap = $('.bcsmcp-quick-filters');
        if (!$wrap.length) return;
        var today = $wrap.data('today');
        var status = $('#bcsmcp-status-filter').val();
        var from = $('#bcsmcp-date-from').val();
        var to = $('#bcsmcp-date-to').val();
        var other = $('#bcsmcp-log-search').val() || $('#bcsmcp-client-filter').val();
        var active = '';
        if (status && !from && !to) active = status;
        else if (!status && from === today && to === today) active = 'today';
        else if (!status && !from && !to && !other) active = 'all';
        $wrap.find('.bcsmcp-quick-filter').each(function () {
            $(this).toggleClass('is-active', $(this).data('quick') === active).attr('aria-pressed', $(this).data('quick') === active ? 'true' : 'false');
        });
    }
    $(document).on('click', '.bcsmcp-quick-filter', function () {
        var q = $(this).data('quick');
        var today = $('.bcsmcp-quick-filters').data('today');
        $('#bcsmcp-status-filter').val(q === 'success' || q === 'error' ? q : '');
        $('#bcsmcp-date-from').val(q === 'today' ? today : '');
        $('#bcsmcp-date-to').val(q === 'today' ? today : '');
        if (q === 'all') {
            $('#bcsmcp-log-search').val('');
            $('#bcsmcp-client-filter').val('');
            $('#bcsmcp-search-clear').prop('hidden', true);
            logActiveFilter = '';
        }
        syncQuickFilters();
        fetchLogs(1);
    });
    $(document).on('change input', '#bcsmcp-client-filter, #bcsmcp-status-filter, #bcsmcp-date-from, #bcsmcp-date-to, #bcsmcp-log-search', syncQuickFilters);
    $(document).on('click', '#bcsmcp-clear-filters', function () { setTimeout(syncQuickFilters, 0); });

    // Undo from the Activity page.
    var UNDO_ICON = '<svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 14 4 9l5-5"/><path stroke-linecap="round" stroke-linejoin="round" d="M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/></svg>';
    function utcToLocal(ts) {
        if (!ts) return '';
        var d = new Date(ts.replace(' ', 'T') + 'Z');
        if (isNaN(d.getTime())) return ts;
        var p = function (n) { return (n < 10 ? '0' : '') + n; };
        return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + ' ' + p(d.getHours()) + ':' + p(d.getMinutes()) + ':' + p(d.getSeconds());
    }
    $(document).on('click', '.bcsmcp-log-undo', function () {
        var $btn = $(this);
        var id = $btn.data('log-id');
        if (!id || !window.confirm(BcsMcp.strings.undoConfirm || 'Undo this change?')) return;
        var original = $btn.html();
        $('.bcsmcp-log-undo[data-log-id="' + id + '"]').prop('disabled', true).text(BcsMcp.strings.undoWorking || 'Undoing…');
        $.post(BcsMcp.ajaxUrl, { action: 'bcs_mcp_undo_log', nonce: BcsMcp.nonce, log_id: id })
          .done(function (r) {
            var msg = r && r.data && r.data.message ? r.data.message : (BcsMcp.strings.error || 'Error');
            showNotice(msg, r && r.success ? 'success' : 'error');
            $('#bcsmcp-log-modal').prop('hidden', true);
            fetchLogs(1);
          })
          .fail(function (xhr) {
            var msg = xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message ? xhr.responseJSON.data.message : (BcsMcp.strings.error || 'Error');
            showNotice(msg, 'error');
            $('.bcsmcp-log-undo[data-log-id="' + id + '"]').prop('disabled', false).html(original);
          });
    });

    function renderSkeleton() {
        var html = '<div class="bcsmcp-table-wrap"><table class="bcsmcp-table bcsmcp-log-table"><thead class="bcsmcp-sticky-head"><tr>';
        html += '<th class="bcsmcp-col-check"></th><th>Time</th><th>Tool / Action</th><th>Client</th><th>Status</th><th>Actions</th>';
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
            html += '<th>Actions</th></tr></thead><tbody>';

            $.each(logs, function(i, log) {
                var client    = (log.mcp_server === 'ByteCoreStack - MCP Connector for AI Tools' || !log.mcp_server) ? 'Unknown' : log.mcp_server;
                var color     = LOG_COLORS[client] || '#7e8fa6';
                var status    = log.status || 'success';
                var badgeType = status === 'success' ? 'success' : (status === 'error' ? 'danger' : 'info');
                html += '<tr data-id="' + escHtml(log.id) + '">';
                html += '<td class="bcsmcp-col-check"><input type="checkbox" class="bcsmcp-checkbox bcsmcp-row-check" value="' + escHtml(log.id) + '"></td>';
                var reason    = logReason(log);
                var undo      = (data.undo && data.undo[log.id]) || null;
                if (undo) { log.undo_state = undo.state; log.undo_expires_at = undo.expires_at; log.undo_expires_local = undo.expires_local; }
                html += '<td class="bcsmcp-table-time"><div class="bcsmcp-log-time"><strong>' + escHtml(logAgo(log)) + ' ago</strong>';
                html += '<span>' + escHtml(logDateStr(log.timestamp)) + ' · ' + escHtml(logTimeStr(log.timestamp)) + '</span></div></td>';
                html += '<td><div class="bcsmcp-log-tool"><code class="bcsmcp-code">' + escHtml(log.action || '') + '</code>';
                if (reason) { html += '<span class="bcsmcp-log-reason" title="' + escHtml(reason) + '">' + escHtml(reason) + '</span>'; }
                html += '</div></td>';
                html += '<td><span class="bcsmcp-client-tag" style="--ct-color:' + escHtml(color) + '">' + escHtml(client) + '</span></td>';
                html += '<td><span class="bcsmcp-status-pill is-' + escHtml(badgeType) + '">' + escHtml(status.charAt(0).toUpperCase() + status.slice(1)) + '</span></td>';
                html += '<td class="bcsmcp-log-actions">';
                html += '<button type="button" class="bcsmcp-btn bcsmcp-activity-action bcsmcp-log-view" data-log="' + escHtml(JSON.stringify(log)) + '">';
                html += '<svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178z"/><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>';
                html += 'View</button>';
                if (undo && undo.state === 'available') {
                    html += '<button type="button" class="bcsmcp-btn bcsmcp-log-undo" data-log-id="' + escHtml(log.id) + '">' + UNDO_ICON + escHtml(BcsMcp.strings.undoButton || 'Undo') + '</button>';
                } else if (undo && undo.state === 'used') {
                    html += '<span class="bcsmcp-undo-done">' + escHtml(BcsMcp.strings.undoDone || 'Undone') + '</span>';
                }
                html += '</td>';
                html += '</tr>';
            });
            html += '</tbody></table></div>';

            var perPage = data.per_page || logPerPage;
            html += '<div class="bcsmcp-pagination-bar"><div class="bcsmcp-per-page">';
            html += '<label for="bcsmcp-per-page">Show</label>';
            html += '<select id="bcsmcp-per-page" class="bcsmcp-filter-select bcsmcp-filter-select--sm">';
            [10, 20, 50, 100].forEach(function (pp) {
                html += '<option value="' + pp + '"' + (pp === perPage ? ' selected' : '') + '>' + pp + '</option>';
            });
            html += '</select><span>per page</span></div>';

            if (data.total_pages > 1) {
                html += '<div class="bcsmcp-pagination">';
                paginationSequence(data.current_page, data.total_pages).forEach(function (p) {
                    if (p === '...') {
                        html += '<span class="bcsmcp-pagination__ellipsis">…</span>';
                        return;
                    }
                    var active = p === data.current_page ? ' bcsmcp-pagination__item--active' : '';
                    html += '<a href="#" class="bcsmcp-pagination__item' + active + '" data-page="' + p + '">' + p + '</a>';
                });
                html += '</div>';
            }
            html += '</div>';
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
            order:         logSortOrder,
            per_page:      logPerPage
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

    $(document).on('change', '#bcsmcp-per-page', function () {
        logPerPage = parseInt($(this).val(), 10) || 20;
        fetchLogs(1);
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
            $('.bcsmcp-accordion-body').removeClass('is-open');
        }

        if (isOpen) {
            $header.removeClass('is-open');
            $body.removeClass('is-open');
        } else {
            $header.addClass('is-open');
            $body.addClass('is-open');
        }

        if ($btn.data('expanded')) {
            $btn.data('expanded', false).find('#bcsmcp-expand-tools-label').text('Expand all');
        }
    });

    $(document).on('click', '#bcsmcp-expand-tools', function () {
        var $btn     = $(this);
        var expanded = $btn.data('expanded');
        if (expanded) {
            $('.bcsmcp-accordion-header').removeClass('is-open');
            $('.bcsmcp-accordion-body').removeClass('is-open');
            $btn.data('expanded', false).find('#bcsmcp-expand-tools-label').text('Expand all');
        } else {
            $('.bcsmcp-accordion-header').addClass('is-open');
            $('.bcsmcp-accordion-body').addClass('is-open');
            $btn.data('expanded', true).find('#bcsmcp-expand-tools-label').text('Collapse all');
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
                            // Escape the text before re-inserting it as HTML; tool names and descriptions can come from other plugins.
                            var txt = escHtml($el.text());
                            var re  = new RegExp('(' + escRe(escHtml(q.trim())) + ')', 'gi');
                            $el.html(txt.replace(re, '<mark>$1</mark>'));
                        });
                    } else {
                        $row.attr('data-hidden', '1').find('mark').contents().unwrap();
                    }
                });

                if (groupVisible > 0) {
                    $item.removeAttr('data-hidden');
                    $item.find('.bcsmcp-accordion-body').addClass('is-open');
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

    /* ─── Theme Toggle ───────────────────────────────────────────────── */
    (function () {
        var STORAGE_KEY = 'bcsmcp_theme';
        var $toggle = $('#bcsmcp-theme-toggle');
        if (!$toggle.length) return;

        $toggle.on('click', function () {
            var isDark = document.documentElement.getAttribute('data-theme') === 'dark';
            var next = isDark ? 'light' : 'dark';

            if (next === 'dark') {
                document.documentElement.setAttribute('data-theme', 'dark');
            } else {
                document.documentElement.removeAttribute('data-theme');
            }

            try { window.localStorage.setItem(STORAGE_KEY, next); } catch (e) {}
        });
    }());

    /* ─── Init ───────────────────────────────────────────────────────── */
    $(function () {});

}(jQuery));
