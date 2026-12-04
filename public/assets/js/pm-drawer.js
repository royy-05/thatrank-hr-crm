// public/assets/js/pm-drawer.js - ThatRank Tasks: task panel (details, subtasks, checklists, files, comments, activity)
(function () {
  'use strict';
  var PM = window.PM;
  var esc = PM.esc;
  var D = { id: 0, data: null, comments: [], activity: [], tab: 'comments', editingDesc: false, mentionIds: [] };
  var bg = null, el = null;

  var FIELD = { status: 'status', priority: 'priority', start_date: 'start date', due_date: 'due date', title: 'name', list: 'list' };

  function apiBase() { return (window.APP_CONFIG && window.APP_CONFIG.apiBase) || '/api'; }

  PM.drawer = {
    isOpen: function () { return !!el; },
    taskId: function () { return el ? D.id : 0; },
    open: open,
    close: close,
    refreshIfIdle: function () {
      if (!el) return;
      var a = document.activeElement;
      if (a && el.contains(a) && /INPUT|TEXTAREA/.test(a.tagName)) return;
      if (D.editingDesc) return;
      load(true);
    }
  };

  async function open(id) {
    D.id = id;
    D.editingDesc = false;
    D.mentionIds = [];
    if (!el) {
      bg = document.createElement('div');
      bg.className = 'pm-drawer-bg';
      bg.addEventListener('click', close);
      el = document.createElement('aside');
      el.className = 'pm-drawer';
      el.setAttribute('role', 'dialog');
      el.setAttribute('aria-modal', 'true');
      el.setAttribute('aria-label', 'Task details');
      el.addEventListener('click', onClick);
      el.addEventListener('change', onChange);
      document.body.appendChild(bg);
      document.body.appendChild(el);
    }
    el.innerHTML = '<div class="dh"><div class="crumb">Loading...</div><button type="button" class="btn xs quiet" data-d="close" aria-label="Close"><svg class="i"><use href="#i-x"/></svg></button></div>';
    var ok = await load(false);
    if (!ok) { close(); return; }
    // Opening a task clears its alerts
    TR.api('/api/pm/inbox/read', 'POST', { task_id: id }).then(function (r) { if (r && r.success) PM.setBadge(r.unread); });
  }

  function close() {
    if (bg) bg.remove();
    if (el) el.remove();
    bg = el = null;
    D.id = 0;
    PM.closePop();
  }

  async function load(keepScroll) {
    var id = D.id;
    var res = await Promise.all([PM.get('tasks/get', { id: id }), TR.api('/api/pm/comments?task_id=' + id)]);
    if (!res[0].success || D.id !== id || !el) return false;
    D.data = res[0];
    D.comments = res[1] && res[1].success ? res[1].comments : [];
    D.activity = res[1] && res[1].success ? res[1].activity : [];
    var scroll = keepScroll && el.querySelector('.db') ? el.querySelector('.db').scrollTop : 0;
    render();
    if (keepScroll) el.querySelector('.db').scrollTop = scroll;
    // Keep list and board in step
    if (PM.tasks && PM.sel) {
      var row = D.data.task;
      var inView = PM.tasks.some(function (t) { return t.id === row.id; });
      if (inView || (PM.sel.kind === 'list' && row.list_id === PM.sel.id)) {
        PM.upsert(row);
        D.data.subtasks.forEach(function (s) { PM.upsert(s); });
        if (PM.screen === 'tasks' && PM.views && !PM.views.dragging) PM.views.render();
      }
    }
    return true;
  }

  async function syncAfter(r) {
    if (r && r.success) await load(true);
    return r;
  }

  function render() {
    var d = D.data, t = d.task, can = d.can_edit;
    var crumbs = [t.space_name, t.folder_name, t.list_name].filter(Boolean).join(' / ');
    var created = PM.user(t.created_by);
    var h = '<div class="dh"><div class="crumb" title="' + esc(crumbs) + '">' + esc(crumbs) + '</div>' +
      '<button type="button" class="btn xs ' + (d.is_watching ? '' : 'quiet') + '" data-d="watch" title="' + (d.is_watching ? 'You get alerts for this task' : 'Get alerts for this task') + '"><svg class="i" style="width:15px;height:15px"><use href="#i-eye"/></svg>' + (d.is_watching ? 'Watching' : 'Watch') + '</button>' +
      '<button type="button" class="btn xs quiet" data-d="menu" aria-label="Task options"><svg class="i"><use href="#i-more"/></svg></button>' +
      '<button type="button" class="btn xs quiet" data-d="close" aria-label="Close"><svg class="i"><use href="#i-x"/></svg></button></div>';
    h += '<div class="db">';
    if (d.task.archived) h += '<div class="pill warn plain" style="margin-bottom:10px">Archived task</div>';
    if (t.parent_id) h += '<button type="button" class="btn xs quiet" data-d="open-task" data-id="' + t.parent_id + '" style="margin-bottom:6px"><svg class="i" style="width:14px;height:14px;transform:rotate(180deg)"><use href="#i-chev"/></svg>' + esc(t.parent_title || 'Parent task') + '</button>';
    h += '<textarea class="ttl" rows="1" maxlength="255" data-d-title aria-label="Task name"' + (can ? '' : ' readonly') + '>' + esc(t.title) + '</textarea>';
    if (!can) h += '<p class="pm-hint">You can view, comment, add subtasks and tick checklists. Only the creator, assignees and space managers can change the fields.</p>';

    h += '<div class="pm-meta">' +
      '<span class="k">Status</span><div><button type="button" class="pm-spill" style="background:' + esc(t.status_color || '#94a3b8') + '" data-d="status"' + (can ? '' : ' disabled') + '>' + esc(t.status_name || 'No status') + '</button></div>' +
      '<span class="k">Assignees</span><div><button type="button" class="pm-cell' + (t.assignee_ids.length ? '' : ' empty') + '" data-d="assignees"' + (can ? '' : ' disabled') + '>' +
        (t.assignee_ids.length ? PM.avatars(t.assignee_ids, 6) + ' ' + esc(t.assignee_ids.map(function (i) { return PM.user(i).name.split(' ')[0]; }).join(', ')) : 'Add people') + '</button></div>' +
      '<span class="k">Dates</span><div class="dates"><label class="pm-hint">Start <input type="date" data-d-field="start_date" value="' + esc(t.start_date || '') + '"' + (can ? '' : ' disabled') + '></label>' +
        '<label class="pm-hint">Due <input type="date" data-d-field="due_date" value="' + esc(t.due_date || '') + '"' + (can ? '' : ' disabled') + '></label>' +
        (t.due_date ? '<span class="pm-due ' + PM.dueClass(t) + '" style="font-size:12px">' + PM.fmtDate(t.due_date) + '</span>' : '') + '</div>' +
      '<span class="k">Priority</span><div><button type="button" class="pm-cell' + (t.priority ? '' : ' empty') + '" data-d="priority"' + (can ? '' : ' disabled') + '>' + (t.priority ? PM.prio(t.priority) : 'None') + '</button></div>' +
      '<span class="k">Created</span><div class="pm-hint">' + esc(created.name) + ', ' + PM.ago(t.created_at) + (d.watcher_ids.length ? ' &middot; ' + d.watcher_ids.length + ' watching' : '') + '</div>' +
      '</div>';

    // Description
    h += '<div class="pm-sec"><div class="sh"><h4>Description</h4><span class="grow"></span>' +
      (can && !D.editingDesc ? '<button type="button" class="btn xs quiet" data-d="desc-edit">Edit</button>' : '') + '</div>';
    if (D.editingDesc) {
      h += '<textarea class="pm-ta" data-d-desc>' + esc(t.description || '') + '</textarea>' +
        '<div style="display:flex;gap:8px;align-items:center;margin-top:6px"><span class="pm-hint" style="flex:1">**bold**, _italic_, - list, 1. list, # heading, links work.</span>' +
        '<button type="button" class="btn sm quiet" data-d="desc-cancel">Cancel</button><button type="button" class="btn sm primary" data-d="desc-save">Save</button></div>';
    } else {
      h += '<div class="pm-desc' + (can ? ' ed' : '') + (t.description ? '' : ' empty') + '"' + (can ? ' data-d="desc-edit"' : '') + '>' +
        (t.description ? PM.md(t.description) : (can ? 'Add details, links and notes' : 'No description')) + '</div>';
    }
    h += '</div>';

    // Subtasks
    if (!t.parent_id) {
      var doneSubs = d.subtasks.filter(function (s) { return s.status_type === 'done'; }).length;
      h += '<div class="pm-sec"><div class="sh"><h4>Subtasks</h4><span class="meta">' + (d.subtasks.length ? doneSubs + ' of ' + d.subtasks.length + ' done' : '') + '</span></div>';
      if (d.subtasks.length) {
        h += '<div class="pm-sublist">';
        d.subtasks.forEach(function (s) {
          var done = s.status_type === 'done';
          h += '<div class="pm-subrow' + (done ? ' done' : '') + '"><button type="button" class="pm-circle' + (done ? ' on' : '') + '" data-d="sub-toggle" data-id="' + s.id + '" aria-label="' + (done ? 'Reopen' : 'Complete') + ' ' + esc(s.title) + '"></button>' +
            '<button type="button" class="open" data-d="open-task" data-id="' + s.id + '">' + esc(s.title) + '</button>' +
            (s.due_date ? '<span class="pm-due ' + PM.dueClass(s) + '" style="font-size:12px">' + PM.fmtDate(s.due_date) + '</span>' : '') +
            PM.avatars(s.assignee_ids) + PM.spill(s.status_name, s.status_color, 'sm') + '</div>';
        });
        h += '</div>';
      }
      if (!d.task.archived) h += '<div class="pm-addline"><input data-d-newsub placeholder="Add a subtask, press Enter" maxlength="255" aria-label="New subtask"></div>';
      h += '</div>';
    }

    // Checklists
    h += '<div class="pm-sec"><div class="sh"><h4>Checklists</h4><span class="grow"></span>' + (d.task.archived ? '' : '<button type="button" class="btn xs quiet" data-d="cl-add"><svg class="i" style="width:14px;height:14px"><use href="#i-plus"/></svg>Checklist</button>') + '</div>';
    d.checklists.forEach(function (cl) {
      var done = cl.items.filter(function (i) { return i.is_done; }).length;
      var pct = cl.items.length ? Math.round(done * 100 / cl.items.length) : 0;
      h += '<div class="pm-cl"><div class="clh"><b>' + esc(cl.name) + '</b><span class="pm-hint">' + done + '/' + cl.items.length + '</span>' +
        (can ? '<button type="button" class="btn xs quiet" data-d="cl-del" data-id="' + cl.id + '" aria-label="Delete checklist"><svg class="i" style="width:14px;height:14px"><use href="#i-x"/></svg></button>' : '') + '</div>' +
        '<div class="bar"><i style="width:' + pct + '%"></i></div>';
      cl.items.forEach(function (it) {
        h += '<label class="pm-cli' + (it.is_done ? ' done' : '') + '"><input type="checkbox" data-d-item="' + it.id + '"' + (it.is_done ? ' checked' : '') + '><span>' + esc(it.content) + '</span>' +
          (can ? '<button type="button" class="x" data-d="item-del" data-id="' + it.id + '" aria-label="Remove item"><svg class="i"><use href="#i-x"/></svg></button>' : '') + '</label>';
      });
      if (!d.task.archived) h += '<div class="pm-addline"><input data-d-newitem="' + cl.id + '" placeholder="Add an item, press Enter" maxlength="500" aria-label="New checklist item"></div>';
      h += '</div>';
    });
    h += '</div>';

    // Attachments
    h += '<div class="pm-sec"><div class="sh"><h4>Files</h4><span class="meta">' + (d.attachments.length || '') + '</span><span class="grow"></span>' +
      (d.task.archived ? '' : '<label class="btn xs quiet" style="cursor:pointer"><svg class="i" style="width:14px;height:14px"><use href="#i-clip"/></svg>Attach<input type="file" data-d-file multiple hidden></label>') + '</div>';
    d.attachments.forEach(function (a) {
      var url = apiBase() + '/pm/attachments/download?id=' + a.id;
      var isImg = /^image\/(png|jpeg|gif|webp)$/.test(a.mime_type);
      h += '<div class="pm-att"><svg class="i" style="width:16px;height:16px;color:var(--muted)"><use href="#i-clip"/></svg>' +
        '<a href="' + esc(url + (isImg ? '&inline=1' : '')) + '" target="_blank" rel="noopener">' + esc(a.original_name) + '</a>' +
        '<span class="s">' + PM.fmtSize(a.size_bytes) + ' &middot; ' + esc(PM.user(a.uploaded_by).name.split(' ')[0]) + ', ' + PM.ago(a.created_at) + '</span>' +
        '<button type="button" class="x" data-d="att-del" data-id="' + a.id + '" aria-label="Remove file"><svg class="i"><use href="#i-x"/></svg></button></div>';
    });
    if (!d.task.archived) h += '<div class="pm-drop" data-d-drop>Drop files here (up to 10 MB each)</div>';
    h += '</div>';

    // Comments and activity
    h += '<div class="pm-sec"><div class="pm-tabs" role="tablist">' +
      '<button type="button" role="tab" data-d="tab" data-tab="comments" class="' + (D.tab === 'comments' ? 'on' : '') + '">Comments (' + D.comments.length + ')</button>' +
      '<button type="button" role="tab" data-d="tab" data-tab="activity" class="' + (D.tab === 'activity' ? 'on' : '') + '">Activity</button></div>';
    if (D.tab === 'comments') {
      if (!D.comments.length) h += '<p class="pm-hint">No comments yet. Use @ to mention someone.</p>';
      D.comments.forEach(function (c) { h += commentHtml(c); });
      h += '<div class="pm-compose"><textarea data-d-comment placeholder="Write a comment. Type @ to mention someone. Ctrl+Enter sends." maxlength="10000" aria-label="New comment"></textarea>' +
        '<div class="row"><select data-d-assign class="pm-select" aria-label="Assign this comment"><option value="">No one to act on it</option>' +
        d.people.map(function (id) { return '<option value="' + id + '">Assign to ' + esc(PM.user(id).name) + '</option>'; }).join('') + '</select>' +
        '<span class="grow"></span><button type="button" class="btn sm primary" data-d="comment-send">Comment</button></div></div>';
    } else {
      if (!D.activity.length) h += '<p class="pm-hint">No activity yet.</p>';
      D.activity.forEach(function (a) {
        h += '<div class="pm-act"><span><b>' + esc(PM.user(a.user_id).name) + '</b> ' + activityText(a) + '</span><span class="t">' + PM.ago(a.created_at) + '</span></div>';
      });
    }
    h += '</div></div>';
    el.innerHTML = h;
    autosize(el.querySelector('[data-d-title]'));
    bindInputs();
  }

  function commentHtml(c) {
    var body = esc(c.body);
    c.mentions.forEach(function (uid) {
      var n = esc('@' + PM.user(uid).name);
      body = body.split(n).join('<span class="mn">' + n + '</span>');
    });
    body = PM.inline(body).replace(/\r?\n/g, '<br>');
    var h = '<div class="pm-cm" data-cid="' + c.id + '">' + PM.avatar(c.user_id) + '<div class="w"><div class="h"><b>' + esc(PM.user(c.user_id).name) + '</b><span class="t">' + PM.ago(c.created_at) + (c.edited ? ' (edited)' : '') + '</span>' +
      '<span class="acts">' + (c.can_edit ? '<button type="button" class="btn xs quiet" data-d="cm-edit" data-id="' + c.id + '">Edit</button>' : '') +
      (c.can_delete ? '<button type="button" class="btn xs quiet" data-d="cm-del" data-id="' + c.id + '">Delete</button>' : '') + '</span></div>' +
      '<div class="b">' + body + '</div>';
    if (c.assigned_to) {
      h += '<div class="asg' + (c.resolved ? ' res' : '') + '">' + (c.resolved ? 'Resolved' : 'Assigned to ' + esc(PM.user(c.assigned_to).name)) +
        (c.can_resolve ? '<button type="button" class="btn xs" data-d="cm-resolve" data-id="' + c.id + '" data-v="' + (c.resolved ? 0 : 1) + '">' + (c.resolved ? 'Reopen' : 'Resolve') + '</button>' : '') + '</div>';
    }
    return h + '</div></div>';
  }

  function activityText(a) {
    var f = FIELD[a.field] || a.field;
    var o = a.old_value ? '<b>' + esc(a.field === 'start_date' || a.field === 'due_date' ? PM.fmtDate(a.old_value) : a.old_value) + '</b>' : 'nothing';
    var n = a.new_value ? '<b>' + esc(a.field === 'start_date' || a.field === 'due_date' ? PM.fmtDate(a.new_value) : a.new_value) + '</b>' : 'nothing';
    switch (a.action) {
      case 'created': return 'created this task';
      case 'subtask_created': return 'created this subtask';
      case 'subtask_added': return 'added subtask ' + n;
      case 'updated': return a.field === 'description' ? 'updated the description' : 'changed ' + esc(f) + ' from ' + o + ' to ' + n;
      case 'assignee_added': return 'assigned ' + n;
      case 'assignee_removed': return 'unassigned ' + o;
      case 'moved': return 'moved it from ' + o + ' to ' + n;
      case 'archived': return 'archived it';
      case 'restored': return 'restored it';
      case 'checklist_added': return 'added checklist ' + n;
      case 'checklist_removed': return 'removed a checklist';
      case 'checklist_checked': return 'checked ' + n;
      case 'checklist_unchecked': return 'unchecked ' + n;
      case 'attachment_added': return 'attached ' + n;
      case 'attachment_removed': return 'removed file ' + o;
      default: return esc(a.action);
    }
  }

  function autosize(ta) {
    if (!ta) return;
    ta.style.height = 'auto';
    ta.style.height = ta.scrollHeight + 'px';
  }

  // ---------------- Inputs bound after each render ----------------
  function bindInputs() {
    var title = el.querySelector('[data-d-title]');
    if (title && !title.readOnly) {
      title.addEventListener('input', function () { autosize(title); });
      title.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); title.blur(); } });
      title.addEventListener('blur', async function () {
        var v = title.value.trim();
        if (!v) { title.value = D.data.task.title; return; }
        if (v !== D.data.task.title) syncAfter(await PM.post('tasks/update', { id: D.id, title: v }));
      });
    }
    var sub = el.querySelector('[data-d-newsub]');
    if (sub) sub.addEventListener('keydown', async function (e) {
      if (e.key !== 'Enter' || !sub.value.trim()) return;
      sub.disabled = true;
      var r = await PM.post('tasks/create', { list_id: D.data.task.list_id, parent_id: D.id, title: sub.value.trim() });
      sub.disabled = false;
      if (r.success) {
        await load(true);
        var again = el.querySelector('[data-d-newsub]');
        if (again) again.focus();
      }
    });
    el.querySelectorAll('[data-d-newitem]').forEach(function (inp) {
      inp.addEventListener('keydown', async function (e) {
        if (e.key !== 'Enter' || !inp.value.trim()) return;
        var cid = inp.dataset.dNewitem;
        var r = await PM.post('checklist-items/save', { checklist_id: cid, content: inp.value.trim() });
        if (r.success) {
          await load(true);
          var again = el.querySelector('[data-d-newitem="' + cid + '"]');
          if (again) again.focus();
        }
      });
    });
    var drop = el.querySelector('[data-d-drop]');
    if (drop) {
      ['dragenter', 'dragover'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.add('over'); }); });
      ['dragleave', 'drop'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.remove('over'); }); });
      drop.addEventListener('drop', function (e) { upload(e.dataTransfer.files); });
    }
    var cm = el.querySelector('[data-d-comment]');
    if (cm) {
      cm.addEventListener('keydown', function (e) {
        var menu = el.querySelector('.pm-mention');
        if (menu && (e.key === 'ArrowDown' || e.key === 'ArrowUp' || e.key === 'Enter' || e.key === 'Tab')) {
          var btns = Array.prototype.slice.call(menu.querySelectorAll('button'));
          var i = btns.findIndex(function (b) { return b.classList.contains('on'); });
          if (e.key === 'ArrowDown') { e.preventDefault(); btns.forEach(function (b) { b.classList.remove('on'); }); btns[(i + 1) % btns.length].classList.add('on'); return; }
          if (e.key === 'ArrowUp') { e.preventDefault(); btns.forEach(function (b) { b.classList.remove('on'); }); btns[(i - 1 + btns.length) % btns.length].classList.add('on'); return; }
          if ((e.key === 'Enter' || e.key === 'Tab') && i !== -1) { e.preventDefault(); btns[i].click(); return; }
        }
        if (e.key === 'Escape' && menu) { e.stopPropagation(); menu.remove(); return; }
        if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); sendComment(); }
      });
      cm.addEventListener('input', function () { mentionMenu(cm); });
    }
  }

  function mentionMenu(cm) {
    var old = el.querySelector('.pm-mention');
    if (old) old.remove();
    var before = cm.value.slice(0, cm.selectionStart);
    var m = before.match(/(^|\s)@([^\s@]{0,30})$/);
    if (!m) return;
    var q = m[2].toLowerCase();
    var people = D.data.people.map(function (id) { return PM.user(id); }).filter(function (u) { return u.name.toLowerCase().indexOf(q) !== -1; }).slice(0, 8);
    if (!people.length) return;
    var box = document.createElement('div');
    box.className = 'pm-mention';
    box.innerHTML = people.map(function (u, i) { return '<button type="button" data-mu="' + u.id + '" class="' + (i === 0 ? 'on' : '') + '">' + PM.avatar(u.id) + esc(u.name) + '</button>'; }).join('');
    cm.parentNode.appendChild(box);
    box.addEventListener('mousedown', function (e) { e.preventDefault(); });
    box.addEventListener('click', function (e) {
      var b = e.target.closest('[data-mu]');
      if (!b) return;
      var u = PM.user(parseInt(b.dataset.mu, 10));
      var start = before.length - m[2].length - 1;
      cm.value = cm.value.slice(0, start) + '@' + u.name + ' ' + cm.value.slice(cm.selectionStart);
      var pos = start + u.name.length + 2;
      cm.focus();
      cm.setSelectionRange(pos, pos);
      if (D.mentionIds.indexOf(u.id) === -1) D.mentionIds.push(u.id);
      box.remove();
    });
  }

  async function sendComment() {
    var cm = el.querySelector('[data-d-comment]');
    var body = cm.value.trim();
    if (!body) return;
    var mentions = D.mentionIds.filter(function (id) { return body.indexOf('@' + PM.user(id).name) !== -1; });
    var assign = el.querySelector('[data-d-assign]').value;
    var btn = el.querySelector('[data-d="comment-send"]');
    btn.disabled = true;
    var r = await PM.post('comments/create', { task_id: D.id, body: body, mention_ids: mentions.join(','), assigned_to: assign });
    btn.disabled = false;
    if (r.success) {
      D.mentionIds = [];
      await load(true);
      var db = el.querySelector('.db');
      db.scrollTop = db.scrollHeight;
    }
  }

  async function upload(files) {
    if (!files || !files.length) return;
    for (var i = 0; i < files.length; i++) {
      var f = files[i];
      if (f.size > 10 * 1024 * 1024) { PM.toast(f.name + ' is over 10 MB.'); continue; }
      var fd = new FormData();
      fd.append('task_id', D.id);
      fd.append('file', f);
      PM.toast('Uploading ' + f.name + '...');
      var r = await TR.api('/api/pm/attachments/upload', 'POST', fd);
      if (!r || !r.success) PM.toast((r && r.error) || 'Upload failed.');
    }
    load(true);
  }

  // ---------------- Clicks and changes ----------------
  async function onChange(e) {
    var t = e.target;
    if (t.dataset.dField) {
      syncAfter(await PM.post('tasks/update', { id: D.id, [t.dataset.dField]: t.value || '' }));
    } else if (t.dataset.dItem) {
      syncAfter(await PM.post('checklist-items/toggle', { id: t.dataset.dItem, done: t.checked ? 1 : 0 }));
    } else if (t.hasAttribute('data-d-file')) {
      upload(t.files);
    }
  }

  async function onClick(e) {
    var a = e.target.closest('[data-d]');
    if (!a) return;
    var act = a.dataset.d, id = parseInt(a.dataset.id, 10), t = D.data && D.data.task;
    switch (act) {
      case 'close': close(); break;
      case 'open-task': open(id); break;
      case 'watch':
        syncAfter(await PM.post('tasks/watch', { id: D.id, watch: D.data.is_watching ? 0 : 1 }));
        break;
      case 'menu': taskMenu(a); break;
      case 'status':
        PM.statusPicker(a, D.data.statuses, t.status_id, async function (sid) {
          syncAfter(await PM.post('tasks/update', { id: D.id, status_id: sid }));
          PM.refreshTree();
        });
        break;
      case 'priority':
        PM.priorityPicker(a, t.priority, async function (p) { syncAfter(await PM.post('tasks/update', { id: D.id, priority: p })); });
        break;
      case 'assignees':
        var timer = null;
        PM.peoplePicker(a, D.data.people, t.assignee_ids, function (ids) {
          clearTimeout(timer);
          timer = setTimeout(async function () {
            var r = await PM.post('tasks/assignees', { id: D.id, user_ids: ids.join(',') });
            if (r.success) { D.data.task.assignee_ids = r.assignee_ids; if (!document.querySelector('.pm-pop')) load(true); }
          }, 500);
        });
        break;
      case 'desc-edit':
        if (e.target.closest('a')) return;
        D.editingDesc = true;
        render();
        var ta = el.querySelector('[data-d-desc]');
        ta.focus();
        break;
      case 'desc-cancel': D.editingDesc = false; render(); break;
      case 'desc-save':
        var v = el.querySelector('[data-d-desc]').value;
        var r = await PM.post('tasks/update', { id: D.id, description: v });
        if (r.success) { D.editingDesc = false; load(true); }
        break;
      case 'sub-toggle':
        var s = D.data.subtasks.find(function (x) { return x.id === id; });
        var target = s.status_type === 'done'
          ? D.data.statuses.find(function (x) { return x.type === 'open'; }) || D.data.statuses[0]
          : D.data.statuses.find(function (x) { return x.type === 'done'; });
        if (!target) { PM.toast('This list has no Done status.'); return; }
        syncAfter(await PM.post('tasks/update', { id: id, status_id: target.id }));
        break;
      case 'cl-add':
        var name = await PM.prompt('New checklist', 'Checklist name', 'Checklist', 'Add checklist');
        if (name) syncAfter(await PM.post('checklists/save', { task_id: D.id, name: name }));
        break;
      case 'cl-del':
        if (await PM.confirm('Delete checklist', 'Delete this checklist and its items?', 'Delete')) syncAfter(await PM.post('checklists/delete', { id: id }));
        break;
      case 'item-del':
        e.preventDefault();
        syncAfter(await PM.post('checklist-items/delete', { id: id }));
        break;
      case 'att-del':
        if (await PM.confirm('Remove file', 'Remove this file from the task?', 'Remove')) syncAfter(await PM.post('attachments/delete', { id: id }));
        break;
      case 'tab': D.tab = a.dataset.tab; render(); break;
      case 'comment-send': sendComment(); break;
      case 'cm-del':
        if (await PM.confirm('Delete comment', 'Delete this comment?', 'Delete')) syncAfter(await PM.post('comments/delete', { id: id }));
        break;
      case 'cm-resolve':
        syncAfter(await PM.post('comments/resolve', { id: id, resolved: a.dataset.v }));
        break;
      case 'cm-edit':
        var c = D.comments.find(function (x) { return x.id === id; });
        var box = el.querySelector('[data-cid="' + id + '"] .b');
        box.innerHTML = '<textarea class="pm-ta" style="min-height:70px">' + esc(c.body) + '</textarea><div style="display:flex;gap:6px;justify-content:flex-end;margin-top:6px">' +
          '<button type="button" class="btn xs quiet" data-d="cm-cancel">Cancel</button><button type="button" class="btn xs primary" data-d="cm-save" data-id="' + id + '">Save</button></div>';
        box.querySelector('textarea').focus();
        break;
      case 'cm-cancel': render(); break;
      case 'cm-save':
        var body = el.querySelector('[data-cid="' + id + '"] textarea').value.trim();
        if (body) syncAfter(await PM.post('comments/update', { id: id, body: body }));
        break;
    }
  }

  function taskMenu(anchor) {
    var d = D.data, t = d.task;
    var items = [{ label: 'Copy link', fn: function () {
      var url = location.origin + ((window.APP_CONFIG && APP_CONFIG.basePath) || '') + '/#tasks:t' + t.id;
      if (navigator.clipboard) navigator.clipboard.writeText(url).then(function () { PM.toast('Link copied.'); });
      else PM.toast(url);
    } }];
    if (d.can_edit && !t.parent_id && !d.task.archived) {
      items.push({ label: 'Move to another list', fn: function () { moveTask(); } });
    }
    if (d.can_edit) {
      items.push('-');
      items.push(d.task.archived
        ? { label: 'Restore task', fn: async function () { syncAfter(await PM.post('tasks/archive', { id: t.id, archived: 0 })); PM.reloadTasks(); } }
        : { label: 'Archive task', danger: true, fn: async function () {
          if (!await PM.confirm('Archive task', 'Archive "' + t.title + '"' + (t.subtask_count ? ' and its subtasks' : '') + '? You can restore it from Archived.', 'Archive')) return;
          var r = await PM.post('tasks/archive', { id: t.id, archived: 1 });
          if (r.success) { PM.toast('Task archived.'); close(); if (PM.reloadTasks) PM.reloadTasks(); PM.refreshTree(); }
        } });
    }
    PM.menu(anchor, items);
  }

  function moveTask() {
    var opts = PM.tree.lists.filter(function (l) { return l.id !== D.data.task.list_id; }).map(function (l) {
      var sp = PM.space(l.space_id), f = l.folder_id ? PM.folder(l.folder_id) : null;
      return '<option value="' + l.id + '">' + esc([sp && sp.name, f && f.name, l.name].filter(Boolean).join(' / ')) + '</option>';
    }).join('');
    PM.modal({
      title: 'Move task',
      body: '<div class="field"><label>Move to list</label><select class="pm-select" id="pmMvList">' + opts + '</select></div>' +
        '<p class="pm-hint">Subtasks move with it. The status is matched by name; assignees who cannot see the new list are removed.</p>',
      okLabel: 'Move',
      onOk: async function (m) {
        var r = await PM.post('tasks/update', { id: D.id, list_id: m.querySelector('#pmMvList').value });
        if (!r.success) return false;
        PM.toast('Task moved.');
        await PM.reloadTasks();
        PM.refreshTree();
        load(true);
      }
    });
  }
})();
