// public/assets/js/pm-views.js - ThatRank Tasks: list view, board view, bulk actions, inline editing
(function () {
  'use strict';
  var PM = window.PM;
  var esc = PM.esc;
  var V = PM.views = { dragging: false };
  var infoCache = {};
  var searchTimer = null;

  // Statuses and people for any list (current list comes from PM.listMeta)
  V.listInfo = async function (listId) {
    if (PM.listMeta && PM.listMeta.list.id === listId) return PM.listMeta;
    if (infoCache[listId]) return infoCache[listId];
    var r = await PM.get('lists/get', { id: listId });
    if (r.success) infoCache[listId] = r;
    return r.success ? r : null;
  };
  V.clearCache = function () { infoCache = {}; };

  function filtered() {
    var q = PM.filters.q.toLowerCase();
    var me = PM.tree.me.id;
    var a = PM.filters.assignee;
    return PM.tasks.filter(function (t) {
      if (q && t.title.toLowerCase().indexOf(q) === -1) return false;
      if (a === 'me' && t.assignee_ids.indexOf(me) === -1) return false;
      if (a === 'none' && t.assignee_ids.length) return false;
      if (a && a !== 'me' && a !== 'none' && t.assignee_ids.indexOf(parseInt(a, 10)) === -1) return false;
      if (!PM.filters.showDone && t.status_type === 'done') return false;
      return true;
    });
  }

  function byPos(a, b) { return a.position - b.position || a.id - b.id; }

  // ---------------- Header and toolbar ----------------
  function header() {
    var h = '<div class="pm-head"><button type="button" class="btn sm pm-treebtn" data-act="tree-open"><svg class="i" style="width:15px;height:15px"><use href="#i-menu"/></svg>Spaces</button><div style="flex:1;min-width:0">';
    if (PM.sel.kind === 'list') {
      var l = PM.listMeta.list;
      h += '<div class="crumb"><span class="dot" style="width:9px;height:9px;border-radius:3px;background:' + esc(l.space_color) + ';display:inline-block"></span>' + esc(l.space_name) + (l.folder_name ? ' / ' + esc(l.folder_name) : '') + '</div>' +
        '<h2>' + esc(l.name) + (l.is_private ? ' <svg class="i" style="width:16px;height:16px;color:var(--faint)" aria-label="Private list"><use href="#i-lock"/></svg>' : '') +
        (PM.listMeta.can_manage ? '<button type="button" class="btn xs quiet" data-act="list-head-menu" aria-label="List options"><svg class="i"><use href="#i-more"/></svg></button>' : '') + '</h2>';
    } else {
      h += '<div class="crumb">All spaces you can see</div><h2>Everything</h2>';
    }
    h += '</div></div>';

    var people = PM.sel.kind === 'list' ? PM.listMeta.people : Object.keys(PM.users).map(Number);
    h += '<div class="pm-toolbar">';
    if (PM.sel.kind === 'list') {
      h += '<div class="seg" role="tablist"><button type="button" data-act="view" data-v="list" class="' + (PM.view === 'list' ? 'on' : '') + '"><svg class="i" style="width:14px;height:14px;vertical-align:-2px"><use href="#i-list"/></svg> List</button>' +
        '<button type="button" data-act="view" data-v="board" class="' + (PM.view === 'board' ? 'on' : '') + '"><svg class="i" style="width:14px;height:14px;vertical-align:-2px"><use href="#i-kanban"/></svg> Board</button></div>';
    }
    h += '<label class="search"><svg class="i" style="width:15px;height:15px;color:var(--faint)"><use href="#i-search"/></svg><input id="pmSearch" placeholder="Search tasks" value="' + esc(PM.filters.q) + '"></label>' +
      '<select id="pmAssignee" aria-label="Filter by assignee"><option value="">Anyone</option><option value="me"' + (PM.filters.assignee === 'me' ? ' selected' : '') + '>Assigned to me</option><option value="none"' + (PM.filters.assignee === 'none' ? ' selected' : '') + '>Unassigned</option>' +
      people.map(function (id) { return '<option value="' + id + '"' + (String(PM.filters.assignee) === String(id) ? ' selected' : '') + '>' + esc(PM.user(id).name) + '</option>'; }).join('') + '</select>';
    if (PM.sel.kind === 'list') {
      h += '<label class="chk"><input type="checkbox" id="pmShowDone"' + (PM.filters.showDone ? ' checked' : '') + '> Show done</label>';
    }
    h += '<span class="grow"></span><button type="button" class="btn sm primary" data-act="add-task"><svg class="i" style="width:15px;height:15px"><use href="#i-plus"/></svg>Add task</button></div>';
    return h;
  }

  // ---------------- Render ----------------
  V.render = function () {
    var main = document.getElementById('pmMain');
    if (!main || !PM.sel) return;
    if (PM.sel.kind === 'list' && !PM.listMeta) return;
    var keep = rememberFocus(main);
    var h = header();
    if (PM.sel.kind === 'list' && PM.view === 'board') h += board();
    else h += list();
    h += bulkBar();
    main.innerHTML = h;
    bindToolbar(main);
    if (PM.sel.kind === 'list' && PM.view === 'board') bindBoard(main);
    restoreFocus(main, keep);
  };

  function rememberFocus(main) {
    var a = document.activeElement;
    if (!a || !main.contains(a)) return null;
    if (a.id === 'pmSearch') return { sel: '#pmSearch', val: a.value, pos: a.selectionStart };
    if (a.dataset && a.dataset.qa) return { sel: '[data-qa="' + a.dataset.qa + '"]', val: a.value, pos: a.selectionStart };
    return null;
  }
  function restoreFocus(main, keep) {
    if (!keep) return;
    var el = main.querySelector(keep.sel);
    if (!el) return;
    el.value = keep.val;
    el.focus();
    try { el.setSelectionRange(keep.pos, keep.pos); } catch (e) {}
  }

  function groupsForList(tasks) {
    var groups = [];
    if (PM.sel.kind === 'list') {
      var sts = PM.listMeta.statuses;
      sts.forEach(function (s) { groups.push({ key: 's' + s.id, id: s.id, name: s.name, color: s.color, type: s.type, tasks: [] }); });
      tasks.forEach(function (t) {
        var g = groups.find(function (x) { return x.id === t.status_id; }) || groups[0];
        if (g) g.tasks.push(t);
      });
    } else {
      [['open', 'Not started', '#94a3b8'], ['active', 'In progress', '#2b56f0']].forEach(function (x) {
        groups.push({ key: 't' + x[0], type: x[0], name: x[1], color: x[2], tasks: [] });
      });
      tasks.forEach(function (t) {
        var g = groups.find(function (x) { return x.type === (t.status_type || 'open'); });
        if (g) g.tasks.push(t);
      });
    }
    return groups;
  }

  function list() {
    var all = filtered();
    var ids = {};
    all.forEach(function (t) { ids[t.id] = true; });
    var top = all.filter(function (t) { return !t.parent_id || !ids[t.parent_id]; });
    var subsOf = {};
    all.forEach(function (t) { if (t.parent_id && ids[t.parent_id]) (subsOf[t.parent_id] = subsOf[t.parent_id] || []).push(t); });

    if (!PM.tasks.length) return emptyState();
    var groups = groupsForList(top);
    var h = '';
    var everything = PM.sel.kind === 'everything';
    groups.forEach(function (g) {
      var closedDefault = g.type === 'done';
      var closed = PM.collapsed[g.key] === undefined ? closedDefault : PM.collapsed[g.key];
      g.tasks.sort(byPos);
      h += '<div class="pm-group' + (closed ? ' closed' : '') + '"><div class="gh" data-act="group" data-key="' + g.key + '" role="button" tabindex="0" aria-expanded="' + (!closed) + '">' +
        '<svg class="i tw"><use href="#i-chev"/></svg>' + PM.spill(g.name, g.color) + '<span class="n">' + g.tasks.length + '</span></div>';
      if (!closed) {
        h += '<table class="pm-rows"><colgroup><col style="width:34px"><col><col class="hide-sm" style="width:130px"><col style="width:110px"><col class="hide-sm" style="width:110px"><col style="width:140px"></colgroup><thead><tr><th class="cb"><input type="checkbox" data-act="sel-group" data-key="' + g.key + '" aria-label="Select all in ' + esc(g.name) + '"></th><th>Task</th><th class="hide-sm">Assignees</th><th>Due</th><th class="hide-sm">Priority</th><th>Status</th></tr></thead><tbody>';
        g.tasks.forEach(function (t) {
          h += row(t, false, everything, subsOf[t.id] || []);
          if (PM.expandedParents[t.id]) {
            (subsOf[t.id] || []).sort(byPos).forEach(function (s) { h += row(s, true, everything, []); });
          }
        });
        if (!g.tasks.length) h += '<tr><td></td><td colspan="5" style="color:var(--faint);font-size:12.5px">No tasks</td></tr>';
        if (PM.sel.kind === 'list') {
          h += '<tr class="pm-qa"><td></td><td colspan="5"><input data-qa="' + g.id + '" placeholder="+ Add task to ' + esc(g.name) + ', press Enter" aria-label="New task in ' + esc(g.name) + '"></td></tr>';
        }
        h += '</tbody></table>';
      }
      h += '</div>';
    });
    if (!all.length) h = '<div class="panel"><div class="pm-empty"><h3>No tasks match</h3>Try another search or filter.</div></div>' + h;
    return h;
  }

  function badges(t) {
    var h = '<span class="pm-badges">';
    if (t.subtask_count) h += '<span title="Subtasks"><svg class="i"><use href="#i-sub"/></svg>' + t.subtask_done + '/' + t.subtask_count + '</span>';
    if (t.check_total) h += '<span title="Checklist"><svg class="i"><use href="#i-check"/></svg>' + t.check_done + '/' + t.check_total + '</span>';
    if (t.comment_count) h += '<span title="Comments"><svg class="i"><use href="#i-comment"/></svg>' + t.comment_count + '</span>';
    if (t.attachment_count) h += '<span title="Files"><svg class="i"><use href="#i-clip"/></svg>' + t.attachment_count + '</span>';
    return h + '</span>';
  }

  function crumbs(t, everything) {
    var parts = [];
    if (everything) parts.push([t.space_name, t.folder_name, t.list_name].filter(Boolean).join(' / '));
    if (t.parent_id && t.parent_title) parts.push('in ' + t.parent_title);
    return parts.length ? '<div class="crumbs">' + esc(parts.join(' / ')) + '</div>' : '';
  }

  function row(t, isSub, everything, subs) {
    var done = t.status_type === 'done';
    var sel = !!PM.selected[t.id];
    var hasSubs = subs.length > 0;
    return '<tr class="task' + (isSub ? ' sub' : '') + (done ? ' done' : '') + (sel ? ' sel' : '') + '" data-tid="' + t.id + '">' +
      '<td class="cb"><input type="checkbox" data-act="sel" data-id="' + t.id + '"' + (sel ? ' checked' : '') + ' aria-label="Select ' + esc(t.title) + '"></td>' +
      '<td class="ttl"><div class="tl">' + (isSub ? '' : '<button type="button" class="xp' + (PM.expandedParents[t.id] ? ' open' : '') + (hasSubs ? '' : ' none') + '" data-act="expand" data-id="' + t.id + '" aria-label="Show subtasks"><svg class="i"><use href="#i-chev"/></svg></button>') +
      '<button type="button" class="open" data-act="open" data-id="' + t.id + '">' + esc(t.title) + '</button>' + badges(t) + '</div>' + crumbs(t, everything && !isSub) + '</td>' +
      '<td class="hide-sm"><button type="button" class="pm-cell' + (t.assignee_ids.length ? '' : ' empty') + '" data-act="assignees" data-id="' + t.id + '">' + (t.assignee_ids.length ? PM.avatars(t.assignee_ids) : 'Assign') + '</button></td>' +
      '<td><button type="button" class="pm-cell pm-due ' + PM.dueClass(t) + (t.due_date ? '' : ' empty') + '" data-act="due" data-id="' + t.id + '">' + (t.due_date ? PM.fmtDate(t.due_date) : 'Set date') + '</button></td>' +
      '<td class="hide-sm"><button type="button" class="pm-cell' + (t.priority ? '' : ' empty') + '" data-act="priority" data-id="' + t.id + '">' + (t.priority ? PM.prio(t.priority) : 'None') + '</button></td>' +
      '<td><button type="button" class="pm-spill sm" style="background:' + esc(t.status_color || '#94a3b8') + '" data-act="status" data-id="' + t.id + '">' + esc(t.status_name || 'No status') + '</button></td>' +
      '</tr>';
  }

  function emptyState() {
    if (PM.sel.kind === 'everything') {
      return '<div class="panel"><div class="pm-empty"><h3>No open tasks yet</h3>Pick a list on the left and add the first task.</div></div>';
    }
    return '<div class="panel"><div class="pm-empty"><h3>This list is empty</h3>Add the first task for ' + esc(PM.listMeta.list.name) + '.<br>' +
      '<button type="button" class="btn primary" data-act="add-task"><svg class="i" style="width:15px;height:15px"><use href="#i-plus"/></svg>Add task</button></div></div>';
  }

  // ---------------- Board ----------------
  function board() {
    var all = filtered().filter(function (t) { return !t.parent_id; });
    var h = '<div class="pm-board">';
    PM.listMeta.statuses.forEach(function (s) {
      var cards = all.filter(function (t) { return t.status_id === s.id; }).sort(byPos);
      if (!PM.filters.showDone && s.type === 'done') return;
      h += '<div class="pm-col"><div class="ch">' + PM.spill(s.name, s.color) + '<span class="n">' + cards.length + '</span></div>' +
        '<div class="cards" data-status="' + s.id + '">';
      cards.forEach(function (t) {
        h += '<div class="pm-card' + (t.status_type === 'done' ? ' done' : '') + '" data-id="' + t.id + '" tabindex="0" role="button" aria-label="' + esc(t.title) + '">' +
          '<div class="t">' + esc(t.title) + '</div>' +
          '<div class="m">' + PM.prio(t.priority) + (t.due_date ? '<span class="pm-due ' + PM.dueClass(t) + '"><svg class="i" style="width:13px;height:13px;vertical-align:-2px"><use href="#i-cal"/></svg> ' + PM.fmtDate(t.due_date) + '</span>' : '') +
          badges(t) + '<span class="grow"></span>' + PM.avatars(t.assignee_ids) + '</div></div>';
      });
      h += '</div><div class="addwrap" data-status="' + s.id + '"><button type="button" class="add" data-act="col-add" data-status="' + s.id + '">+ Add task</button></div></div>';
    });
    return h + '</div>';
  }

  function bindBoard(main) {
    if (!window.Sortable) return;
    main.querySelectorAll('.pm-col .cards').forEach(function (col) {
      Sortable.create(col, {
        group: 'pm-board',
        animation: 140,
        ghostClass: 'ghost',
        dragClass: 'drag',
        delay: 120,
        delayOnTouchOnly: true,
        forceFallback: true,
        fallbackOnBody: true,
        onStart: function () { V.dragging = true; },
        onEnd: async function (ev) {
          V.dragging = false;
          var card = ev.item;
          var id = parseInt(card.dataset.id, 10);
          var statusId = parseInt(ev.to.dataset.status, 10);
          var prev = card.previousElementSibling, next = card.nextElementSibling;
          if (ev.from === ev.to && ev.oldIndex === ev.newIndex) return;
          var r = await PM.post('tasks/move', {
            id: id, status_id: statusId,
            after_id: prev ? prev.dataset.id : 0,
            before_id: next ? next.dataset.id : 0
          });
          if (r.success) PM.upsert(r.task);
          V.render();
          if (PM.drawer && PM.drawer.taskId() === id) PM.drawer.refreshIfIdle();
        }
      });
    });
    main.querySelectorAll('.pm-card').forEach(function (c) {
      c.addEventListener('click', function () { if (PM.drawer) PM.drawer.open(parseInt(c.dataset.id, 10)); });
      c.addEventListener('keydown', function (e) { if (e.key === 'Enter') c.click(); });
    });
  }

  // ---------------- Bulk bar ----------------
  function bulkBar() {
    var ids = Object.keys(PM.selected);
    if (!ids.length) return '';
    var statusOpts = '';
    if (PM.sel.kind === 'list') {
      statusOpts = PM.listMeta.statuses.map(function (s) { return '<option value="' + s.id + '">' + esc(s.name) + '</option>'; }).join('');
    }
    var people = PM.sel.kind === 'list' ? PM.listMeta.people : Object.keys(PM.users).map(Number);
    var lists = PM.tree.lists.map(function (l) {
      var sp = PM.space(l.space_id);
      return '<option value="' + l.id + '">' + esc((sp ? sp.name + ' / ' : '') + l.name) + '</option>';
    }).join('');
    return '<div class="pm-bulk" role="region" aria-label="Bulk actions"><b>' + ids.length + ' selected</b>' +
      (statusOpts ? '<select data-bulk="status" aria-label="Set status"><option value="">Status</option>' + statusOpts + '</select>' : '') +
      '<select data-bulk="assign" aria-label="Assign"><option value="">Assign</option>' + people.map(function (id) { return '<option value="' + id + '">' + esc(PM.user(id).name) + '</option>'; }).join('') + '</select>' +
      '<select data-bulk="unassign" aria-label="Unassign"><option value="">Unassign</option>' + people.map(function (id) { return '<option value="' + id + '">' + esc(PM.user(id).name) + '</option>'; }).join('') + '</select>' +
      '<input type="date" data-bulk="due_date" aria-label="Set due date">' +
      '<select data-bulk="priority" aria-label="Set priority"><option value="">Priority</option><option value="1">Urgent</option><option value="2">High</option><option value="3">Normal</option><option value="4">Low</option><option value="0">None</option></select>' +
      '<select data-bulk="move" aria-label="Move to list"><option value="">Move to</option>' + lists + '</select>' +
      '<button type="button" class="btn sm" data-act="bulk-archive">Archive</button>' +
      '<button type="button" class="btn sm" data-act="bulk-clear">Clear</button></div>';
  }

  async function runBulk(action, value) {
    var ids = Object.keys(PM.selected);
    if (!ids.length || value === '') return;
    var r = await PM.post('tasks/bulk', { ids: ids.join(','), action: action, value: value });
    if (r.success) {
      PM.toast(r.updated + ' updated' + (r.skipped ? ', ' + r.skipped + ' skipped (no edit rights)' : '') + '.');
      PM.selected = {};
      await PM.reloadTasks();
      if (action === 'move' || action === 'archive') PM.refreshTree();
    }
  }

  // ---------------- Events ----------------
  function bindToolbar(main) {
    var s = main.querySelector('#pmSearch');
    if (s) s.addEventListener('input', function () {
      var v = this.value;
      clearTimeout(searchTimer);
      searchTimer = setTimeout(function () { PM.filters.q = v; V.render(); }, 180);
    });
    var a = main.querySelector('#pmAssignee');
    if (a) a.addEventListener('change', function () { PM.filters.assignee = this.value; V.render(); });
    var d = main.querySelector('#pmShowDone');
    if (d) d.addEventListener('change', function () { PM.filters.showDone = this.checked; V.render(); });
    main.querySelectorAll('[data-bulk]').forEach(function (el) {
      el.addEventListener('change', function () { runBulk(el.dataset.bulk, el.value); });
    });
    main.querySelectorAll('input[data-qa]').forEach(function (inp) {
      inp.addEventListener('keydown', async function (e) {
        if (e.key !== 'Enter') return;
        var title = inp.value.trim();
        if (!title) return;
        inp.disabled = true;
        var r = await PM.post('tasks/create', { list_id: PM.sel.id, title: title, status_id: inp.dataset.qa });
        inp.disabled = false;
        if (r.success) {
          inp.value = '';
          PM.upsert(r.task);
          V.render();
          var again = document.querySelector('[data-qa="' + inp.dataset.qa + '"]');
          if (again) again.focus();
          bumpCount(PM.sel.id, 1);
        }
      });
    });
  }

  function bumpCount(listId, n) {
    var l = PM.list(listId);
    if (l) { l.open_count = Math.max(0, (l.open_count || 0) + n); PM.renderTree(); }
  }

  function taskById(id) { return PM.tasks.find(function (t) { return t.id === id; }); }

  async function saveField(t, data) {
    data.id = t.id;
    var r = await PM.post('tasks/update', data);
    if (r.success) {
      PM.upsert(r.task);
      V.render();
      if (PM.drawer && PM.drawer.taskId() === t.id) PM.drawer.refreshIfIdle();
    }
    return r;
  }

  V.onClick = async function (e, a, act) {
    var id = parseInt(a.dataset.id, 10);
    var t = id ? taskById(id) : null;
    switch (act) {
      case 'view':
        PM.view = a.dataset.v;
        PM.LS.set('view_' + PM.sel.id, PM.view);
        V.render();
        break;
      case 'list-head-menu': PM.listMenu(a, PM.sel.id); break;
      case 'group':
        var k = a.dataset.key;
        var g = a.closest('.pm-group');
        PM.collapsed[k] = !g.classList.contains('closed');
        V.render();
        break;
      case 'open': if (PM.drawer) PM.drawer.open(id); break;
      case 'expand': PM.expandedParents[id] = !PM.expandedParents[id]; V.render(); break;
      case 'sel':
        if (a.checked) PM.selected[id] = true; else delete PM.selected[id];
        V.render();
        break;
      case 'sel-group':
        var tbl = a.closest('table');
        tbl.querySelectorAll('input[data-act="sel"]').forEach(function (cb) {
          if (a.checked) PM.selected[cb.dataset.id] = true; else delete PM.selected[cb.dataset.id];
        });
        V.render();
        break;
      case 'bulk-clear': PM.selected = {}; V.render(); break;
      case 'bulk-archive':
        if (!await PM.confirm('Archive tasks', 'Archive ' + Object.keys(PM.selected).length + ' tasks and their subtasks?', 'Archive')) return;
        runBulk('archive', 1);
        break;
      case 'status':
        if (!t) return;
        var info = await V.listInfo(t.list_id);
        if (!info) return;
        PM.statusPicker(a, info.statuses, t.status_id, function (sid) {
          var was = t.status_type;
          saveField(t, { status_id: sid }).then(function (r) {
            if (r.success && PM.sel.kind === 'list') {
              var now = r.task.status_type;
              if (was !== 'done' && now === 'done' && !t.parent_id) bumpCount(t.list_id, -1);
              if (was === 'done' && now !== 'done' && !t.parent_id) bumpCount(t.list_id, 1);
            }
          });
        });
        break;
      case 'priority':
        if (!t) return;
        PM.priorityPicker(a, t.priority, function (p) { saveField(t, { priority: p }); });
        break;
      case 'due':
        if (!t) return;
        PM.datePicker(a, t.due_date, function (d) { saveField(t, { due_date: d || '' }); });
        break;
      case 'assignees':
        if (!t) return;
        var li = await V.listInfo(t.list_id);
        if (!li) return;
        var timer = null;
        PM.peoplePicker(a, li.people, t.assignee_ids, function (ids) {
          t.assignee_ids = ids;
          clearTimeout(timer);
          timer = setTimeout(async function () {
            var r = await PM.post('tasks/assignees', { id: t.id, user_ids: ids.join(',') });
            if (r.success) {
              t.assignee_ids = r.assignee_ids;
              var cell = document.querySelector('[data-act="assignees"][data-id="' + t.id + '"]');
              if (cell) cell.innerHTML = t.assignee_ids.length ? PM.avatars(t.assignee_ids) : 'Assign';
              if (PM.drawer && PM.drawer.taskId() === t.id) PM.drawer.refreshIfIdle();
            }
          }, 400);
        });
        break;
      case 'add-task':
        if (PM.sel.kind === 'list') {
          if (PM.view === 'board') {
            var first = document.querySelector('[data-act="col-add"]');
            if (first) first.click();
          } else {
            var openSt = PM.listMeta.statuses.find(function (s) { return s.type === 'open'; }) || PM.listMeta.statuses[0];
            var key = 's' + openSt.id;
            if (PM.collapsed[key]) { PM.collapsed[key] = false; V.render(); }
            var inp = document.querySelector('[data-qa="' + openSt.id + '"]');
            if (inp) { inp.scrollIntoView({ block: 'center' }); inp.focus(); }
          }
        } else {
          V.quickCreate();
        }
        break;
      case 'col-add':
        var wrap = a.parentNode;
        var sid = wrap.dataset.status;
        wrap.innerHTML = '<div class="addin"><input placeholder="Task name, press Enter" aria-label="New task"></div>';
        var input = wrap.querySelector('input');
        input.focus();
        input.addEventListener('keydown', async function (ev) {
          if (ev.key === 'Escape') { V.render(); return; }
          if (ev.key !== 'Enter' || !input.value.trim()) return;
          var r = await PM.post('tasks/create', { list_id: PM.sel.id, title: input.value.trim(), status_id: sid });
          if (r.success) {
            PM.upsert(r.task);
            bumpCount(PM.sel.id, 1);
            V.render();
            var btn = document.querySelector('.addwrap[data-status="' + sid + '"] [data-act="col-add"]');
            if (btn) btn.click();
          }
        });
        input.addEventListener('blur', function () { setTimeout(function () { if (!input.value.trim() && document.body.contains(input)) V.render(); }, 150); });
        break;
    }
  };

  // Add a task from Everything: pick a list first
  V.quickCreate = function () {
    var opts = PM.tree.lists.map(function (l) {
      var sp = PM.space(l.space_id), f = l.folder_id ? PM.folder(l.folder_id) : null;
      return '<option value="' + l.id + '">' + esc([sp && sp.name, f && f.name, l.name].filter(Boolean).join(' / ')) + '</option>';
    }).join('');
    if (!opts) { PM.toast('Create a list first.'); return; }
    PM.modal({
      title: 'New task',
      body: '<div class="field"><label>Task name</label><input type="text" id="pmQcTitle" maxlength="255"></div>' +
        '<div class="field"><label>List</label><select id="pmQcList" class="pm-select">' + opts + '</select></div>' +
        '<div class="field"><label>Due date (optional)</label><input type="date" id="pmQcDue"></div>',
      okLabel: 'Create task',
      onOk: async function (m) {
        var title = m.querySelector('#pmQcTitle').value.trim();
        if (!title) { PM.toast('Give the task a name.'); return false; }
        var r = await PM.post('tasks/create', { list_id: m.querySelector('#pmQcList').value, title: title, due_date: m.querySelector('#pmQcDue').value, assignee_ids: String(PM.tree.me.id) });
        if (!r.success) return false;
        PM.upsert(r.task);
        V.render();
        PM.refreshTree();
        if (PM.drawer) PM.drawer.open(r.id);
      }
    });
  };
})();
