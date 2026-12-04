// public/assets/js/pm-core.js - ThatRank Tasks: shared state, helpers, sidebar tree, My work, Inbox
// Needs window.TR (exposed by app.js): api, showToast, showScreen, getUser.
(function () {
  'use strict';

  var PM = window.PM = {
    tree: null,
    users: {},
    sel: null,              // {kind: 'list'|'everything', id}
    listMeta: null,         // {list, statuses, people, can_manage}
    tasks: [],
    view: 'list',
    filters: { q: '', assignee: '', showDone: true },
    selected: {},
    expandedParents: {},
    collapsed: {},
    lastSync: null,
    screen: null,
    inboxFilter: 'unread',
    myTab: 'home'
  };

  var LS = {
    get: function (k, d) { try { var v = localStorage.getItem('pm_' + k); return v === null ? d : JSON.parse(v); } catch (e) { return d; } },
    set: function (k, v) { try { localStorage.setItem('pm_' + k, JSON.stringify(v)); } catch (e) {} }
  };
  PM.LS = LS;
  PM.open = LS.get('open', {});

  // ---------------- Helpers ----------------
  PM.esc = function (s) {
    return String(s === null || s === undefined ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  };
  var esc = PM.esc;

  PM.toast = function (m) { if (window.TR && TR.showToast) TR.showToast(m); };

  PM.get = async function (path, params) {
    var qs = params ? '?' + new URLSearchParams(params).toString() : '';
    var r = await TR.api('/api/pm/' + path + qs);
    if (!r || !r.success) { PM.toast((r && r.error) || 'Something went wrong.'); }
    return r || { success: false };
  };
  PM.post = async function (path, data) {
    var r = await TR.api('/api/pm/' + path, 'POST', data || {});
    if (!r || !r.success) { PM.toast((r && r.error) || 'Something went wrong.'); }
    return r || { success: false };
  };

  PM.todayStr = function (offsetDays) {
    var d = new Date();
    if (offsetDays) d.setDate(d.getDate() + offsetDays);
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
  };
  var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  PM.fmtDate = function (s) {
    if (!s) return '';
    if (s === PM.todayStr()) return 'Today';
    if (s === PM.todayStr(1)) return 'Tomorrow';
    if (s === PM.todayStr(-1)) return 'Yesterday';
    var p = s.split('-');
    var out = parseInt(p[2], 10) + ' ' + MONTHS[parseInt(p[1], 10) - 1];
    if (p[0] !== String(new Date().getFullYear())) out += ' ' + p[0];
    return out;
  };
  PM.dueClass = function (t) {
    if (!t.due_date || t.status_type === 'done') return '';
    var today = PM.todayStr();
    if (t.due_date < today) return 'over';
    if (t.due_date === today) return 'today';
    return '';
  };
  PM.ago = function (dt) {
    if (!dt) return '';
    var d = new Date(dt.replace(' ', 'T'));
    var s = (Date.now() - d.getTime()) / 1000;
    if (s < 60) return 'just now';
    if (s < 3600) return Math.floor(s / 60) + 'm ago';
    if (s < 86400) return Math.floor(s / 3600) + 'h ago';
    if (s < 7 * 86400) return Math.floor(s / 86400) + 'd ago';
    return PM.fmtDate(dt.slice(0, 10));
  };
  PM.fmtSize = function (b) {
    if (b < 1024) return b + ' B';
    if (b < 1048576) return (b / 1024).toFixed(0) + ' KB';
    return (b / 1048576).toFixed(1) + ' MB';
  };

  PM.user = function (id) { return PM.users[id] || { id: id, name: 'Former member', avatar_initials: '?', avatar_color: '' }; };
  PM.avatar = function (id, cls) {
    var u = PM.user(id);
    var bg = u.avatar_color ? ' style="background:' + esc(u.avatar_color) + '"' : '';
    var ini = u.avatar_initials || (u.name || '?').split(' ').map(function (p) { return p[0]; }).join('').slice(0, 2).toUpperCase();
    return '<span class="avatar ' + (cls || 'sm') + '" title="' + esc(u.name) + '"' + bg + '>' + esc(ini) + '</span>';
  };
  PM.avatars = function (ids, max) {
    max = max || 3;
    if (!ids || !ids.length) return '';
    var h = '<span class="pm-avs">';
    ids.slice(0, max).forEach(function (id) { h += PM.avatar(id); });
    if (ids.length > max) h += '<span class="more">+' + (ids.length - max) + '</span>';
    return h + '</span>';
  };
  PM.prio = function (p) {
    p = parseInt(p, 10) || 0;
    if (!p) return '';
    var names = PM.tree ? PM.tree.priorities : ['None', 'Urgent', 'High', 'Normal', 'Low'];
    return '<span class="pm-prio p' + p + '"><svg class="i"><use href="#i-flag"/></svg>' + esc(names[p]) + '</span>';
  };
  PM.spill = function (name, color, extra) {
    return '<span class="pm-spill ' + (extra || '') + '" style="background:' + esc(color || '#94a3b8') + '">' + esc(name || 'No status') + '</span>';
  };

  // Safe Markdown-lite: escape first, then a few patterns
  PM.inline = function (s) {
    return s
      .replace(/`([^`]+)`/g, '<code>$1</code>')
      .replace(/\*\*([^*]+)\*\*/g, '<b>$1</b>')
      .replace(/(^|[\s(])_([^_]+)_(?=$|[\s.,!?)])/g, '$1<i>$2</i>')
      .replace(/(https?:\/\/[^\s<]+[^\s<.,;:!?)\]'"])/g, '<a href="$1" target="_blank" rel="noopener noreferrer">$1</a>');
  };
  PM.md = function (text) {
    if (!text) return '';
    var lines = esc(text).split(/\r?\n/);
    var out = '', inUl = false, inOl = false;
    function close() { if (inUl) { out += '</ul>'; inUl = false; } if (inOl) { out += '</ol>'; inOl = false; } }
    lines.forEach(function (ln) {
      var m;
      if ((m = ln.match(/^\s*[-*]\s+(.*)$/))) {
        if (!inUl) { close(); out += '<ul>'; inUl = true; }
        out += '<li>' + PM.inline(m[1]) + '</li>';
      } else if ((m = ln.match(/^\s*\d+[.)]\s+(.*)$/))) {
        if (!inOl) { close(); out += '<ol>'; inOl = true; }
        out += '<li>' + PM.inline(m[1]) + '</li>';
      } else if ((m = ln.match(/^#{1,3}\s+(.*)$/))) {
        close();
        out += '<h4>' + PM.inline(m[1]) + '</h4>';
      } else if (ln.trim() === '') {
        close();
        out += '<br>';
      } else {
        close();
        out += PM.inline(ln) + '<br>';
      }
    });
    close();
    return out.replace(/(<br>)+$/, '');
  };

  // ---------------- Popovers ----------------
  var openPop = null;
  PM.closePop = function () {
    if (openPop) { openPop.remove(); openPop = null; }
  };
  PM.pop = function (anchor, html, onClick, opts) {
    PM.closePop();
    var el = document.createElement('div');
    el.className = 'pm-pop';
    el.innerHTML = html;
    document.body.appendChild(el);
    var r = anchor.getBoundingClientRect();
    var w = el.offsetWidth, h = el.offsetHeight;
    var left = Math.min(r.left, window.innerWidth - w - 8);
    var top = r.bottom + 4;
    if (top + h > window.innerHeight - 8) top = Math.max(8, r.top - h - 4);
    el.style.left = Math.max(8, left) + 'px';
    el.style.top = top + 'px';
    el.addEventListener('click', function (e) {
      e.stopPropagation();
      if (onClick) onClick(e, el);
    });
    openPop = el;
    var f = el.querySelector('input.f');
    if (f) setTimeout(function () { f.focus(); }, 10);
    if (opts && opts.onInput && f) f.addEventListener('input', function () { opts.onInput(f.value, el); });
    return el;
  };
  // Capture phase: closes an open popover before the click that may open a new one runs
  document.addEventListener('click', function (e) {
    if (openPop && !openPop.contains(e.target)) PM.closePop();
  }, true);
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
      if (openPop) { PM.closePop(); return; }
      var m = document.querySelector('.pm-modal');
      if (m) { m.remove(); return; }
      if (PM.drawer && PM.drawer.isOpen()) PM.drawer.close();
    }
  });
  window.addEventListener('resize', PM.closePop);

  // Keyboard: Enter or Space activates rows and tree items that act as buttons
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Enter' && e.key !== ' ') return;
    var t = e.target;
    if (!t || t.tagName === 'BUTTON' || t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.tagName === 'SELECT') return;
    if (t.getAttribute('role') === 'button' && t.closest('#pmTasksRoot, #pmMyRoot, #pmInboxRoot')) {
      e.preventDefault();
      t.click();
    }
  });

  PM.menu = function (anchor, items) {
    var h = '';
    items.forEach(function (it, i) {
      if (it === '-') { h += '<div class="sep"></div>'; return; }
      h += '<button type="button" class="opt' + (it.danger ? ' danger' : '') + '" data-i="' + i + '">' + esc(it.label) + '</button>';
    });
    PM.pop(anchor, h, function (e) {
      var b = e.target.closest('[data-i]');
      if (!b) return;
      PM.closePop();
      items[parseInt(b.dataset.i, 10)].fn();
    });
  };

  PM.statusPicker = function (anchor, statuses, currentId, cb) {
    var h = '';
    statuses.forEach(function (s) {
      h += '<button type="button" class="opt' + (s.id === currentId ? ' on' : '') + '" data-id="' + s.id + '"><span class="sw" style="background:' + esc(s.color) + '"></span>' + esc(s.name) + (s.id === currentId ? '<span class="ck">&#10003;</span>' : '') + '</button>';
    });
    PM.pop(anchor, h, function (e) {
      var b = e.target.closest('[data-id]');
      if (!b) return;
      PM.closePop();
      cb(parseInt(b.dataset.id, 10));
    });
  };

  PM.priorityPicker = function (anchor, current, cb) {
    var names = PM.tree.priorities;
    var h = '';
    [1, 2, 3, 4, 0].forEach(function (p) {
      h += '<button type="button" class="opt' + (p === current ? ' on' : '') + '" data-p="' + p + '">' + (p ? PM.prio(p) : '<span style="color:var(--muted)">No priority</span>') + '</button>';
    });
    PM.pop(anchor, h, function (e) {
      var b = e.target.closest('[data-p]');
      if (!b) return;
      PM.closePop();
      cb(parseInt(b.dataset.p, 10));
    });
  };

  PM.datePicker = function (anchor, current, cb) {
    var h = '<input class="f" type="date" value="' + esc(current || '') + '">' +
      '<button type="button" class="opt" data-d="' + PM.todayStr() + '">Today</button>' +
      '<button type="button" class="opt" data-d="' + PM.todayStr(1) + '">Tomorrow</button>' +
      '<button type="button" class="opt" data-d="' + PM.todayStr(7) + '">In a week</button>' +
      '<div class="sep"></div><button type="button" class="opt" data-d="">Clear date</button>';
    var el = PM.pop(anchor, h, function (e) {
      var b = e.target.closest('[data-d]');
      if (!b) return;
      PM.closePop();
      cb(b.dataset.d || null);
    });
    el.querySelector('input').addEventListener('change', function () {
      var v = this.value;
      PM.closePop();
      cb(v || null);
    });
  };

  // Multi-select people picker; cb(newIds) runs on every change
  PM.peoplePicker = function (anchor, allowedIds, selectedIds, cb, opts) {
    opts = opts || {};
    var sel = selectedIds.slice();
    var people = allowedIds.map(function (id) { return PM.user(id); }).sort(function (a, b) { return a.name.localeCompare(b.name); });
    function rows(q) {
      q = (q || '').toLowerCase();
      var h = '';
      people.forEach(function (u) {
        if (q && u.name.toLowerCase().indexOf(q) === -1) return;
        var on = sel.indexOf(u.id) !== -1;
        h += '<button type="button" class="opt' + (on ? ' on' : '') + '" data-u="' + u.id + '">' + PM.avatar(u.id) + esc(u.name) + (on ? '<span class="ck">&#10003;</span>' : '') + '</button>';
      });
      return h || '<div style="padding:8px;color:var(--faint);font-size:12.5px">Nobody found</div>';
    }
    var el = PM.pop(anchor, '<input class="f" placeholder="Search people"><div class="rows">' + rows('') + '</div>', function (e) {
      var b = e.target.closest('[data-u]');
      if (!b) return;
      var id = parseInt(b.dataset.u, 10);
      if (opts.single) {
        PM.closePop();
        cb(id);
        return;
      }
      var i = sel.indexOf(id);
      if (i === -1) sel.push(id); else sel.splice(i, 1);
      el.querySelector('.rows').innerHTML = rows(el.querySelector('input.f').value);
      cb(sel.slice());
    }, { onInput: function (v, el2) { el2.querySelector('.rows').innerHTML = rows(v); } });
  };

  // ---------------- Modals ----------------
  PM.modal = function (o) {
    var wrap = document.createElement('div');
    wrap.className = 'modal-overlay pm-modal';
    wrap.innerHTML = '<div class="modal-card" role="dialog" aria-modal="true" aria-label="' + esc(o.title) + '">' +
      '<div class="m-hd"><h3>' + esc(o.title) + '</h3><button type="button" class="btn xs quiet" data-x aria-label="Close">&times;</button></div>' +
      '<div class="m-bd">' + o.body + '</div>' +
      '<div class="m-ft">' + (o.extraLeft || '') + '<span style="flex:1"></span><button type="button" class="btn quiet" data-x>' + esc(o.cancelLabel || 'Cancel') + '</button>' +
      (o.okLabel === false ? '' : '<button type="button" class="btn ' + (o.danger ? '' : 'primary') + '" data-ok' + (o.danger ? ' style="background:var(--crit);border-color:var(--crit);color:#fff"' : '') + '>' + esc(o.okLabel || 'Save') + '</button>') +
      '</div></div>';
    document.body.appendChild(wrap);
    if (o.wide) wrap.querySelector('.modal-card').style.maxWidth = '720px';
    wrap.addEventListener('click', async function (e) {
      if (e.target === wrap || e.target.closest('[data-x]')) { wrap.remove(); if (o.onCancel) o.onCancel(); return; }
      var ok = e.target.closest('[data-ok]');
      if (ok && o.onOk) {
        ok.disabled = true;
        var keep = await o.onOk(wrap);
        ok.disabled = false;
        if (keep !== false) wrap.remove();
      }
    });
    wrap.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' && e.target.tagName === 'INPUT' && e.target.type !== 'checkbox' && o.onOk) {
        e.preventDefault();
        var ok = wrap.querySelector('[data-ok]');
        if (ok) ok.click();
      }
    });
    if (o.onOpen) o.onOpen(wrap);
    var first = wrap.querySelector('input[type=text],textarea');
    if (first) setTimeout(function () { first.focus(); first.select && first.select(); }, 20);
    return wrap;
  };

  PM.confirm = function (title, text, okLabel, danger) {
    return new Promise(function (resolve) {
      PM.modal({
        title: title,
        body: '<p style="font-size:13.5px;color:var(--fg-2)">' + esc(text) + '</p>',
        okLabel: okLabel || 'Confirm',
        danger: danger !== false,
        onOk: function () { resolve(true); },
        onCancel: function () { resolve(false); }
      });
    });
  };

  PM.prompt = function (title, label, value, okLabel) {
    return new Promise(function (resolve) {
      PM.modal({
        title: title,
        body: '<div class="field"><label>' + esc(label) + '</label><input type="text" maxlength="120" value="' + esc(value || '') + '"></div>',
        okLabel: okLabel || 'Save',
        onOk: function (m) {
          var v = m.querySelector('input').value.trim();
          if (!v) { PM.toast('Please type a name.'); return false; }
          resolve(v);
        },
        onCancel: function () { resolve(null); }
      });
    });
  };

  // ---------------- Tree data ----------------
  PM.loadTree = async function () {
    var r = await PM.get('tree');
    if (!r.success) return false;
    PM.tree = r;
    PM.users = {};
    r.users.forEach(function (u) { PM.users[u.id] = u; });
    return true;
  };
  PM.space = function (id) { return (PM.tree.spaces || []).find(function (s) { return s.id === id; }); };
  PM.folder = function (id) { return (PM.tree.folders || []).find(function (f) { return f.id === id; }); };
  PM.list = function (id) { return (PM.tree.lists || []).find(function (l) { return l.id === id; }); };

  // ---------------- Tasks screen shell ----------------
  function root() { return document.getElementById('pmTasksRoot'); }

  PM.renderShell = function () {
    var el = root();
    if (!el || el.dataset.ready) return;
    el.dataset.ready = '1';
    el.innerHTML = '<div class="pm-layout">' +
      '<aside class="pm-tree" id="pmTree" aria-label="Spaces"></aside>' +
      '<section class="pm-main" id="pmMain"></section></div>';
    el.addEventListener('click', onShellClick);
  };

  PM.renderTree = function () {
    var t = PM.tree;
    var box = document.getElementById('pmTree');
    if (!box || !t) return;
    var q = (PM.treeQuery || '').toLowerCase();
    var h = '<div class="hd"><b>Spaces</b>' +
      '<button type="button" class="btn xs quiet pm-treebtn" data-act="tree-close" aria-label="Close"><svg class="i"><use href="#i-x"/></svg></button></div>' +
      '<label class="find"><svg class="i" style="width:15px;height:15px;color:var(--faint)"><use href="#i-search"/></svg><input id="pmTreeFind" placeholder="Find a list" value="' + esc(PM.treeQuery || '') + '"></label>' +
      '<div class="body">' +
      '<button type="button" class="pm-node' + (PM.sel && PM.sel.kind === 'everything' ? ' on' : '') + '" data-act="everything"><svg class="i"><use href="#i-target"/></svg><span class="nm">Everything</span></button>';

    function listNode(l, indent) {
      if (q && l.name.toLowerCase().indexOf(q) === -1) return '';
      var on = PM.sel && PM.sel.kind === 'list' && PM.sel.id === l.id;
      var sp = PM.space(l.space_id);
      return '<div class="pm-node ' + indent + (on ? ' on' : '') + '" role="button" tabindex="0" data-act="list" data-id="' + l.id + '">' +
        '<svg class="i"><use href="#i-list"/></svg><span class="nm">' + esc(l.name) + '</span>' +
        (l.is_private ? '<svg class="i" style="width:13px;height:13px;color:var(--faint)"><use href="#i-lock"/></svg>' : '') +
        (l.open_count ? '<span class="ct">' + l.open_count + '</span>' : '') +
        (sp && sp.can_manage ? '<button type="button" class="kb" data-act="list-menu" data-id="' + l.id + '" aria-label="List options"><svg class="i"><use href="#i-more"/></svg></button>' : '') +
        '</div>';
    }

    (t.spaces || []).forEach(function (s) {
      var sOpen = q ? true : PM.open['s' + s.id] !== false;
      var inner = '';
      (t.folders || []).filter(function (f) { return f.space_id === s.id; }).forEach(function (f) {
        var lists = (t.lists || []).filter(function (l) { return l.folder_id === f.id; });
        var lh = lists.map(function (l) { return listNode(l, 'pm-indent-2'); }).join('');
        if (q && !lh && f.name.toLowerCase().indexOf(q) === -1) return;
        var fOpen = q ? true : PM.open['f' + f.id] === true;
        inner += '<div class="pm-node pm-indent-1' + (fOpen ? ' open' : '') + '" role="button" tabindex="0" data-act="toggle" data-key="f' + f.id + '">' +
          '<svg class="i tw"><use href="#i-chev"/></svg><svg class="i"><use href="#i-folder"/></svg><span class="nm">' + esc(f.name) + '</span>' +
          (s.can_manage ? '<button type="button" class="kb" data-act="folder-menu" data-id="' + f.id + '" aria-label="Folder options"><svg class="i"><use href="#i-more"/></svg></button>' : '') +
          '</div>' + (fOpen ? lh || '<div class="pm-node pm-indent-2" style="color:var(--faint);cursor:default">No lists yet</div>' : '');
      });
      (t.lists || []).filter(function (l) { return l.space_id === s.id && !l.folder_id; }).forEach(function (l) {
        inner += listNode(l, 'pm-indent-1');
      });
      if (q && !inner && s.name.toLowerCase().indexOf(q) === -1) return;
      h += '<div class="pm-node space' + (sOpen ? ' open' : '') + '" role="button" tabindex="0" data-act="toggle" data-key="s' + s.id + '">' +
        '<svg class="i tw"><use href="#i-chev"/></svg><span class="dot" style="background:' + esc(s.color) + '"></span><span class="nm">' + esc(s.name) + '</span>' +
        (s.is_private ? '<svg class="i" style="width:13px;height:13px;color:var(--faint)" aria-label="Members only"><use href="#i-lock"/></svg>' : '') +
        '<button type="button" class="kb" data-act="space-menu" data-id="' + s.id + '" aria-label="Space options"><svg class="i"><use href="#i-more"/></svg></button></div>' +
        (sOpen ? inner || '<div class="pm-node pm-indent-1" style="color:var(--faint);cursor:default">Empty space</div>' : '');
    });
    if (!(t.spaces || []).length) {
      h += '<div style="padding:16px 10px;font-size:12.5px;color:var(--muted)">' + (t.can_create_space ? 'No spaces yet. Create your first one below.' : 'You are not in any space yet. Ask a manager to add you.') + '</div>';
    }
    h += '</div><div class="ft" style="display:flex;gap:6px;flex-wrap:wrap">' +
      (t.can_create_space ? '<button type="button" class="btn sm primary" data-act="new-space"><svg class="i" style="width:15px;height:15px"><use href="#i-plus"/></svg>New space</button>' : '') +
      '<button type="button" class="btn sm quiet" data-act="archived"><svg class="i" style="width:15px;height:15px"><use href="#i-archive"/></svg>Archived</button></div>';
    box.innerHTML = h;
    var find = document.getElementById('pmTreeFind');
    find.addEventListener('input', function () {
      PM.treeQuery = this.value;
      var pos = this.selectionStart;
      PM.renderTree();
      var f2 = document.getElementById('pmTreeFind');
      f2.focus();
      f2.setSelectionRange(pos, pos);
    });
  };

  function onShellClick(e) {
    var a = e.target.closest('[data-act]');
    if (!a || !root().contains(a)) return;
    var act = a.dataset.act;
    var id = parseInt(a.dataset.id, 10);
    if (act !== 'toggle' && a.classList.contains('pm-node')) closeTreeMobile();
    switch (act) {
      case 'toggle':
        if (e.target.closest('.kb')) return;
        var k = a.dataset.key;
        var def = k[0] === 's';
        var cur = PM.open[k] === undefined ? def : PM.open[k];
        PM.open[k] = !cur;
        LS.set('open', PM.open);
        PM.renderTree();
        break;
      case 'list':
        if (e.target.closest('.kb')) return;
        PM.selectList(id);
        break;
      case 'everything': PM.selectEverything(); break;
      case 'space-menu': e.stopPropagation(); spaceMenu(a, id); break;
      case 'folder-menu': e.stopPropagation(); folderMenu(a, id); break;
      case 'list-menu': e.stopPropagation(); listMenu(a, id); break;
      case 'new-space': PM.editSpace(null); break;
      case 'archived': PM.showArchived(); break;
      case 'tree-open': document.getElementById('pmTree').classList.add('show'); break;
      case 'tree-close': closeTreeMobile(); break;
      default:
        if (PM.views && PM.views.onClick) PM.views.onClick(e, a, act);
    }
  }
  function closeTreeMobile() {
    var t = document.getElementById('pmTree');
    if (t) t.classList.remove('show');
  }

  function spaceMenu(anchor, id) {
    var s = PM.space(id);
    var items = [];
    if (s.can_manage) {
      items.push({ label: 'New folder', fn: function () { PM.newFolder(id); } });
      items.push({ label: 'New list', fn: function () { PM.editList(null, id, null); } });
      items.push('-');
      items.push({ label: 'Members', fn: function () { PM.editMembers(id); } });
      items.push({ label: 'Edit space', fn: function () { PM.editSpace(s); } });
    } else {
      items.push({ label: 'Members', fn: function () { PM.editMembers(id); } });
    }
    if (PM.tree.me.role === 'admin') {
      items.push('-');
      items.push({ label: 'Archive space', danger: true, fn: async function () {
        if (!await PM.confirm('Archive space', 'Archive "' + s.name + '"? It disappears for everyone until an admin restores it.', 'Archive')) return;
        var r = await PM.post('spaces/archive', { id: id, archived: 1 });
        if (r.success) { PM.toast('Space archived.'); await PM.refreshTree(); PM.selectEverything(); }
      } });
    }
    PM.menu(anchor, items);
  }
  function folderMenu(anchor, id) {
    var f = PM.folder(id);
    PM.menu(anchor, [
      { label: 'New list in folder', fn: function () { PM.editList(null, f.space_id, id); } },
      { label: 'Rename folder', fn: async function () {
        var v = await PM.prompt('Rename folder', 'Folder name', f.name);
        if (!v) return;
        var r = await PM.post('folders/save', { id: id, name: v });
        if (r.success) PM.refreshTree();
      } },
      '-',
      { label: 'Archive folder', danger: true, fn: async function () {
        if (!await PM.confirm('Archive folder', 'Archive "' + f.name + '" and its lists? Space managers can restore it from Archived.', 'Archive')) return;
        var r = await PM.post('folders/archive', { id: id, archived: 1 });
        if (r.success) { PM.toast('Folder archived.'); PM.refreshTree(); }
      } }
    ]);
  }
  function listMenu(anchor, id) {
    var l = PM.list(id);
    PM.menu(anchor, [
      { label: 'Edit list', fn: function () { PM.editList(l, l.space_id, l.folder_id); } },
      { label: 'Edit statuses', fn: function () { PM.editStatuses(id); } },
      '-',
      { label: 'Archive list', danger: true, fn: async function () {
        if (!await PM.confirm('Archive list', 'Archive "' + l.name + '"? Space managers can restore it from Archived.', 'Archive')) return;
        var r = await PM.post('lists/archive', { id: id, archived: 1 });
        if (r.success) {
          PM.toast('List archived.');
          await PM.refreshTree();
          if (PM.sel && PM.sel.id === id) PM.selectEverything();
        }
      } }
    ]);
  }
  PM.listMenu = listMenu;

  PM.refreshTree = async function () {
    await PM.loadTree();
    PM.renderTree();
  };

  // ---------------- Space, folder, list, member and status editors ----------------
  var COLORS = ['#2b56f0', '#157f3f', '#b4600a', '#c02626', '#7c3aed', '#0891b2', '#db2777', '#475569'];
  PM.editSpace = function (s) {
    var color = s ? s.color : COLORS[0];
    var priv = s ? s.is_private : true;
    PM.modal({
      title: s ? 'Edit space' : 'New space',
      body: '<div class="field"><label>Space name</label><input type="text" id="pmSpName" maxlength="120" placeholder="e.g. SEO & DM" value="' + esc(s ? s.name : '') + '"></div>' +
        '<div class="field"><label>Colour</label><div class="pm-swatches">' + COLORS.map(function (c) {
          return '<button type="button" data-c="' + c + '" class="' + (c === color ? 'on' : '') + '" style="background:' + c + '" aria-label="Colour ' + c + '"></button>';
        }).join('') + '</div></div>' +
        '<div class="field"><label>Description (optional)</label><input type="text" id="pmSpDesc" maxlength="500" value="' + esc(s && s.description ? s.description : '') + '"></div>' +
        '<div class="field"><label>Who can see it</label><div class="pm-radio">' +
        '<label><input type="radio" name="pmPriv" value="1"' + (priv ? ' checked' : '') + '><span>Only members<small>You choose the members after saving.</small></span></label>' +
        '<label><input type="radio" name="pmPriv" value="0"' + (!priv ? ' checked' : '') + '><span>Everyone in the company<small>Every active employee can open it.</small></span></label>' +
        '</div></div>',
      okLabel: s ? 'Save' : 'Create space',
      onOpen: function (m) {
        m.querySelector('.pm-swatches').addEventListener('click', function (e) {
          var b = e.target.closest('[data-c]');
          if (!b) return;
          color = b.dataset.c;
          m.querySelectorAll('.pm-swatches button').forEach(function (x) { x.classList.toggle('on', x === b); });
        });
      },
      onOk: async function (m) {
        var name = m.querySelector('#pmSpName').value.trim();
        if (!name) { PM.toast('Give the space a name.'); return false; }
        var r = await PM.post('spaces/save', {
          id: s ? s.id : 0, name: name, color: color,
          description: m.querySelector('#pmSpDesc').value.trim(),
          is_private: m.querySelector('input[name=pmPriv]:checked').value
        });
        if (!r.success) return false;
        await PM.refreshTree();
        if (!s && m.querySelector('input[name=pmPriv]:checked').value === '1') {
          setTimeout(function () { PM.editMembers(r.id); }, 50);
        }
      }
    });
  };

  PM.newFolder = async function (spaceId) {
    var v = await PM.prompt('New folder', 'Folder name (usually the client)', '', 'Create folder');
    if (!v) return;
    var r = await PM.post('folders/save', { space_id: spaceId, name: v });
    if (r.success) {
      PM.open['f' + r.id] = true;
      LS.set('open', PM.open);
      PM.refreshTree();
    }
  };

  PM.editList = function (l, spaceId, folderId) {
    var folders = PM.tree.folders.filter(function (f) { return f.space_id === spaceId; });
    var otherLists = PM.tree.lists.filter(function (x) { return !l || x.id !== l.id; });
    var spaceUsers = PM.tree.users.map(function (u) { return u.id; });
    var members = [];
    var body = '<div class="field"><label>List name</label><input type="text" id="pmLsName" maxlength="120" placeholder="e.g. SEO, SMM, Off Page" value="' + esc(l ? l.name : '') + '"></div>';
    if (!l) {
      body += '<div class="field"><label>Folder</label><select id="pmLsFolder" class="pm-select"><option value="">No folder (directly in the space)</option>' +
        folders.map(function (f) { return '<option value="' + f.id + '"' + (f.id === folderId ? ' selected' : '') + '>' + esc(f.name) + '</option>'; }).join('') + '</select></div>' +
        '<div class="field"><label>Statuses</label><select id="pmLsCopy" class="pm-select"><option value="">Default: To do, In progress, Review, Done</option>' +
        otherLists.map(function (x) { return '<option value="' + x.id + '">Same as ' + esc(x.name) + '</option>'; }).join('') + '</select></div>';
    }
    body += '<div class="field"><label style="display:flex;gap:8px;align-items:center"><input type="checkbox" id="pmLsPriv"' + (l && l.is_private ? ' checked' : '') + '> Private list (only chosen people and space managers)</label></div>' +
      '<div class="field" id="pmLsMembersWrap"' + (l && l.is_private ? '' : ' hidden') + '><label>People on this list</label><div class="pm-people" id="pmLsMembers"></div></div>';
    PM.modal({
      title: l ? 'Edit list' : 'New list',
      body: body,
      okLabel: l ? 'Save' : 'Create list',
      onOpen: async function (m) {
        if (l && l.is_private) {
          var info = await PM.get('lists/get', { id: l.id });
          if (info.success) members = info.members;
        }
        var box = m.querySelector('#pmLsMembers');
        box.innerHTML = spaceUsers.map(function (id) {
          var u = PM.user(id);
          return '<label class="pr"><input type="checkbox" value="' + id + '"' + (members.indexOf(id) !== -1 ? ' checked' : '') + '>' + PM.avatar(id) + '<span>' + esc(u.name) + '</span></label>';
        }).join('');
        m.querySelector('#pmLsPriv').addEventListener('change', function () {
          m.querySelector('#pmLsMembersWrap').hidden = !this.checked;
        });
      },
      onOk: async function (m) {
        var name = m.querySelector('#pmLsName').value.trim();
        if (!name) { PM.toast('Give the list a name.'); return false; }
        var priv = m.querySelector('#pmLsPriv').checked;
        var ids = Array.prototype.map.call(m.querySelectorAll('#pmLsMembers input:checked'), function (x) { return x.value; });
        var data = { id: l ? l.id : 0, space_id: spaceId, name: name, is_private: priv ? 1 : 0, member_ids: ids.join(',') };
        if (!l) {
          data.folder_id = m.querySelector('#pmLsFolder').value;
          data.copy_statuses_from = m.querySelector('#pmLsCopy').value;
        }
        var r = await PM.post('lists/save', data);
        if (!r.success) return false;
        if (data.folder_id) { PM.open['f' + data.folder_id] = true; LS.set('open', PM.open); }
        await PM.refreshTree();
        PM.selectList(r.id);
      }
    });
  };

  PM.editMembers = async function (spaceId) {
    var s = PM.space(spaceId);
    var r = await PM.get('spaces/members', { space_id: spaceId });
    if (!r.success) return;
    var roles = {};
    r.members.forEach(function (m) { roles[m.user_id] = m.role; });
    var canManage = r.can_manage;
    var rows = PM.tree.users.map(function (u) {
      var role = roles[u.id] || '';
      return '<div class="pr">' + PM.avatar(u.id) + '<span>' + esc(u.name) + '<br><small style="color:var(--muted)">' + esc(u.job_title || u.role) + '</small></span>' +
        '<select data-u="' + u.id + '" class="pm-select"' + (canManage ? '' : ' disabled') + '>' +
        '<option value="">Not a member</option><option value="member"' + (role === 'member' ? ' selected' : '') + '>Member</option>' +
        '<option value="manager"' + (role === 'manager' ? ' selected' : '') + '>Space manager</option></select></div>';
    }).join('');
    PM.modal({
      title: 'Members of ' + s.name,
      body: (s.is_private ? '' : '<p class="pm-hint" style="margin-bottom:10px">This space is open to everyone. Members listed here only matter for manager rights.</p>') +
        '<p class="pm-hint" style="margin-bottom:10px">Space managers create folders, lists and statuses, and can edit every task in the space. Admins always have full access.</p>' +
        '<div class="pm-people">' + rows + '</div>',
      okLabel: canManage ? 'Save members' : false,
      cancelLabel: canManage ? 'Cancel' : 'Close',
      onOk: async function (m) {
        var list = [];
        m.querySelectorAll('select[data-u]').forEach(function (sel) {
          if (sel.value) list.push({ user_id: parseInt(sel.dataset.u, 10), role: sel.value });
        });
        var res = await PM.post('spaces/members/save', { space_id: spaceId, members: JSON.stringify(list) });
        if (!res.success) return false;
        PM.toast('Members saved.');
        PM.refreshTree();
      }
    });
  };

  PM.editStatuses = async function (listId) {
    var info = await PM.get('lists/get', { id: listId });
    if (!info.success) return;
    var rows = info.statuses.map(function (s) { return { id: s.id, name: s.name, color: s.color, type: s.type }; });
    function rowHtml(s, i) {
      return '<div class="pm-strow" data-i="' + i + '"><span class="hdl" title="Drag to reorder">&#8942;&#8942;</span>' +
        '<input type="color" value="' + esc(s.color) + '"><input type="text" maxlength="60" value="' + esc(s.name) + '">' +
        '<select><option value="open"' + (s.type === 'open' ? ' selected' : '') + '>Not started</option><option value="active"' + (s.type === 'active' ? ' selected' : '') + '>In progress</option><option value="done"' + (s.type === 'done' ? ' selected' : '') + '>Done</option></select>' +
        '<button type="button" class="btn xs quiet" data-del aria-label="Remove status"><svg class="i" style="width:15px;height:15px"><use href="#i-x"/></svg></button></div>';
    }
    PM.modal({
      title: 'Statuses of ' + info.list.name,
      body: '<p class="pm-hint" style="margin-bottom:10px">Tasks in a removed status move to the first "Not started" status. "Done" statuses mark tasks complete.</p>' +
        '<div id="pmStRows">' + rows.map(rowHtml).join('') + '</div>' +
        '<button type="button" class="btn sm" id="pmStAdd" style="margin-top:8px"><svg class="i" style="width:15px;height:15px"><use href="#i-plus"/></svg>Add status</button>',
      okLabel: 'Save statuses',
      onOpen: function (m) {
        var box = m.querySelector('#pmStRows');
        if (window.Sortable) Sortable.create(box, { handle: '.hdl', animation: 120 });
        m.querySelector('#pmStAdd').addEventListener('click', function () {
          var div = document.createElement('div');
          div.innerHTML = rowHtml({ id: 0, name: '', color: '#64748b', type: 'active' }, -1);
          box.appendChild(div.firstChild);
          box.lastChild.querySelector('input[type=text]').focus();
        });
        box.addEventListener('click', function (e) {
          if (e.target.closest('[data-del]')) e.target.closest('.pm-strow').remove();
        });
      },
      onOk: async function (m) {
        var out = [];
        m.querySelectorAll('#pmStRows .pm-strow').forEach(function (row) {
          var i = parseInt(row.dataset.i, 10);
          out.push({
            id: i >= 0 ? rows[i].id : 0,
            name: row.querySelector('input[type=text]').value.trim(),
            color: row.querySelector('input[type=color]').value,
            type: row.querySelector('select').value
          });
        });
        out = out.filter(function (x) { return x.name; });
        if (!out.length) { PM.toast('Keep at least one status.'); return false; }
        var r = await PM.post('statuses/save', { list_id: listId, statuses: JSON.stringify(out) });
        if (!r.success) return false;
        PM.toast('Statuses saved.');
        if (PM.sel && PM.sel.kind === 'list' && PM.sel.id === listId) PM.selectList(listId);
      }
    });
  };

  PM.showArchived = async function () {
    var r = await PM.get('archived');
    if (!r.success) return;
    var h = '';
    function sec(title, items, kind, labelFn) {
      if (!items.length) return;
      h += '<div class="sec" style="margin-top:8px"><h2 style="font-size:13.5px">' + esc(title) + '</h2></div><div class="pm-people" style="margin-bottom:12px">';
      items.forEach(function (it) {
        h += '<div class="pr"><span>' + labelFn(it) + '</span><button type="button" class="btn xs" data-restore="' + kind + '" data-id="' + it.id + '">Restore</button>' +
          (kind === 'space' ? '<button type="button" class="btn xs quiet" style="color:var(--crit)" data-purge="' + it.id + '">Delete forever</button>' : '') + '</div>';
      });
      h += '</div>';
    }
    sec('Spaces', r.spaces, 'space', function (x) { return esc(x.name); });
    sec('Folders', r.folders, 'folder', function (x) { return esc(x.name) + ' <small style="color:var(--muted)">in ' + esc(x.space_name) + '</small>'; });
    sec('Lists', r.lists, 'list', function (x) { return esc(x.name) + ' <small style="color:var(--muted)">in ' + esc(x.space_name) + '</small>'; });
    sec('Tasks', r.tasks, 'task', function (x) { return esc(x.title) + ' <small style="color:var(--muted)">' + esc(x.list_name) + '</small>'; });
    if (!h) h = '<p class="pm-hint">Nothing archived that you can restore.</p>';
    var m = PM.modal({ title: 'Archived', body: h, okLabel: false, cancelLabel: 'Close', wide: true });
    m.addEventListener('click', async function (e) {
      var b = e.target.closest('[data-restore]');
      var p = e.target.closest('[data-purge]');
      if (b) {
        var kind = b.dataset.restore, id = b.dataset.id;
        var path = { space: 'spaces/archive', folder: 'folders/archive', list: 'lists/archive', task: 'tasks/archive' }[kind];
        var res = await PM.post(path, { id: id, archived: 0 });
        if (res.success) { b.closest('.pr').remove(); PM.toast('Restored.'); PM.refreshTree(); if (PM.reloadTasks) PM.reloadTasks(); }
      } else if (p) {
        if (!await PM.confirm('Delete space forever', 'This deletes the space with every folder, list, task, comment and file in it. It cannot be undone.', 'Delete forever')) return;
        var res2 = await PM.post('spaces/delete', { id: p.dataset.id });
        if (res2.success) { p.closest('.pr').remove(); PM.toast('Space deleted.'); }
      }
    });
  };

  // ---------------- Selecting a list ----------------
  PM.selectList = async function (id) {
    var info = await PM.get('lists/get', { id: id });
    if (!info.success) { PM.selectEverything(); return; }
    PM.sel = { kind: 'list', id: id };
    PM.listMeta = info;
    PM.selected = {};
    PM.view = LS.get('view_' + id, 'list');
    LS.set('last', 'l' + id);
    var sp = PM.open['s' + info.list.space_id];
    if (sp === false) { PM.open['s' + info.list.space_id] = true; }
    if (info.list.folder_id) PM.open['f' + info.list.folder_id] = true;
    LS.set('open', PM.open);
    history.replaceState(null, '', '#tasks:l' + id);
    PM.renderTree();
    await PM.reloadTasks();
  };

  PM.selectEverything = async function () {
    PM.sel = { kind: 'everything' };
    PM.listMeta = null;
    PM.selected = {};
    PM.view = 'list';
    LS.set('last', 'e');
    history.replaceState(null, '', '#tasks:e');
    PM.renderTree();
    await PM.reloadTasks();
  };

  PM.reloadTasks = async function () {
    if (!PM.sel) return;
    var params = PM.sel.kind === 'list' ? { list_id: PM.sel.id } : { scope: 'everything', include_done: 0 };
    var r = await PM.get('tasks', params);
    if (!r.success) return;
    PM.tasks = r.tasks;
    PM.lastSync = r.server_time;
    if (PM.views) PM.views.render();
  };

  // ---------------- Live refresh (every 20 seconds) ----------------
  PM.poll = async function () {
    if (!PM.sel || !PM.lastSync || document.visibilityState !== 'visible') return;
    if (PM.screen !== 'tasks') return;
    var params = PM.sel.kind === 'list' ? { list_id: PM.sel.id } : { scope: 'everything' };
    params.since = PM.lastSync;
    var r = await TR.api('/api/pm/tasks/changes?' + new URLSearchParams(params).toString());
    if (!r || !r.success) return;
    PM.lastSync = r.server_time;
    if (!r.tasks.length) return;
    PM.mergeRows(r.tasks);
    var main = document.getElementById('pmMain');
    var busy = document.activeElement && main && main.contains(document.activeElement) && /INPUT|TEXTAREA|SELECT/.test(document.activeElement.tagName);
    if (!busy && PM.views && !PM.views.dragging) PM.views.render();
    if (PM.drawer && PM.drawer.isOpen()) {
      var open = PM.drawer.taskId();
      if (r.tasks.some(function (t) { return t.id === open || t.parent_id === open; })) PM.drawer.refreshIfIdle();
    }
  };
  PM.mergeRows = function (rows) {
    rows.forEach(function (row) {
      var i = PM.tasks.findIndex(function (t) { return t.id === row.id; });
      var gone = !!row.archived_at || (PM.sel.kind === 'list' && row.list_id !== PM.sel.id) ||
        (PM.sel.kind === 'everything' && row.status_type === 'done');
      if (gone) { if (i !== -1) PM.tasks.splice(i, 1); return; }
      if (i === -1) PM.tasks.push(row); else PM.tasks[i] = row;
    });
  };
  PM.upsert = function (row) {
    if (!row) return;
    PM.mergeRows([row]);
  };
  setInterval(PM.poll, 20000);

  // ---------------- Inbox badge (every 30 seconds) ----------------
  PM.setBadge = function (n) {
    var targets = [document.querySelector('#nav button[data-s="inbox"]'), document.getElementById('pmBell')];
    targets.forEach(function (el) {
      if (!el) return;
      var b = el.querySelector('.pm-badge');
      if (n > 0) {
        if (!b) { b = document.createElement('span'); b.className = 'pm-badge'; el.appendChild(b); }
        b.textContent = n > 99 ? '99+' : n;
      } else if (b) {
        b.remove();
      }
    });
  };
  PM.refreshBadge = async function () {
    if (!window.TR || !TR.getUser || !TR.getUser() || document.visibilityState !== 'visible') return;
    if (PM.disabled) return;
    var r = await TR.api('/api/pm/inbox/count');
    if (r && r.success) PM.setBadge(r.unread);
    else if (r && /switched off/.test(r.error || '')) PM.disabled = true;
  };
  setInterval(PM.refreshBadge, 30000);

  // ---------------- Entry point from app.js showScreen ----------------
  PM.show = async function (screen, sub) {
    PM.screen = screen;
    if (!PM.tree) {
      var ok = await PM.loadTree();
      if (!ok) return;
    }
    if (screen === 'tasks') {
      PM.renderShell();
      PM.renderTree();
      var target = sub || '';
      var taskId = 0;
      if (/^t\d+$/.test(target)) { taskId = parseInt(target.slice(1), 10); target = LS.get('last', 'e'); }
      if (!target) target = LS.get('last', 'e');
      if (/^l\d+$/.test(target) && PM.list(parseInt(target.slice(1), 10))) await PM.selectList(parseInt(target.slice(1), 10));
      else await PM.selectEverything();
      if (taskId && PM.drawer) PM.drawer.open(taskId);
    } else if (screen === 'mywork') {
      PM.renderMyWork();
      if (/^t\d+$/.test(sub || '') && PM.drawer) PM.drawer.open(parseInt(sub.slice(1), 10));
    } else if (screen === 'inbox') {
      PM.renderInbox();
    }
    PM.refreshBadge();
  };

  window.addEventListener('hashchange', function () {
    var h = location.hash.replace('#', '');
    var m = h.match(/^(tasks|mywork|inbox):t(\d+)$/);
    if (m && PM.drawer) {
      if (PM.screen !== m[1] && window.TR && TR.showScreen) TR.showScreen(h);
      else PM.drawer.open(parseInt(m[2], 10));
    }
  });

  // ---------------- My work ----------------
  PM.renderMyWork = async function () {
    var el = document.getElementById('pmMyRoot');
    if (!el) return;
    if (!el.dataset.ready) {
      el.dataset.ready = '1';
      el.addEventListener('click', function (e) {
        var tab = e.target.closest('[data-mytab]');
        if (tab) { PM.myTab = tab.dataset.mytab; PM.renderMyWork(); return; }
        var row = e.target.closest('[data-task]');
        if (row && PM.drawer) PM.drawer.open(parseInt(row.dataset.task, 10));
      });
    }
    var r = await PM.get('my');
    if (!r.success) return;
    var today = PM.todayStr(), tomorrow = PM.todayStr(1), week = PM.todayStr(7);
    var buckets = PM.myTab === 'home'
      ? [['over', 'Overdue'], ['today', 'Today'], ['next', 'Next 7 days']]
      : [['over', 'Overdue'], ['today', 'Today'], ['tomorrow', 'Tomorrow'], ['week', 'This week'], ['later', 'Later'], ['nodate', 'No due date'], ['done', 'Done in the last 7 days']];
    var groups = {};
    r.tasks.forEach(function (t) {
      var k;
      if (t.status_type === 'done') k = 'done';
      else if (!t.due_date) k = 'nodate';
      else if (t.due_date < today) k = 'over';
      else if (t.due_date === today) k = 'today';
      else if (PM.myTab === 'home') k = t.due_date <= week ? 'next' : null;
      else if (t.due_date === tomorrow) k = 'tomorrow';
      else if (t.due_date <= week) k = 'week';
      else k = 'later';
      if (!k) return;
      (groups[k] = groups[k] || []).push(t);
    });
    var open = r.tasks.filter(function (t) { return t.status_type !== 'done'; }).length;
    var doneWeek = r.tasks.length - open;
    var h = '<div class="pm-toolbar"><div class="seg"><button type="button" data-mytab="home" class="' + (PM.myTab === 'home' ? 'on' : '') + '">Home</button>' +
      '<button type="button" data-mytab="all" class="' + (PM.myTab === 'all' ? 'on' : '') + '">All my tasks</button></div><span class="grow"></span>' +
      '<span class="pm-hint">' + open + ' open, ' + doneWeek + ' done this week</span></div>';
    if (!r.tasks.length) buckets = [];
    buckets.forEach(function (b) {
      var list = groups[b[0]] || [];
      if (PM.myTab === 'all' && !list.length) return;
      h += '<div class="pm-wl"><div class="gh' + (b[0] === 'over' && list.length ? ' over' : '') + '"><h3>' + b[1] + '</h3><span class="n">' + list.length + '</span></div>';
      if (!list.length) h += '<div class="none">' + (b[0] === 'over' ? 'Nothing overdue.' : 'Nothing here.') + '</div>';
      list.forEach(function (t) {
        h += '<div class="pm-wrow' + (t.status_type === 'done' ? ' done' : '') + '" data-task="' + t.id + '" role="button" tabindex="0">' +
          '<span class="sd" style="background:' + esc(t.status_color || '#94a3b8') + '" title="' + esc(t.status_name || '') + '"></span>' +
          '<div class="w"><div class="t">' + esc(t.title) + '</div><div class="c">' + esc([t.space_name, t.folder_name, t.list_name].filter(Boolean).join(' / ')) + (t.parent_title ? ' / ' + esc(t.parent_title) : '') + '</div></div>' +
          PM.prio(t.priority) +
          (t.due_date ? '<span class="pm-due ' + PM.dueClass(t) + '" style="font-size:12.5px;white-space:nowrap">' + PM.fmtDate(t.due_date) + '</span>' : '') +
          '</div>';
      });
      h += '</div>';
    });
    if (!r.tasks.length) {
      h += '<div class="panel"><div class="pm-empty"><h3>Nothing assigned to you</h3>Tasks assigned to you show up here with their due dates.</div></div>';
    }
    el.innerHTML = h;
  };

  // ---------------- Inbox ----------------
  PM.renderInbox = async function () {
    var el = document.getElementById('pmInboxRoot');
    if (!el) return;
    if (!el.dataset.ready) {
      el.dataset.ready = '1';
      el.addEventListener('click', onInboxClick);
    }
    var r = await PM.get('inbox', { filter: PM.inboxFilter });
    if (!r.success) return;
    PM.setBadge(r.unread);
    var pushState = await PM.pushStatus();
    var h = '<div class="pm-toolbar"><div class="seg"><button type="button" data-inf="unread" class="' + (PM.inboxFilter === 'unread' ? 'on' : '') + '">Unread' + (r.unread ? ' (' + r.unread + ')' : '') + '</button>' +
      '<button type="button" data-inf="all" class="' + (PM.inboxFilter === 'all' ? 'on' : '') + '">All</button></div><span class="grow"></span>' +
      (pushState === 'off' ? '<button type="button" class="btn sm" data-inact="push-on"><svg class="i" style="width:15px;height:15px"><use href="#i-bell"/></svg>Turn on browser alerts</button>' : '') +
      (pushState === 'on' ? '<span class="pm-hint">Browser alerts are on</span>' : '') +
      '<button type="button" class="btn sm quiet" data-inact="prefs">Alert settings</button>' +
      (r.unread ? '<button type="button" class="btn sm" data-inact="all-read">Mark all read</button>' : '') + '</div>';
    h += '<div class="panel">';
    if (!r.items.length) {
      h += '<div class="pm-empty"><h3>' + (PM.inboxFilter === 'unread' ? 'You are all caught up' : 'No alerts yet') + '</h3>Assignments, mentions, comments and due dates show up here.</div>';
    }
    r.items.forEach(function (n) {
      h += '<div class="pm-inrow' + (n.read ? ' read' : '') + '" data-n="' + n.id + '" data-task="' + (n.task_id || '') + '" role="button" tabindex="0">' +
        '<span class="ud"></span>' + (n.actor_id ? PM.avatar(n.actor_id) : '<span class="avatar sm" style="background:var(--warn)">!</span>') +
        '<div class="w"><div class="t">' + esc(n.title) + '</div>' + (n.body ? '<div class="b">' + esc(n.body) + '</div>' : '') +
        (n.space_name ? '<div class="c">' + esc(n.space_name + ' / ' + n.list_name) + (n.task_archived ? ' (archived)' : '') + '</div>' : '') + '</div>' +
        '<span class="tm">' + PM.ago(n.created_at) + '</span></div>';
    });
    h += '</div>';
    el.innerHTML = h;
  };

  async function onInboxClick(e) {
    var f = e.target.closest('[data-inf]');
    if (f) { PM.inboxFilter = f.dataset.inf; PM.renderInbox(); return; }
    var a = e.target.closest('[data-inact]');
    if (a) {
      if (a.dataset.inact === 'all-read') { var r = await PM.post('inbox/read', { all: 1 }); if (r.success) PM.renderInbox(); }
      if (a.dataset.inact === 'prefs') PM.editPrefs();
      if (a.dataset.inact === 'push-on') { await PM.enablePush(); PM.renderInbox(); }
      return;
    }
    var row = e.target.closest('[data-n]');
    if (row) {
      if (!row.classList.contains('read')) {
        row.classList.add('read');
        var res = await PM.post('inbox/read', { ids: row.dataset.n });
        if (res.success) PM.setBadge(res.unread);
      }
      if (row.dataset.task && PM.drawer) PM.drawer.open(parseInt(row.dataset.task, 10));
    }
  }

  PM.editPrefs = async function () {
    var r = await PM.get('prefs');
    if (!r.success) return;
    var h = '<p class="pm-hint" style="margin-bottom:10px">Every alert always lands in your Inbox. Choose which ones also come by email and as a browser alert.</p>' +
      '<table class="pm-prefs"><thead><tr><th>Alert</th><th class="c">Email</th><th class="c">Browser</th></tr></thead><tbody>';
    Object.keys(r.prefs).forEach(function (k) {
      var p = r.prefs[k];
      h += '<tr><td>' + esc(p.label) + '</td><td class="c"><input type="checkbox" data-k="' + k + '" data-ch="email"' + (p.email ? ' checked' : '') + ' aria-label="Email for ' + esc(p.label) + '"></td>' +
        '<td class="c"><input type="checkbox" data-k="' + k + '" data-ch="push"' + (p.push ? ' checked' : '') + ' aria-label="Browser alert for ' + esc(p.label) + '"></td></tr>';
    });
    h += '</tbody></table>';
    PM.modal({
      title: 'Alert settings', body: h, okLabel: 'Save settings',
      onOk: async function (m) {
        var out = {};
        m.querySelectorAll('input[data-k]').forEach(function (i) {
          out[i.dataset.k] = out[i.dataset.k] || {};
          out[i.dataset.k][i.dataset.ch] = i.checked ? 1 : 0;
        });
        var res = await PM.post('prefs/save', { prefs: JSON.stringify(out) });
        if (!res.success) return false;
        PM.toast('Alert settings saved.');
      }
    });
  };

  // ---------------- Browser push (free Web Push) ----------------
  function b64ToU8(b64) {
    var pad = '='.repeat((4 - b64.length % 4) % 4);
    var raw = atob((b64 + pad).replace(/-/g, '+').replace(/_/g, '/'));
    var out = new Uint8Array(raw.length);
    for (var i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
    return out;
  }
  PM.pushStatus = async function () {
    if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) return 'unsupported';
    if (Notification.permission === 'denied') return 'blocked';
    try {
      var reg = await navigator.serviceWorker.getRegistration();
      if (!reg) return 'unsupported';
      var sub = await reg.pushManager.getSubscription();
      return sub ? 'on' : 'off';
    } catch (e) { return 'unsupported'; }
  };
  PM.enablePush = async function () {
    try {
      var perm = await Notification.requestPermission();
      if (perm !== 'granted') { PM.toast('Alerts are blocked for this site in your browser settings.'); return; }
      var reg = await navigator.serviceWorker.ready;
      var k = await PM.get('push/key');
      if (!k.success) return;
      var sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: b64ToU8(k.key) });
      var j = sub.toJSON();
      var r = await PM.post('push/subscribe', { endpoint: j.endpoint, p256dh: j.keys && j.keys.p256dh, auth: j.keys && j.keys.auth });
      if (r.success) PM.toast('Browser alerts are on for this device.');
    } catch (e) {
      PM.toast('This browser could not turn on alerts. On iPhone, add the app to your Home Screen first.');
    }
  };
})();
