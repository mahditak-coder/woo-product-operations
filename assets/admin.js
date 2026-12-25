(function () {
    'use strict';

    var config = window.WCPM_ADMIN || {};

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }
        var submitter = event.submitter || null;
        var message = (submitter && submitter.getAttribute('data-confirm')) || form.getAttribute('data-confirm') || '';
        if (message && !window.confirm(message)) {
            event.preventDefault();
            return;
        }
        if (form.dataset.wcpmSubmitting === '1') {
            event.preventDefault();
            return;
        }
        form.dataset.wcpmSubmitting = '1';
    });

    window.addEventListener('pageshow', function () {
        document.querySelectorAll('form[data-wcpm-submitting]').forEach(function (form) {
            form.dataset.wcpmSubmitting = '';
        });
    });

    document.addEventListener('change', function (event) {
        var target = event.target;
        if (target instanceof HTMLInputElement && target.hasAttribute('data-wcpm-check-all')) {
            var scope = target.closest('form') || target.closest('table') || document;
            scope.querySelectorAll('input[data-wcpm-row-check]').forEach(function (box) {
                box.checked = target.checked;
            });
        }
    });

    function escapeHtml(value) {
        var div = document.createElement('div');
        div.textContent = value == null ? '' : String(value);
        return div.innerHTML;
    }

    function parseIds(value) {
        var ids = [];
        String(value || '').split(/[\s,،;]+/u).forEach(function (part) {
            var trimmed = part.trim();
            if (/^\d+$/.test(trimmed)) {
                var id = parseInt(trimmed, 10);
                if (id > 0 && ids.indexOf(id) === -1) {
                    ids.push(id);
                }
            }
        });
        return ids;
    }

    function initSearch(input) {
        var form = input.closest('form');
        if (!form) {
            return;
        }
        var results = form.querySelector('[data-wcpm-search-results]');
        var textarea = form.querySelector('textarea[name="product_ids_raw"]');
        if (!results || !textarea) {
            return;
        }
        var timer = null;
        var controller = null;

        function hide() {
            results.hidden = true;
            results.innerHTML = '';
        }

        function addId(id) {
            var ids = parseIds(textarea.value);
            if (ids.indexOf(id) === -1) {
                ids.push(id);
            }
            textarea.value = ids.join(',');
        }

        input.addEventListener('input', function () {
            var term = input.value.trim();
            window.clearTimeout(timer);
            if (term.length < 2) {
                hide();
                return;
            }
            timer = window.setTimeout(function () {
                if (controller) {
                    controller.abort();
                }
                controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
                var params = new URLSearchParams();
                params.append('action', 'wcpm_product_search');
                params.append('nonce', config.searchNonce || '');
                params.append('term', term);
                fetch(config.ajaxUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
                    body: params.toString(),
                    signal: controller ? controller.signal : undefined
                }).then(function (response) {
                    return response.json();
                }).then(function (payload) {
                    if (!payload || !payload.success || !payload.data || !Array.isArray(payload.data.items)) {
                        hide();
                        return;
                    }
                    var items = payload.data.items;
                    if (!items.length) {
                        results.innerHTML = '<div class="wcpm-search-empty">' + escapeHtml(config.noResults || '') + '</div>';
                        results.hidden = false;
                        return;
                    }
                    var html = '';
                    items.forEach(function (item) {
                        var meta = '#' + escapeHtml(item.id) + ' · ' + escapeHtml(item.type || '');
                        if (item.regular_price) {
                            meta += ' · ' + escapeHtml(item.regular_price);
                        }
                        html += '<button type="button" class="wcpm-search-add" data-wcpm-add-id="' + escapeHtml(item.id) + '"><span>' + escapeHtml(item.title) + '</span><span class="wcpm-result-meta">' + meta + ' — ' + escapeHtml(config.addLabel || '') + '</span></button>';
                    });
                    results.innerHTML = html;
                    results.hidden = false;
                }).catch(function (error) {
                    if (error && error.name === 'AbortError') {
                        return;
                    }
                    hide();
                });
            }, 250);
        });

        results.addEventListener('click', function (event) {
            var button = event.target instanceof Element ? event.target.closest('[data-wcpm-add-id]') : null;
            if (button) {
                event.preventDefault();
                var id = parseInt(button.getAttribute('data-wcpm-add-id') || '0', 10);
                if (id > 0) {
                    addId(id);
                }
                hide();
            }
        });

        document.addEventListener('click', function (event) {
            if (!results.hidden && !results.contains(event.target) && event.target !== input) {
                hide();
            }
        });
    }

    function initOperationPolling(panel) {
        var id = parseInt(panel.getAttribute('data-wcpm-operation-id') || '0', 10);
        if (id <= 0) {
            return;
        }
        var statusText = panel.querySelector('[data-wcpm-operation-status-text]');
        var lastStatus = statusText ? statusText.textContent : '';
        var timer = null;

        function stop() {
            if (timer) {
                window.clearInterval(timer);
                timer = null;
            }
        }

        function poll() {
            var params = new URLSearchParams();
            params.append('action', 'wcpm_operation_status');
            params.append('nonce', config.statusNonce || '');
            params.append('operation_id', String(id));
            fetch(config.ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
                body: params.toString()
            }).then(function (response) {
                return response.json();
            }).then(function (payload) {
                if (!payload || !payload.success || !payload.data) {
                    stop();
                    return;
                }
                var data = payload.data;
                if (statusText && data.status_label) {
                    statusText.textContent = data.status_label;
                }
                if (data.terminal) {
                    stop();
                    window.location.reload();
                    return;
                }
                if (lastStatus && data.status_label && data.status_label !== lastStatus) {
                    lastStatus = data.status_label;
                }
            }).catch(function () {
                stop();
            });
        }

        timer = window.setInterval(poll, 5000);
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('input[data-wcpm-search]').forEach(initSearch);
        document.querySelectorAll('[data-wcpm-operation-id][data-wcpm-operation-active="1"]').forEach(initOperationPolling);
    });
})();
