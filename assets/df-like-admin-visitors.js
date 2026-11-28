(function(window) {
  'use strict';

  var Admin = window.DFLikeAdmin = window.DFLikeAdmin || {};

  function request(operation, params) {
    return Admin.postJsonWithFallback(['ACMS_POST_DFLikeVisitorAdmin'], function(action) {
      var data = new FormData();
      data.append(action, '1');
      data.append('op', operation);
      Object.keys(params).forEach(function(key) { data.append(key, params[key]); });
      Admin.appendCsrfToken(data);
      return data;
    }, '訪問者の管理情報を取得できませんでした。').then(function(json) {
      if (!json || json.status !== 'success') {
        throw new Error((json && json.message) || '操作に失敗しました。');
      }
      return json.data;
    });
  }

  function actionLabel(kind) {
    return {auto: '自動一時停止', manual: '手動ブロック', unblock: '解除'}[kind] || kind;
  }

  function confirmBlock(operation, target) {
    var action = operation === 'block' ? '新規いいねを手動でブロック' : 'ブロックを解除';
    return window.confirm('ブログ ' + target.blogId + ' の訪問者 ' + target.hash.slice(0, 10) + ' の' + action + 'しますか？');
  }

  function blockMessage(operation) {
    return operation === 'block' ? '手動でブロックしました。' : 'ブロックを解除しました。';
  }

  function limitTable(rows, blogId, emptyMessage) {
    if (!rows.length) {
      return '<p class="acms-admin-text-muted">' + emptyMessage + '</p>';
    }
    return '<table class="adminTable acms-admin-table-admin"><thead><tr><th>日時</th><th>訪問者</th><th>操作</th><th>理由</th><th>停止期限</th></tr></thead><tbody>' + rows.map(function(row) {
      var until = row.blocked_until || (row.kind === 'manual' ? '手動解除まで' : '—');
      return '<tr><td>' + Admin.escapeHtml(row.created_at) + '</td><td>' +
        Admin.visitorButton(row.visitor_hash, row.blog_id || blogId, row.created_at) + '</td><td>' +
        Admin.escapeHtml(actionLabel(row.kind)) + '</td><td>' + Admin.escapeHtml(row.reason) + '</td><td>' + Admin.escapeHtml(until) + '</td></tr>';
    }).join('') + '</tbody></table>';
  }

  Admin.setupVisitorManagement = function(root, reloadHistory) {
    var panel = root.querySelector('.js-df-like-visitors');
    function el(name) { return panel.querySelector('[data-visitor-' + name + ']'); }
    var popover = root.querySelector('[data-visitor-popover]');
    function quick(name) { return popover.querySelector('[data-visitor-quick-' + name + ']'); }
    var quickTarget = null;
    var body = el('body');
    var settings = el('settings');
    var period = el('period');
    var selection = null;
    var blogId = 0;
    var overviewRequest = 0;
    var busy = false;
    var ready = false;
    var preview = null;

    function status(message, error) {
      var target = el('status');
      target.textContent = message;
      target.className = error ? 'acms-admin-text-danger' : 'acms-admin-text-muted';
    }

    function syncControls() {
      body.disabled = busy || !ready;
      el('clear').disabled = busy;
      el('refresh').disabled = busy;
      if (quickTarget) {
        quick('block').disabled = quick('unblock').disabled = busy || !quickTarget.loaded;
        quick('history').disabled = busy;
      }
    }

    function targetParams() {
      return selection ? {visitor_hash: selection.hash, blog_id: selection.blogId} : {};
    }

    function loadOverview(message, preserveSettings) {
      var id = ++overviewRequest;
      ready = false;
      syncControls();
      status(message || '訪問者の管理情報を読み込んでいます。');
      return request('overview', targetParams()).then(function(data) {
        if (id !== overviewRequest) { return; }
        if (!preserveSettings || blogId !== data.blog_id) {
          ['window_minutes', 'article_limit', 'block_minutes'].forEach(function(key) {
            settings.elements[key].value = data.settings[key];
          });
        }
        blogId = data.blog_id;
        el('blog').textContent = '対象ブログ ID ' + blogId;
        var blocks = data.blocks || [];
        el('block-count').textContent = '（' + blocks.length + '件）';
        el('block-list').innerHTML = limitTable(blocks, blogId, 'ブロック中の訪問者はいません。');
        el('event-list').innerHTML = limitTable(data.history || [], blogId, 'ブロック・解除の履歴はありません。');
        if (selection) {
          var block = data.current;
          el('state').textContent = block ? actionLabel(block.kind) + ' · ' + block.reason + '（' + (block.blocked_until || '手動解除まで') + '）' : 'ブロックされていません';
          el('block').hidden = !!block && block.kind === 'manual';
          el('block').textContent = block ? '手動ブロックに切り替える' : 'このブログでブロック';
          el('unblock').hidden = !block;
        }
        ready = true;
        syncControls();
        status(message || '');
      }).catch(function(error) {
        if (id === overviewRequest) {
          status((message ? message + ' ' : '') + error.message, true);
        }
      });
    }

    function resetPreview() {
      preview = null;
      el('preview').hidden = true;
      el('candidates').textContent = '';
    }

    function select(next, date) {
      if (busy) { return; }
      selection = next;
      resetPreview();
      el('events').open = !!next;
      el('undo').open = false;
      el('clear').hidden = !next;
      el('selection').hidden = !next;
      el('block-list').textContent = '';
      el('block-count').textContent = '';
      el('event-list').textContent = '';
      el('state').textContent = '';
      el('blog').textContent = next ? '対象ブログ ID ' + next.blogId : '';
      if (next) {
        root.setAttribute('data-history-visitor', next.hash);
        el('id').textContent = '訪問者 ' + next.hash.slice(0, 10) + ' の履歴';
        var day = /^(\d{4}-\d{2}-\d{2})/.exec(date || '');
        period.elements.start_at.value = day ? day[1] + 'T00:00' : '';
        period.elements.end_at.value = day ? day[1] + 'T23:59' : '';
      } else {
        root.removeAttribute('data-history-visitor');
      }
      el('heading').focus();
      Admin.setElementHidden(root.querySelector('.js-df-like-delete-logs'), true);
      root.querySelector('.js-df-like-history').textContent = '履歴を読み込んでいます。';
      reloadHistory();
      loadOverview();
    }

    function run(operation, params, done) {
      if (busy || !ready) { return; }
      busy = true;
      syncControls();
      status('処理しています。');
      request(operation, params).then(done).catch(function(error) {
        if (operation === 'undo' || operation === 'preview_undo') { resetPreview(); }
        status(error.message, true);
      }).finally(function() {
        busy = false;
        syncControls();
      });
    }

    function changeBlock(operation) {
      if (!selection || busy || !ready) { return; }
      if (!confirmBlock(operation, selection)) { return; }
      var params = targetParams();
      params.confirm = '1';
      run(operation, params, function(data) {
        updateRowBlocks(selection, data.current);
        reloadHistory(false);
        return loadOverview(blockMessage(operation), true);
      });
    }

    function closeQuick(restoreFocus) {
      if (!quickTarget) { return; }
      var anchor = quickTarget.anchor;
      popover.hidden = true;
      anchor.setAttribute('aria-expanded', 'false');
      quickTarget = null;
      if (restoreFocus) {
        (anchor.isConnected ? anchor : el('heading')).focus({preventScroll: true});
      }
    }

    function positionQuick() {
      if (!quickTarget || !quickTarget.anchor.isConnected) { return; }
      var rect = quickTarget.anchor.getBoundingClientRect();
      var width = document.documentElement.clientWidth;
      var height = document.documentElement.clientHeight;
      if (rect.bottom < 0 || rect.top > height || rect.right < 0 || rect.left > width) {
        closeQuick(false);
        return;
      }
      var gap = 8;
      var center = rect.left + rect.width / 2;
      var left = Math.max(gap, Math.min(center - popover.offsetWidth / 2, width - popover.offsetWidth - gap));
      var roomBelow = height - rect.bottom - 2 * gap;
      var roomAbove = rect.top - 2 * gap;
      var above = popover.offsetHeight > roomBelow && roomAbove > roomBelow;
      popover.dataset.placement = above ? 'above' : 'below';
      popover.style.left = left + 'px';
      popover.style.top = Math.max(gap, above ? rect.top - popover.offsetHeight - gap : rect.bottom + gap) + 'px';
      var arrow = Math.max(12, Math.min(center - left, popover.offsetWidth - 12));
      popover.style.setProperty('--df-like-visitor-popover-arrow', arrow + 'px');
    }

    function renderQuick(block) {
      var kind = block && block.kind;
      var until = block && block.blocked_until;
      quick('state').textContent = kind === 'manual' ? '手動ブロック中' : kind === 'auto' ?
        '自動一時停止中（' + until + ' まで）' : 'ブロックされていません。';
      quick('block').hidden = kind === 'manual';
      quick('block').textContent = kind === 'auto' ? '手動ブロックに切り替える' : 'ブロック';
      quick('unblock').hidden = !kind;
      syncControls();
      positionQuick();
    }

    function updateRowBlocks(target, block) {
      root.querySelectorAll('[data-visitor-quick]').forEach(function(button) {
        if (button.dataset.visitorQuick === target.hash && button.dataset.blogId === target.blogId) {
          Admin.setVisitorButtonBlock(button, block);
        }
      });
    }

    function openQuick(anchor) {
      if (quickTarget && quickTarget.anchor === anchor) { closeQuick(true); return; }
      closeQuick(false);
      var target = {
        anchor: anchor,
        hash: anchor.dataset.visitorQuick,
        blogId: anchor.dataset.blogId,
        logId: anchor.dataset.visitorLogId,
        date: anchor.dataset.visitorDate,
        loaded: false
      };
      quickTarget = target;
      anchor.setAttribute('aria-expanded', 'true');
      quick('title').textContent = '訪問者 ' + target.hash.slice(0, 10) + '（ブログ ID ' + target.blogId + '）';
      quick('feedback').textContent = 'ブロック状態を確認しています。';
      popover.hidden = false;
      renderQuick(anchor.dataset.visitorKind ? {kind: anchor.dataset.visitorKind, blocked_until: anchor.dataset.visitorUntil} : null);
      if (!quickTarget) { return; }
      quick('close').focus({preventScroll: true});
      request('status', {visitor_hash: target.hash, blog_id: target.blogId}).then(function(data) {
        if (quickTarget !== target) { return; }
        target.loaded = true;
        quick('feedback').textContent = '';
        updateRowBlocks(target, data.current);
        renderQuick(data.current);
      }).catch(function(error) {
        if (quickTarget === target) {
          quick('feedback').textContent = error.message;
          positionQuick();
        }
      });
    }

    function changeQuickBlock(operation) {
      var target = quickTarget;
      if (!target || busy || !target.loaded || !confirmBlock(operation, target)) { return; }
      busy = true;
      quick('close').focus({preventScroll: true});
      syncControls();
      quick('feedback').textContent = '処理しています。';
      request(operation, {visitor_hash: target.hash, blog_id: target.blogId, confirm: '1'}).then(function(data) {
        var message = blockMessage(operation);
        updateRowBlocks(target, data.current);
        if (quickTarget === target || (quickTarget && quickTarget.hash === target.hash && quickTarget.blogId === target.blogId)) {
          quick('feedback').textContent = message;
          renderQuick(data.current);
        }
        reloadHistory(false);
        return loadOverview(message, true);
      }).catch(function(error) {
        if (quickTarget === target) {
          quick('feedback').textContent = error.message;
          positionQuick();
        } else {
          status(error.message, true);
        }
      }).finally(function() {
        busy = false;
        syncControls();
      });
    }

    function selectedCounts() {
      var ids = [];
      var active = 0;
      var logs = 0;
      var checkboxes = el('candidates').querySelectorAll('input[type="checkbox"]');
      checkboxes.forEach(function(box) {
        if (box.checked) {
          ids.push(Number(box.value));
          active += Number(box.dataset.active);
          logs += Number(box.dataset.likes);
        }
      });
      el('all').checked = ids.length > 0 && ids.length === checkboxes.length;
      el('all').indeterminate = ids.length > 0 && ids.length < checkboxes.length;
      el('totals').textContent = ids.length + '記事を選択 · 対象のいいね履歴 ' + logs + '件 · 現在のいいね数から ' + active + '件減少';
      el('apply').disabled = ids.length === 0;
      return ids;
    }

    function showPreview(data) {
      if (!data.rows.length) {
        resetPreview();
        status('指定した期間に取り消せるいいねはありません。');
        return;
      }
      preview = data.token;
      el('candidates').innerHTML = '<table class="adminTable acms-admin-table-admin"><thead><tr><th>記事</th><th>対象のいいね履歴</th><th>現在のいいね数の減少</th></tr></thead><tbody>' + data.rows.map(function(row) {
        return '<tr><td><label><input type="checkbox" checked value="' + Number(row.entry_id) + '" data-active="' + Number(row.active_count) + '" data-likes="' + Number(row.like_count) + '"> ' + Admin.escapeHtml(Admin.entryTitle(row.entry_title, row.entry_id)) + '（ID ' + Number(row.entry_id) + '）</label></td><td>' + Number(row.like_count) + '件</td><td>' + Number(row.active_count) + '件</td></tr>';
      }).join('') + '</tbody></table>';
      el('preview').hidden = false;
      selectedCounts();
      status('対象記事と件数を確認して、取り消す記事を選んでください。');
    }

    root.addEventListener('click', function(event) {
      var anchor = event.target.closest('[data-visitor-quick]');
      if (popover && anchor && root.contains(anchor)) {
        openQuick(anchor);
        return;
      }
      var button = event.target.closest('[data-visitor-select]');
      if (button && root.contains(button)) {
        closeQuick(false);
        select({hash: button.dataset.visitorSelect, blogId: button.dataset.blogId}, button.dataset.visitorDate);
      }
    });
    if (popover) {
      quick('close').addEventListener('click', function() { closeQuick(true); });
      quick('block').addEventListener('click', function() { changeQuickBlock('block'); });
      quick('unblock').addEventListener('click', function() { changeQuickBlock('unblock'); });
      quick('history').addEventListener('click', function() {
        var target = quickTarget;
        if (!target || busy) { return; }
        closeQuick(false);
        select({hash: target.hash, blogId: target.blogId}, target.date);
      });
      document.addEventListener('click', function(event) {
        if (quickTarget && !popover.contains(event.target) && !quickTarget.anchor.contains(event.target)) {
          closeQuick(false);
        }
      });
      document.addEventListener('keydown', function(event) {
        if (event.key === 'Escape' && quickTarget) {
          event.preventDefault();
          closeQuick(true);
        }
      });
      window.addEventListener('resize', positionQuick);
      window.addEventListener('scroll', positionQuick, true);
    }
    el('refresh').addEventListener('click', function() { resetPreview(); loadOverview(); reloadHistory(false); });
    el('clear').addEventListener('click', function() { select(null); });
    el('block').addEventListener('click', function() { changeBlock('block'); });
    el('unblock').addEventListener('click', function() { changeBlock('unblock'); });
    settings.addEventListener('submit', function(event) {
      event.preventDefault();
      var params = {blog_id: blogId};
      ['window_minutes', 'article_limit', 'block_minutes'].forEach(function(key) { params[key] = settings.elements[key].value; });
      run('save_settings', params, function() { return loadOverview('自動一時停止の設定を保存しました。'); });
    });
    period.addEventListener('input', resetPreview);
    period.addEventListener('change', resetPreview);
    period.addEventListener('submit', function(event) {
      event.preventDefault();
      resetPreview();
      if (!selection) { return; }
      var params = targetParams();
      params.start_at = period.elements.start_at.value;
      params.end_at = period.elements.end_at.value;
      if (params.start_at > params.end_at) {
        status('終了日時には開始日時以降を指定してください。', true);
        return;
      }
      run('preview_undo', params, showPreview);
    });
    el('candidates').addEventListener('change', selectedCounts);
    el('all').addEventListener('change', function() {
      var checked = el('all').checked;
      el('candidates').querySelectorAll('input[type="checkbox"]').forEach(function(box) { box.checked = checked; });
      selectedCounts();
    });
    el('apply').addEventListener('click', function() {
      if (!preview || !selection) { return; }
      var ids = selectedCounts();
      if (!ids.length || !window.confirm('訪問者 ' + selection.hash.slice(0, 10) + ' のいいねを取り消しますか？\n' + el('totals').textContent)) { return; }
      var params = targetParams();
      params.start_at = period.elements.start_at.value;
      params.end_at = period.elements.end_at.value;
      params.entry_ids = JSON.stringify(ids);
      params.token = preview;
      params.confirm = '1';
      run('undo', params, function(data) {
        resetPreview();
        reloadHistory();
        return loadOverview('履歴を ' + data.removed_logs + ' 件取り消し、現在のいいねが ' + data.removed_likes + ' 件減りました。');
      });
    });
    loadOverview();
    return {
      selection: function() { return selection; },
      afterHistoryRender: function() {
        if (!quickTarget) { return; }
        var anchor = root.querySelector('[data-visitor-log-id="' + quickTarget.logId + '"]');
        if (!anchor) { closeQuick(popover.contains(document.activeElement)); return; }
        quickTarget.anchor = anchor;
        anchor.setAttribute('aria-expanded', 'true');
        if (quickTarget.loaded) {
          renderQuick(anchor.dataset.visitorKind ? {kind: anchor.dataset.visitorKind, blocked_until: anchor.dataset.visitorUntil} : null);
        } else {
          positionQuick();
        }
      }
    };
  };
})(window);
