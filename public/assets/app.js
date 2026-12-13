const $ = (s, p = document) => p.querySelector(s),
  all = (s, p = document) => [...p.querySelectorAll(s)];
const root = $('#root'),
  modal = $('#modal'),
  progress = $('#progress'),
  notice = $('#notice'),
  ss = sessionStorage;
const el = (tag, text = '', cls = '') => {
  const n = document.createElement(tag);
  n.textContent = text;
  n.className = cls;
  return n;
};
const label = (s) =>
  String(s ?? '—')
    .replaceAll('_', ' ')
    .replace(/^./, (c) => c.toUpperCase());
const text = (s, t, p = root) => {
  const n = $(s, p);
  if (n) n.textContent = t;
};
const show = (s, b) => {
  if ($(s)) $(s).hidden = !b;
};
let me,
  screen,
  cache = {},
  stats,
  tab,
  branch = ss.branch || '',
  busy = false,
  timer,
  toastTimer;
const can = (roles) => roles.split(' ').some((r) => me?.permissions.includes(r));
const arr = (n) => cache[n] || [],
  find = (n, id) => arr(n).find((x) => x.id == id) || {},
  name = (n, id) => find(n, id).name || find(n, id).code || id || '—';
function notify(msg, bad = false) {
  clearTimeout(toastTimer);
  if (modal.open) {
    let p = $('.error', modal) || el('p', '', 'error');
    p.textContent = msg;
    modal.append(p);
    return;
  }
  notice.className = bad ? 'error' : '';
  notice.textContent = msg;
  notice.hidden = false;
  toastTimer = setTimeout(() => (notice.hidden = true), 6000);
}
async function run(fn) {
  if (busy) return;
  busy = true;
  progress.hidden = false;
  root.inert = true;
  modal.inert = true;
  try {
    await fn();
  } catch (e) {
    notify(e.message, true);
  } finally {
    busy = false;
    progress.hidden = true;
    root.inert = false;
    modal.inert = false;
  }
}
function click(n, fn) {
  if (n)
    n.onclick = (e) => {
      e.preventDefault();
      run(fn);
    };
  return n;
}
const btn = (t, fn, cls = 'action') => {
  const b = el('button', t, cls);
  b.type = 'button';
  return click(b, fn);
};
const line = (...items) => {
  let d = el('div', '', 'line');
  d.append(...items.filter(Boolean));
  return d;
};
async function api(r, data, id, method = data ? 'POST' : 'GET') {
  const res = await fetch(
    'index.php?r=' +
    r +
    (id ? '&id=' + id : '') +
    (branch && me ? '&branch=' + encodeURIComponent(branch) : ''),
    {
      method,
      headers: { 'X-AIES': '1', 'Content-Type': 'application/json' },
      body: data ? JSON.stringify(data) : undefined,
    },
  );
  const out = await res.json();
  if (!res.ok) {
    if (res.status === 401 && me) {
      me = null;
      modal.close();
      await render('01');
    }
    throw Error(out.error || out.data?.error || 'Request failed');
  }
  return out.data;
}
async function load(names) {
  const keys = names.split(' ').filter((key) => key && !cache[key]);
  if (!keys.length) return;
  const first = await api('bundle&keys=' + keys.join(','));
  for (const key of keys) {
    let result = first[key];
    while (result.length && result.length % 100 === 0) {
      const page = await api(key + '&offset=' + result.length);
      result.push(...page);
      if (page.length < 100) break;
    }
    cache[key] = result;
  }
}
function options(node, items, title = 'Select…', selected) {
  node.replaceChildren(new Option(title, ''));
  for (const x of items) {
    const [v, t] = Array.isArray(x) ? x : [x.id, x.name || x.code || x.full_name];
    node.add(new Option(t, v));
  }
  if (selected != null) node.value = selected;
  return node;
}
function pick(parent, items, title, selected) {
  const s = options(el('select', '', 'pick'), items, title, selected);
  s.setAttribute('aria-label', title);
  parent.append(s);
  return s;
}
function submit(form, fn) {
  form.noValidate = false;
  form.onsubmit = (e) => {
    e.preventDefault();
    run(fn);
  };
}
function popup(title, ...nodes) {
  modal.replaceChildren(
    el('h2', title),
    ...nodes,
    btn('Close', () => modal.close()),
  );
  if (!modal.open) modal.showModal();
}
function edit(title, spec, save, defaults = {}) {
  const f = el('form'),
    inputs = {};
  for (const [key, type] of Object.entries(spec)) {
    let optional = key.endsWith('?'),
      k = key.replace('?', ''),
      l = el('label', (k === 'work_email' ? 'Gmail' : label(k)) + (optional ? '' : ' *'));
    let n = (inputs[k] = Array.isArray(type)
      ? options(el('select'), type)
      : el(type === 'long' ? 'textarea' : 'input'));
    if (n.tagName === 'INPUT') n.type = type === 'qty' ? 'number' : type;
    if (type === 'email') n.placeholder = 'username@gmail.com';
    if (type === 'qty') {
      n.min = '0';
      n.step = '.001';
    }
    n.required = !optional && type !== 'checkbox';
    n.name = k;
    if (type === 'checkbox') n.checked = !!defaults[k];
    else if (defaults[k] != null) n.value = defaults[k];
    l.append(n);
    f.append(l);
  }
  let b = el('button', 'Save', 'action primary');
  f.append(b);
  submit(f, async () => {
    let data = {};
    for (const [k, n] of Object.entries(inputs)) {
      let v = n.value;
      data[k] =
        n.type === 'checkbox'
          ? n.checked
          : !v
            ? null
            : n.type === 'datetime-local'
              ? new Date(v).toISOString().slice(0, 19).replace('T', ' ')
              : (n.type === 'number' && n.step !== '.001') || (n.tagName === 'SELECT' && /^\d+$/.test(v))
                ? Number(v)
                : v;
    }
    await save(data);
  });
  popup(title, f);
}
function table(i, rows) {
  const t = all('main table')[i],
    body = $('tbody', t) || t.createTBody();
  const wrap = t.parentElement;
  if (wrap?.nextElementSibling?.classList.contains('table-pager')) wrap.nextElementSibling.remove();
  const renderRows = (slice) => {
    body.replaceChildren();
    if (!slice.length) {
      const cell = body.insertRow().insertCell();
      cell.colSpan = 20;
      cell.className = 'empty';
      cell.textContent = 'No records to display.';
    }
    for (const row of slice) {
      const tr = body.insertRow();
      for (const v of row) tr.insertCell().append(v instanceof Node ? v : String(v ?? '—'));
    }
  };
  if (rows.length <= 10) {
    renderRows(rows);
    return;
  }
  let p = 1;
  const pageSize = 10,
    totalPages = Math.ceil(rows.length / pageSize);
  const pager = el('div', '', 'repair-pagination table-pager');
  const info = el('span', '', 'font-mono text-mono-md text-light-on-surface-variant');
  const controls = el('div', '', 'flex items-center gap-2');
  const prev = el('button', 'Previous', 'action');
  prev.type = 'button';
  const pageLbl = el('span', '', 'font-mono text-mono-md text-on-limestone');
  const next = el('button', 'Next', 'action');
  next.type = 'button';
  controls.append(prev, pageLbl, next);
  pager.append(info, controls);
  wrap.after(pager);
  const drawPage = () => {
    const start = (p - 1) * pageSize;
    renderRows(rows.slice(start, start + pageSize));
    info.textContent = `Showing ${start + 1}–${Math.min(start + pageSize, rows.length)} of ${rows.length}`;
    pageLbl.textContent = `Page ${p} of ${totalPages}`;
    prev.disabled = p <= 1;
    next.disabled = p >= totalPages;
  };
  prev.onclick = () => {
    if (p > 1) {
      p--;
      drawPage();
    }
  };
  next.onclick = () => {
    if (p < totalPages) {
      p++;
      drawPage();
    }
  };
  drawPage();
}
const badge = (t) => el('span', label(t), 'status');
const act = (t, r, id, data = {}) => btn(t, () => save(r, data, id));
async function save(r, data = {}, id, method = 'POST') {
  const result = await api(r, data, id, method);
  modal.close();
  await render(screen, tab);
  if (result.temporary_password)
    popup(
      'Temporary password · 24 hours',
      el('p', result.temporary_password),
      btn('Copy', () => navigator.clipboard.writeText(result.temporary_password)),
    );
  else if (result.mail_status === 'accepted') notify('Saved. Account email sent.');
  else if (result.mail_status === 'failed') notify('Saved, but account email failed to send.', true);
  else if (result.mail_status === 'unconfigured') notify('Saved. Email delivery is not configured.');
  else
    notify(
      result.shortfall > 0
        ? 'Stock reserved. Shortfall requested: ' + result.shortfall
        : 'Saved successfully.',
    );
}
async function template(k) {
  const res = await fetch('index.php?view=' + k);
  if (res.status === 401) {
    me = null;
    await render('01');
    throw Error('Session expired. Please sign in again.');
  }
  if (!res.ok) throw Error('Screen unavailable');
  return new DOMParser().parseFromString(await res.text(), 'text/html');
}
async function render(k, target) {
  screen = k;
  tab = target;
  cache = {};
  clearInterval(timer);
  modal.close();
  const view =
    k === '03'
      ? '03_' +
      ({ sales: 'sales_rep', manager: 'branch_manager', warehouse: '', supervisor: '' }[me.role] ?? me.role)
      : k;
  const doc = await template(view);
  root.style.visibility = 'hidden';
  root.replaceChildren(...doc.body.children);
  document.title = k === '01' ? doc.title : 'AgriSphere Integrated Enterprise System';
  root.dataset.screen = k;
  document.body.className = doc.body.className;
  $('#screen').textContent = all('style', doc)
    .map((s) => s.textContent)
    .join('\n');
  try {
    if (k < '03') await auth(k);
    else {
      const data = await api('bundle&keys=branches,dashboard');
      cache.branches = data.branches;
      stats = data.dashboard;
      shell();
      await {
        '03': dashboard,
        '04': orders,
        '05': repairs,
        '06': schedule,
        '07': purchases,
        '08': quality,
        '09': maintenance,
        10: admin,
        '11': expiry,
      }[k]();
    }
  } catch (e) {
    if (screen === k)
      root.replaceChildren(
        line(
          el('p', e.message),
          btn('Retry', () => render(k, target)),
          btn('Back', () => render(me ? '03' : '01')),
        ),
      );
    throw e;
  } finally {
    root.style.visibility = '';
    window.scrollTo(0, 0);
  }
}
async function logout() {
  await api('logout', {});
  me = null;
  ss.removeItem('branch');
  branch = '';
  await render('01');
}
async function signedIn() {
  branch = '';
  me = await api('me');
  await render('03');
}
function bindLogin(form) {
  const { username, password } = form.elements;
  const banner = $('#loginBanner');
  const label = $('#loginBtnLabel');
  const drawer = $('#policyDrawer');
  const toggle = $('#policyToggleBtn');
  toggle.onclick = () => {
    drawer.hidden = !drawer.hidden;
    toggle.setAttribute('aria-expanded', String(!drawer.hidden));
    $('#policyChevron').textContent = drawer.hidden ? 'expand_more' : 'expand_less';
  };
  username.oninput = () => {
    const id = username.value.trim().toLowerCase();
    $('#identityBadge').hidden = !(id.endsWith('@agrisphere.org') || id === 'evance');
    $('#usernameError').hidden = true;
  };
  password.oninput = () => { $('#passwordError').hidden = true; };
  password.onkeyup = (event) => { $('#capsWarning').hidden = !event.getModifierState('CapsLock'); };
  password.onblur = () => { $('#capsWarning').hidden = true; };
  form.oninput = () => { banner.hidden = true; };
  function showError(message) {
    $('#bannerText').textContent = message;
    banner.classList.add('error', 'border-light-error');
    banner.hidden = false;
  }
  form.onsubmit = (event) => {
    event.preventDefault();
    const identifier = username.value.trim();
    $('#usernameError').hidden = !!identifier;
    $('#passwordError').hidden = !!password.value;
    if (!identifier || !password.value) {
      showError('Enter your username or email and password.');
      (identifier ? password : username).focus();
      return;
    }
    run(async () => {
      banner.hidden = true;
      label.textContent = 'Verifying...';
      let result;
      try {
        result = await api('login', { identifier, password: password.value });
      } catch (error) {
        showError(error.message);
        return;
      } finally {
        label.textContent = 'Log In';
      }
      ss.mode = result.scope;
      if (result.scope === 'full') await signedIn();
      else await render(result.scope === 'setup' ? '01f' : '01b');
    });
  };
}
async function auth(k) {
  const f = $('form'),
    inputs = all('input,select', root);
  for (const n of inputs) n.required = n.id !== 'ehRegEmail' && n.id !== 'trustedTerminalCheck';
  for (const n of inputs) if (k !== '01' && n.placeholder?.includes('@agrisphere.org')) n.placeholder = 'username@gmail.com';
  for (const b of all('form button[type=button]:not(#policyToggleBtn)'))
    click(b, () => {
      const n = $('input', b.parentElement);
      if (n) {
        n.type = n.type === 'password' ? 'text' : 'password';
        if (k === '01') b.setAttribute('aria-label', n.type === 'password' ? 'Show password' : 'Hide password');
        b.querySelector('span').textContent = n.type === 'password' ? 'visibility' : 'visibility_off';
      }
    });
  for (const a of all('main a'))
    click(a, () =>
      render(
        {
          forgotLink: '01a',
          registerLink: '02',
          useRecoveryLink: '01d',
          cantAccessEmailLink: '01e',
          backHelpLink: '01a',
        }[a.id] || '01',
      ),
    );
  if (k === '01') bindLogin(f);
  if (k === '02' || k === '01e') {
    const o = await api('options');
    options($('#requestedRole,#ehRole'), o.roles, 'Select role');
    options($('#branch,#ehBranch'), o.branches, 'Select branch');
    submit(f, async () => {
      await (k === '02'
        ? api('register', {
          full_name: $('#fullName').value,
          employee_no: $('#employeeId').value,
          work_email: $('#workEmail').value,
          username: $('#username').value,
          password: $('#password').value,
          confirm: $('#confirmPassword').value,
          role_id: +$('#requestedRole').value,
          branch_id: +$('#branch').value,
        })
        : api('help', {
          submitted_name: $('#ehFullName').value,
          employee_no: $('#ehEmpId').value,
          branch_id: +$('#ehBranch').value,
          role_id: +$('#ehRole').value,
          registered_email: $('#ehRegEmail').value || null,
          contact_email: $('#ehGmail').value,
        }));
      await render('01');
      notify('Request submitted for administrator review.');
    });
  }
  if (k === '01a')
    submit(f, async () => {
      ss.identifier = inputs[0].value;
      await api('forgot', { identifier: ss.identifier });
      await render('01c');
    });
  if (k === '01c' || k === '01d') {
    if (k === '01c') {
      inputs.forEach(
        (n, i) =>
        (n.oninput = () => {
          if (n.value) inputs[i + 1]?.focus();
        }),
      );
      inputs[0].onpaste = (e) => {
        const v = e.clipboardData.getData('text').trim();
        if (/^\d{6}$/.test(v)) {
          e.preventDefault();
          inputs.forEach((n, i) => (n.value = v[i]));
        }
      };
      click($('#resendCodeBtn'), async () => {
        await api('forgot', { identifier: ss.identifier });
        notify('Code requested.');
      });
    }
    submit(f, async () => {
      await (k === '01c'
        ? api('verify', { identifier: ss.identifier, code: inputs.map((n) => n.value).join('') })
        : api('recover', { identifier: inputs[0].value, code: inputs[1].value }));
      ss.mode = 'reset';
      ss.removeItem('identifier');
      await render('01b');
    });
  }
  if (k === '01b') {
    const reset = ss.mode === 'reset';
    const fromMenu = ss.mode === 'menu' && Boolean(me);
    show('#currentPwdGroup', !reset);
    show('#backToDashboardLink', fromMenu);
    inputs[0].disabled = reset;
    if (ss.mode !== 'temporary') text('#entryHint', 'Choose a new passphrase, then sign in again.');
    click($('#backFrom1BLink'), logout);
    if (fromMenu) {
      text('#backToDashboardText', ss.returnScreen && ss.returnScreen !== '03' ? 'Cancel / Go Back' : 'Back to Dashboard');
      click($('#backToDashboardLink'), () => {
        const target = ss.returnScreen || '03';
        const targetTab = ss.returnTab || undefined;
        ss.removeItem('mode');
        ss.removeItem('returnScreen');
        ss.removeItem('returnTab');
        return render(target, targetTab);
      });
    }
    submit(f, async () => {
      await api('password', {
        current: inputs[0].value,
        password: inputs[1].value,
        confirm: inputs[2].value,
      });
      me = null;
      await render('01');
      notify('Password saved. Sign in again.');
    });
  }
  if (k === '01f') {
    const { codes } = await api('codes', {});
    all('#recoveryCodesList li').forEach((n, i) => (n.textContent = codes[i]));
    click($('#copyCodesBtn'), async () => {
      await navigator.clipboard.writeText(codes.join('\n'));
      notify('Copied.');
    });
    click($('#downloadCodesBtn'), () => {
      let a = el('a');
      a.download = 'aies-recovery.txt';
      a.href = URL.createObjectURL(new Blob([codes.join('\n')]));
      a.click();
      URL.revokeObjectURL(a.href);
    });
    click($('#backToLoginFrom1F'), logout);
    const finish = async () => {
      await api('ack', { saved: true });
      await signedIn();
    };
    click($('#savedCodesBtn'), finish);
  }
}
const modules = {
  '03': ['Dashboard', 'dashboard', '*'],
  '04': ['Order & Inventory', 'inventory_2', 'stock service overview'],
  '05': ['Repair & Warranty', 'build', 'service manage field overview'],
  '06': ['Technician Scheduling', 'engineering', 'manage hr field overview'],
  '07': ['Procurement & Receiving', 'local_shipping', 'buy warehouse inspect overview'],
  '08': ['Quality & Batches', 'verified', 'inspect warehouse service overview'],
  '11': ['Batch & Expiry', 'schedule', 'inspect warehouse overview'],
  '09': ['Asset Maintenance', 'agriculture', 'maintain overview'],
  10: ['Admin & Audit', 'admin_panel_settings', 'admin audit'],
};
function shell() {
  const order = me.role === 'admin' ? ['03', '10', '04', '05', '06', '07', '08', '11', '09'] : null;
  const entries = Object.entries(modules)
    .filter(([k, [, , p]]) => p === '*' || can(p))
    .sort(([a], [b]) => (order ? order.indexOf(a) - order.indexOf(b) : Number(a) - Number(b)));
  const aside = $('aside'),
    nav = $('aside nav'),
    links = all('a', nav),
    mobile = btn('Menu', () => popup('Modules', ...entries.map(([k, [t]]) => btn(t, () => render(k)))));
  mobile.id = 'mobile';
  mobile.style.display = 'none';
  aside.id = aside.id || 'aiesSidebar';
  const sidebarIcon = el('span', 'menu_open', 'material-symbols-outlined');
  const sidebarToggle = btn('', () => {
    const collapsed = !aside.classList.contains('sidebar-collapsed');
    ss.sidebarCollapsed = collapsed ? '1' : '0';
    applySidebarState(collapsed);
  }, 'sidebar-toggle');
  sidebarToggle.id = 'sidebarToggle';
  sidebarToggle.setAttribute('aria-label', 'Toggle sidebar');
  sidebarToggle.setAttribute('aria-controls', aside.id);
  sidebarToggle.append(sidebarIcon);
  function applySidebarState(collapsed) {
    aside.classList.toggle('sidebar-collapsed', collapsed);
    sidebarToggle.setAttribute('aria-expanded', String(!collapsed));
    sidebarIcon.textContent = collapsed ? 'menu' : 'menu_open';
  }
  applySidebarState(ss.sidebarCollapsed === '1');
  const brandGroup = $('header>div>div:first-child');
  if (brandGroup) brandGroup.prepend(sidebarToggle);
  else $('header>div').prepend(sidebarToggle);
  $('header>div').prepend(mobile);
  const activeScreen = screen || new URLSearchParams(location.search).get('view')?.slice(0, 2) || '03';
  const markActive = (a, k) => {
    a.dataset.screen = k;
    const isActive = k === activeScreen;
    a.classList.toggle('sidebar-active', isActive);
    if (isActive) a.setAttribute('aria-current', 'page');
    else a.removeAttribute('aria-current');
  };
  nav.replaceChildren();
  for (const [k, [t, icon]] of entries) {
    const a = links[0].cloneNode(false);
    a.append(el('span', icon, 'material-symbols-outlined'), el('span', t));
    markActive(a, k);
    click(a, () => render(k));
    nav.append(a);
  }
  const head = $('header>div').lastElementChild;
  const location = find('branches', me.scope_branch);
  const profile = btn(
    '',
    () =>
      popup(
        me.full_name,
        el('p', me.work_email),
        btn('Change password', () => {
          ss.mode = 'menu';
          ss.returnScreen = screen;
          ss.returnTab = tab || '';
          return render('01b');
        }),
        btn('Log out', logout),
      ),
    'account font-label text-label-lg',
  );
  const localEmail = String(me.work_email || '').split('@')[0];
  const emailParts = localEmail.split(/[^a-zA-Z0-9]+/).filter(Boolean);
  const emailInitials = (
    emailParts.length >= 2 ? emailParts[0][0] + emailParts[1][0] : (emailParts[0] || localEmail || '?').slice(0, 2)
  ).toUpperCase();
  const avatar = el('span', emailInitials, 'initials');
  const setAvatarImage = (src) => {
    if (!src) return;
    const img = document.createElement('img');
    img.src = src;
    img.alt = me.work_email || me.full_name;
    img.referrerPolicy = 'no-referrer';
    img.onload = () => avatar.replaceChildren(img);
    img.onerror = () => {
      avatar.textContent = emailInitials;
    };
  };
  if (me.avatar_url) setAvatarImage(me.avatar_url);
  else if (me.work_email && window.crypto?.subtle) {
    crypto.subtle
      .digest('SHA-256', new TextEncoder().encode(me.work_email.trim().toLowerCase()))
      .then((buf) => {
        const hex = [...new Uint8Array(buf)].map((b) => b.toString(16).padStart(2, '0')).join('');
        setAvatarImage('https://www.gravatar.com/avatar/' + hex + '?s=64&d=404');
      })
      .catch(() => { });
  }
  profile.append(avatar, el('span', me.work_email));
  profile.setAttribute('aria-label', 'Account menu');
  const bell = btn(
    '',
    async () => {
      cache.notifications = null;
      await load('notifications');
      popup(
        'Notifications',
        btn('Mark all read', () => save('read_all')),
        ...(arr('notifications').length
          ? arr('notifications').map((n) => {
            const k = n.screen.slice(-2);
            return entries.some(([key]) => key === k)
              ? btn(n.title + ' · ' + n.message, () => render(k))
              : el('p', n.title + ' · ' + n.message);
          })
          : [el('p', 'No notifications.')]),
      );
    },
    'line',
  );
  bell.append(el('span', 'notifications', 'material-symbols-outlined'), el('span', stats.unread, 'status'));
  head.replaceChildren(
    btn(
      location.code || 'Branch',
      () =>
        popup(
          'Select branch',
          ...arr('branches')
            .filter((x) => x.active)
            .map((x) => btn(x.name, () => switchBranch(x.id))),
        ),
      'font-mono text-mono-md',
    ),
    bell,
    profile,
  );
  const clock = all('aside span').find((x) => /^\d\d:\d\d$/.test(x.textContent.trim()));
  const expires = Date.now() + 1800000;
  function tick() {
    const s = Math.max(0, Math.ceil((expires - Date.now()) / 1000));
    if (clock)
      clock.textContent = String(Math.floor(s / 60)).padStart(2, '0') + ':' + String(s % 60).padStart(2, '0');
    if (!s) {
      clearInterval(timer);
      me = null;
      run(() => render('01'));
    }
  }
  tick();
  timer = setInterval(tick, 1000);
}
async function switchBranch(id) {
  let old = branch;
  try {
    branch = id;
    me = await api('me');
    ss.branch = id;
  } catch (e) {
    branch = old;
    throw e;
  }
  await render(screen, tab);
}
function tabs(allowed) {
  const buttons = all('[data-tab]');
  function select(key) {
    tab = key;
    for (const b of buttons) {
      const value = b.dataset.tab;
      b.hidden = !allowed.includes(value);
      b.setAttribute('aria-selected', value === key);
      show('#tab' + value[0].toUpperCase() + value.slice(1), value === key);
    }
  }
  for (const b of buttons) click(b, () => select(b.dataset.tab));
  select(allowed.includes(tab) ? tab : allowed[0]);
}
function dashboard() {
  const sets = {
    warehouse: 'orders:04 transfers:04:transfers near_expiry:08 purchase_orders:07',
    sales: 'orders:04 stock:04',
    procurement: 'shortages:04 requests:07 purchase_orders:07',
    quality: 'held:08 rejected:08 purchase_orders:07',
    csr: 'repairs:05 complaints:08 recent_sales:04',
    technician: 'assigned:05 upcoming:06:visits',
    hr: 'present:06:hr leave:06:hr renewals:06:hr',
    manager: 'exceptions:05 unassigned:06 overdue:09',
    maintenance: 'due:09 work_orders:09',
    management: 'orders:04 held:08 audit:10:audit',
    admin: 'accounts:10:users resets:10:users audit:10:audit',
  };
  const cards = (sets[me.role] || sets.warehouse).split(' ');
  all('article').forEach((a, i) => {
    const [key, k, t] = cards[i].split(':');
    let v = stats[key] ?? 0;
    if (key === 'stock') v = v.length;
    if (key === 'present') v += ' / ' + stats.roster;
    if (me.role === 'management' && key === 'orders') v += stats.transfers;
    if (me.role === 'management' && key === 'held') v += stats.near_expiry + stats.rejected;
    text('[data-design-text-token="display-lg"]', v, a);
    text(
      'p',
      key === 'stock'
        ? 'Product and location balances'
        : key === 'audit'
          ? 'Recorded account and business activity'
          : key === 'near_expiry'
            ? 'Expiring within 30 days'
            : key === 'upcoming'
              ? 'Scheduled field visits'
              : key === 'held'
                ? stats.near_expiry + ' near expiry · ' + stats.rejected + ' rejected'
                : name('branches', me.scope_branch) + ' · ' + label(key),
      a,
    );
    click($('button', a), () => render(k, t));
  });
  $('#operationsDashboardCards')?.remove();
  const container = $('main section:last-child > div') || $('main section:last-child');
  if (container && can('overview')) {
    const summaryDefs = [
      ['Order & Inventory', (stats.recent_sales ?? 0) + ' orders (' + (stats.orders ?? 0) + ' pending)', (stats.transfers ?? 0) + ' transfers awaiting confirmation', '04'],
      ['Repair & Warranty', String(stats.tickets_total ?? 0), (stats.repairs ?? 0) + ' unresolved requests', '05'],
      ['Technician Scheduling', String(stats.conflicts ?? 0), 'Conflicting schedules flagged', '06'],
      ['Procurement', String(stats.requests ?? 0), 'Urgent procurement requests', '07'],
      ['Quality & Complaints', String(stats.complaints ?? 0), 'Open quality complaints', '08'],
      ['Batch & Expiry Control', String(stats.near_expiry ?? 0), 'Batches nearing expiration', '11'],
      ['Asset Maintenance', String(stats.overdue ?? 0), 'Overdue maintenance activities', '09'],
      ['User Access & Audit', (stats.roles_count ?? 0) + ' roles · ' + (stats.audit ?? 0) + ' logs', 'Roles & activity audit trail', '10', 'audit'],
    ];
    const sec = el('div', '', 'flex flex-col gap-3 mt-6');
    sec.id = 'operationsDashboardCards';
    const hdr = el('div', '', 'flex items-center justify-between gap-2');
    hdr.append(
      el('h2', 'Operations Summary', 'font-headline text-headline-md uppercase text-on-limestone'),
      '',
    );
    const grid = el('div', '', 'repair-kpi-grid');
    for (const [title, valStr, sub, scr, subTab] of summaryDefs) {
      const card = el('button', '', 'repair-kpi-card text-left');
      card.type = 'button';
      card.append(
        el('span', title, 'repair-kpi-label'),
        el('span', valStr, 'repair-kpi-value'),
        el('span', sub, 'cell-sub'),
      );
      click(card, () => render(scr, subTab));
      grid.append(card);
    }
    sec.append(hdr, grid);
    container.append(sec);
  }
}
function formFields(s) {
  return all('input,textarea,select', $(s));
}
function convert(input, items, title) {
  const n = el('select', '', input.className);
  n.id = input.id;
  n.required = true;
  input.replaceWith(n);
  return options(n, items, title);
}
const active = (k) => arr(k).filter((x) => x.active);
const box = (title, ...nodes) => {
  const n = el('div', '', 'box');
  n.append(el('h2', title, 'font-headline text-headline-md'), ...nodes);
  return n;
};
function paginateList(container, rows, size = 10) {
  const list = el('div');
  const pager = el('div', '', 'repair-pagination table-pager');
  const info = el('span', '', 'font-mono text-mono-md text-light-on-surface-variant');
  const prev = el('button', 'Previous', 'action');
  const page = el('span', '', 'font-mono text-mono-md text-on-limestone');
  const next = el('button', 'Next', 'action');
  let current = 1;
  for (const b of [prev, next]) b.type = 'button';
  pager.append(info, prev, page, next);
  const draw = () => {
    const pages = Math.max(1, Math.ceil(rows.length / size));
    current = Math.min(current, pages);
    const start = (current - 1) * size;
    list.replaceChildren(...rows.slice(start, start + size));
    info.textContent = rows.length ? `Showing ${start + 1}–${Math.min(start + size, rows.length)} of ${rows.length}` : '0 records';
    page.textContent = `Page ${current} of ${pages}`;
    prev.disabled = current === 1;
    next.disabled = current === pages;
  };
  prev.onclick = () => { if (current > 1) { current--; draw(); } };
  next.onclick = () => { if (current < Math.ceil(rows.length / size)) { current++; draw(); } };
  container.append(list, pager);
  draw();
}
function summary() {
  const fields = {
    '04': 'orders transfers shortages',
    '05': 'repairs exceptions',
    '06': 'unassigned',
    '07': 'requests purchase_orders',
    '08': 'held rejected near_expiry complaints',
    '09': 'overdue due work_orders',
  };
  const title = $('main section:first-child');
  all('select,[data-tab],a,button', title).forEach((n) => n.remove());
  const n = box('Read-only summary');
  $('main').replaceChildren(title, n);
  for (const key of fields[screen].split(' ')) n.append(line(label(key), badge(stats[key] ?? 0)));
  if (screen === '04')
    for (const x of stats.stock)
      n.append(line(name('branches', x.branch_id), 'Product ' + x.product_id, x.available + ' ' + x.unit));
}
async function orders() {
  if (can('audit')) return summary();
  const warehouse = can('warehouse'),
    sales = can('sales'),
    service = can('service');
  tabs(warehouse || can('manage overview') ? ['orders', 'transfers'] : ['orders']);
  await load('products stock');
  if (!can('buy')) await load('sales_orders sales_lines customers');
  if (service || sales || can('overview')) await load('sold_units');
  if (warehouse || can('manage overview')) await load('transfers');
  const f = $('#orderForm'),
    [customer, product, qty, loc, note] = formFields('#orderForm');
  const cust = convert(customer, active('customers'), 'Select customer');
  options(product, active('products'), 'Select product');
  options(loc, arr('branches'), 'Location', me.scope_branch);
  loc.disabled = true;
  const filter = options($('#locFilter'), active('branches'), 'Location', me.scope_branch);
  filter.onchange = () => run(() => switchBranch(filter.value));
  if (!sales) {
    filter.parentElement.append(product);
    f.remove();
  }
  const cols = all('#tabOrders>div>div:nth-child(2)>div');
  function stock() {
    const list = arr('stock').filter((x) => x.product_id == product.value);
    const unit = find('products', product.value).unit || '';
    qty.parentElement.querySelector('label').textContent =
      'Quantity ' + (unit ? '(' + unit + ') ' : '') + '*';
    const rec = list.find((x) => +x.available > 0);
    text(
      '#tabOrders>div>div:first-child>span',
      rec ? 'FEFO · ' + rec.batch_no + ' · ' + (rec.expiry_on || 'Undated') : 'No eligible batch',
    );
    ['available', 'reserved', 'held', 'expired'].forEach((key, i) => {
      const total = list.reduce((sum, row) => sum + Number(row[key] ?? 0), 0);
      cols[i].lastElementChild.textContent = String(Number(total.toFixed(3)));
    });
  }
  product.selectedIndex = product.options.length > 1 ? 1 : 0;
  product.onchange = stock;
  stock();
  qty.step = '.001';
  qty.min = '.001';
  submit(f, () =>
    save('order', {
      customer_id: +cust.value,
      product_id: +product.value,
      qty: qty.value,
      delivery_note: note.value,
    }),
  );
  table(
    0,
    arr('sales_orders').map((o) => {
      const l = arr('sales_lines').find((x) => x.order_id === o.id) || {},
        p = find('products', l.product_id);
      return [
        o.code,
        (o.customer || name('customers', o.customer_id)) +
          (l.product ? ' · ' + l.product + ' × ' + l.qty : o.delivery_note ? ' · ' + o.delivery_note : ''),
        badge(o.state),
        line(
          warehouse && o.state === 'reserved' && act('Pick/Pack', 'pack', o.id),
          warehouse &&
          o.state === 'packed' &&
          btn('Dispatch', () =>
            p.serialized
              ? edit('Serial numbers, one per line', { serials: 'long' }, (d) =>
                save('dispatch', { serials: d.serials.trim().split(/\s+/) }, o.id),
              )
              : save('dispatch', {}, o.id),
          ),
          warehouse && o.state === 'dispatched' && act('Deliver', 'deliver', o.id),
          (warehouse || sales) &&
          ['shortage', 'packed', 'reserved'].includes(o.state) &&
          btn('Cancel', () => popup('Cancel order?', act('Confirm', 'cancel', o.id))),
          o.state === 'shortage' &&
          (sales || warehouse) &&
          btn('View request', async () => {
            await load('purchase_requests');
            popup(
              'Purchase requests',
              ...arr('purchase_requests')
                .filter((x) => x.sales_line_id === l.id)
                .map((x) => el('p', x.code + ' · ' + x.qty + ' · ' + x.state)),
            );
          }),
        ),
      ];
    }),
  );
  if (can('buy'))
    $('main table').parentElement.replaceWith(
      box(
        'Stock by product',
        ...(stats.stock.length
          ? stats.stock.map((s) => line(name('products', s.product_id), s.available + ' ' + s.unit))
          : [el('p', 'No approved stock yet.')]),
      ),
    );
  if (service || sales || can('overview'))
    $('#tabOrders>div').append(
      box(
        'Sales records',
        ...arr('sold_units').map((x) => line(x.serial_no, x.order_code, x.warranty_until)),
      ),
    );
  const tf = $('#transferForm');
  if (!warehouse) tf.remove();
  else {
    const [src, dest, batch, q] = formFields('#transferForm');
    options(src, arr('branches'), 'Source', me.scope_branch);
    src.disabled = true;
    options(
      dest,
      active('branches').filter((x) => x.id !== me.scope_branch),
      'Destination',
    );
    options(
      batch,
      arr('stock')
        .filter((x) => +x.available > 0)
        .map((x) => [x.batch_id, x.name + ' · ' + x.batch_no]),
      'Choose batch',
    );
    q.step = '.001';
    q.min = '.001';
    batch.onchange = () => {
      const unit = arr('stock').find((s) => s.batch_id == batch.value)?.unit;
      q.parentElement.querySelector('label').textContent =
        'Quantity ' + (unit ? '(' + unit + ') ' : '') + '*';
    };
    batch.onchange();
    submit(tf, () => save('transfer', { destination_id: +dest.value, batch_id: +batch.value, qty: q.value }));
  }
  table(
    can('buy') ? 0 : 1,
    arr('transfers').map((x) => [
      x.code,
      name('branches', x.source_id) + ' → ' + name('branches', x.destination_id) + ' · ' + x.qty,
      badge(x.state),
      line(
        warehouse &&
        x.source_id === me.scope_branch &&
        x.state === 'requested' &&
        act('Dispatch', 'send_transfer', x.id),
        warehouse &&
        x.destination_id === me.scope_branch &&
        x.state === 'dispatched' &&
        act('Confirm receipt', 'receive_transfer', x.id),
      ),
    ]),
  );
}
async function repairs() {
  if (can('audit')) return summary();
  await load('repair_context');
  await load('tickets');
  const ctx = cache.repair_context || { kpis: {}, all_technicians: [], all_leaves: [], all_visits: [] };
  text('#kpiUnresolved', String(ctx.kpis?.unresolved ?? 0));
  text('#kpiAwaitingParts', String(ctx.kpis?.awaiting_parts ?? 0));
  text('#kpiConflicts', String(ctx.kpis?.conflicts_prevented ?? 0));
  text('#kpiOverdue', String(ctx.kpis?.overdue_alerts ?? 0));
  const drawer = $('#ticketDrawer'),
    backdrop = $('#ticketDrawerBackdrop'),
    openBtn = $('#openNewTicketBtn'),
    closeBtn = $('#closeNewTicketBtn');
  const toggleDrawer = (open) => {
    if (!drawer || !backdrop) return;
    drawer.hidden = !open;
    backdrop.hidden = !open;
  };
  if (can('service')) {
    await load('customers sold_units stock products');
    if (openBtn) openBtn.onclick = () => toggleDrawer(true);
    if (closeBtn) closeBtn.onclick = () => toggleDrawer(false);
    if (backdrop) backdrop.onclick = () => toggleDrawer(false);
    const fields = all('#repairIntakeForm input, #repairIntakeForm select, #repairIntakeForm textarea');
    const c = fields[0],
      branchSel = $('#intakeBranch'),
      serviceSel = $('#intakeServiceType'),
      serial = fields[3],
      sale = $('#linkedSale'),
      problem = fields[5],
      urgentChk = $('#intakeUrgent');
    const cust = convert(c, active('customers'), 'Select customer'),
      select = convert(sale, [], 'Automatic lookup');
    select.required = false;
    options(branchSel, active('branches'), 'Select branch', me.scope_branch);
    branchSel.onchange = () => {
      if (branchSel.value && +branchSel.value !== me.scope_branch) switchBranch(+branchSel.value);
    };
    function verify() {
      const sold = arr('sold_units').filter((x) => !cust.value || x.customer_id == cust.value);
      options(
        select,
        sold.map((x) => [x.sales_line_id, x.order_code + ' · ' + x.serial_no]),
        'Automatic lookup',
      );
      const x = sold.find((x) => x.serial_no.toLowerCase() === serial.value.trim().toLowerCase());
      show('#unverifiedWarn', !x);
      text(
        '#equipmentModelBadge',
        x ? [x.equipment_model, x.equipment_category].filter(Boolean).join(' · ') || 'Registered unit' : '—',
      );
      text(
        '#warrantyResultBadge',
        !x
          ? 'UNVERIFIED'
          : x.warranty_until >= new Date().toISOString().slice(0, 10)
            ? 'UNDER WARRANTY'
            : 'OUT OF WARRANTY',
      );
    }
    verify();
    serial.oninput = verify;
    cust.onchange = verify;
    select.onchange = () => {
      if (select.value) serial.value = select.selectedOptions[0].text.split(' · ').pop();
      verify();
    };
    submit($('#repairIntakeForm'), async () => {
      await save('ticket', {
        customer_id: +cust.value,
        serial_no: serial.value,
        problem: problem.value,
        service_type: serviceSel.value,
        urgent: urgentChk.checked,
      });
      toggleDrawer(false);
    });
  } else {
    openBtn?.remove();
    drawer?.remove();
    backdrop?.remove();
  }
  if (can('manage') && !cache.products) await load('stock products');

  const searchInput = $('#ticketSearchInput'),
    branchFilter = options(
      $('#ticketBranchFilter'),
      [...new Set(arr('tickets').map((t) => t.branch).filter(Boolean))].sort().map((b) => [b, b]),
      'All branches',
    ),
    statusFilter = options(
      $('#ticketStatusFilter'),
      ['pending', 'ready', 'assigned', 'in_repair', 'awaiting_parts', 'completed', 'closed'].map((v) => [
        v,
        label(v),
      ]),
      'All statuses',
    );

  const stack = (...nodes) => {
    const d = el('div', '', 'cell-stack');
    d.append(...nodes.filter(Boolean));
    return d;
  };
  const shortCode = (c) => (c && c.length > 12 ? c.slice(0, 4) + '…' + c.slice(-6) : c || '—');
  const warrantyBadge = (w) => {
    const txt = w === 'valid' ? 'UNDER WARRANTY' : w === 'expired' ? 'OUT OF WARRANTY' : 'UNVERIFIED';
    const cls = w === 'valid' ? 'valid' : w === 'expired' ? 'expired' : 'unverified';
    return el('span', txt, 'badge-pill badge-warranty-' + cls);
  };
  const stateBadge = (s) => el('span', label(s), 'badge-pill badge-state-' + (s || 'pending'));

  let page = 1;
  const pageSize = 10;

  function showDetails(x) {
    return (async () => {
      await load(can('field') ? 'visits' : 'ticket_history');
      popup(
        x.code,
        el('p', 'Customer: ' + (x.customer || '—') + ' · Branch: ' + (x.branch || '—')),
        el('p', 'Unit: ' + (x.equipment_model || '—') + ' · Serial: ' + x.serial_no),
        el('p', 'Issue: ' + x.problem),
        x.resolution_notes ? el('p', 'Resolution: ' + x.resolution_notes) : null,
        ...arr('ticket_history')
          .filter((y) => y.ticket_id === x.id)
          .map((y) => el('p', y.changed_at + ' · ' + label(y.state))),
        ...arr('visits')
          .filter((y) => y.ticket_id === x.id)
          .map((y) => el('p', y.starts_at + ' UTC · ' + y.vehicle)),
      );
    })();
  }

  function actionCell(x) {
    const wrap = el('div', '', 'repair-actions');
    if ((can('manage') || can('service')) && x.state !== 'closed') {
      wrap.append(btn('Manage', () => dispatchModal(x, ctx), 'action primary'));
    }
    const menuWrap = el('div', '', 'more-menu-wrap');
    const menu = el('div', '', 'more-menu');
    menu.hidden = true;
    const addItem = (txt, fn) => {
      const b = el('button', txt);
      b.type = 'button';
      click(b, () => {
        menu.hidden = true;
        return fn();
      });
      menu.append(b);
    };
    addItem('Details', () => showDetails(x));
    if (can('service')) {
      addItem('File complaint', () =>
        edit(
          'Product complaint',
          { batch_id: arr('stock').map((s) => [s.batch_id, s.batch_no]), issue: 'long' },
          (d) => save('complaint', { ...d, ticket_id: x.id, customer_id: x.customer_id }),
        ),
      );
    }
    if (can('manage') && x.state === 'pending') {
      addItem('Approve warranty', () => save('warranty', { decision: 'approve' }, x.id));
      addItem('Reject warranty', () => save('warranty', { decision: 'reject' }, x.id));
    }
    if (can('service') && x.state === 'completed') {
      addItem('Close ticket', () => save('close_ticket', {}, x.id));
    }
    if (can('field')) addItem('My visits', () => render('06', 'visits'));

    const moreBtn = el('button', '⋯', 'more-menu-btn');
    moreBtn.type = 'button';
    moreBtn.setAttribute('aria-label', 'More actions');
    moreBtn.onclick = (e) => {
      e.stopPropagation();
      const wasHidden = menu.hidden;
      all('.more-menu').forEach((m) => (m.hidden = true));
      menu.hidden = !wasHidden;
    };
    menuWrap.append(moreBtn, menu);
    wrap.append(menuWrap);
    return wrap;
  }

  document.addEventListener('click', () => all('.more-menu').forEach((m) => (m.hidden = true)), {
    passive: true,
  });

  function draw() {
    const q = (searchInput?.value || '').trim().toLowerCase();
    const bVal = branchFilter?.value || '';
    const sVal = statusFilter?.value || '';
    const filtered = arr('tickets').filter((x) => {
      if (bVal && x.branch !== bVal) return false;
      if (sVal && x.state !== sVal) return false;
      if (
        q &&
        ![x.code, x.branch, x.customer, x.serial_no, x.equipment_model, x.problem, x.assigned_tech_name]
          .join(' ')
          .toLowerCase()
          .includes(q)
      )
        return false;
      return true;
    });

    const total = filtered.length;
    const totalPages = Math.max(1, Math.ceil(total / pageSize));
    if (page > totalPages) page = totalPages;
    const start = (page - 1) * pageSize;
    const rows = filtered.slice(start, start + pageSize);

    table(
      0,
      rows.map((x) => {
        const codeRow = el('div', '', '');
        codeRow.append(el('span', shortCode(x.code), 'cell-mono'));
        if (x.urgent) codeRow.append(el('span', 'URGENT', 'badge-pill badge-urgent'));
        const issue = el('span', x.problem, 'cell-sub issue-clamp');
        issue.title = x.problem || '';
        return [
          stack(codeRow, el('span', x.branch || '—', 'cell-title'), el('span', x.customer || '—', 'cell-sub')),
          stack(
            el('span', x.equipment_model || 'Unregistered unit', 'cell-title'),
            el('span', x.serial_no || '—', 'cell-mono'),
            issue,
          ),
          stack(
            warrantyBadge(x.warranty_result),
            el('span', x.service_type || label(x.coverage), 'cell-sub'),
          ),
          stack(
            el('span', x.assigned_tech_name || 'Unassigned', 'cell-title'),
            x.msu_unit || x.scheduled_date
              ? el('span', [x.msu_unit, x.scheduled_date].filter(Boolean).join(' · '), 'cell-sub')
              : null,
          ),
          stateBadge(x.state),
          actionCell(x),
        ];
      }),
    );

    text(
      '#repairPageInfo',
      total ? `Showing ${start + 1}–${Math.min(start + pageSize, total)} of ${total} tickets` : '0 tickets',
    );
    text('#repairPageNum', `Page ${page} of ${totalPages}`);
    if ($('#repairPrevBtn')) $('#repairPrevBtn').disabled = page <= 1;
    if ($('#repairNextBtn')) $('#repairNextBtn').disabled = page >= totalPages;
  }

  if (searchInput)
    searchInput.oninput = () => {
      page = 1;
      draw();
    };
  if (branchFilter)
    branchFilter.onchange = () => {
      page = 1;
      draw();
    };
  if (statusFilter)
    statusFilter.onchange = () => {
      page = 1;
      draw();
    };
  if ($('#repairPrevBtn'))
    $('#repairPrevBtn').onclick = () => {
      if (page > 1) {
        page--;
        draw();
      }
    };
  if ($('#repairNextBtn'))
    $('#repairNextBtn').onclick = () => {
      page++;
      draw();
    };
  draw();
}
function dispatchModal(ticket, ctx) {
  const f = el('form');
  const todayStr = new Date().toISOString().slice(0, 10);
  const dateInput = el('input');
  dateInput.type = 'date';
  dateInput.value = ticket.scheduled_date || todayStr;

  const techSel = el('select');
  const conflictWarn = el('p', '', 'error');
  conflictWarn.hidden = true;
  const specWarn = el('p', '');
  specWarn.hidden = true;

  const msuSel = options(
    el('select'),
    ['MSU-01', 'MSU-02', 'MSU-03', 'MSU-04', 'MSU-05', 'MSU-06'].map((u) => [u, u]),
    'Select MSU',
    ticket.msu_unit || 'MSU-01',
  );

  const stockByProduct = {};
  for (const s of arr('stock')) {
    stockByProduct[s.product_id] = (stockByProduct[s.product_id] || 0) + Number(s.available || 0);
  }
  const partSel = options(
    el('select'),
    active('products').map((p) => [p.id, `${p.name} (Avail: ${stockByProduct[p.id] || 0})`]),
    'None / No part needed',
  );
  const qtyInput = el('input');
  qtyInput.type = 'number';
  qtyInput.min = '1';
  qtyInput.value = '1';
  const stockWarn = el('p', '');
  stockWarn.hidden = true;

  const statusSel = options(
    el('select'),
    ['ready', 'assigned', 'in_repair', 'awaiting_parts', 'completed'].map((s) => [s, label(s)]),
    'Select status',
    ticket.state === 'pending' ? 'assigned' : ticket.state,
  );

  const notesInput = el('textarea');
  notesInput.rows = 3;
  notesInput.placeholder = 'Required when marking Completed (syncs to digital logbook, +90 days next due)';
  notesInput.value = ticket.resolution_notes || '';

  const submitBtn = el('button', 'Save Dispatch & Service', 'action primary');

  function getConflict(techId, date) {
    if (!techId || !date) return null;
    const leave = (ctx.all_leaves || []).find(
      (l) => l.technician_id == techId && l.starts_at.slice(0, 10) <= date && l.ends_at.slice(0, 10) >= date,
    );
    if (leave) return 'Conflict: On HR Leave';
    const visit = (ctx.all_visits || []).find(
      (v) => v.technician_id == techId && v.ticket_id != ticket.id && v.scheduled_date === date,
    );
    if (visit) return 'Conflict: Assigned to ' + (visit.branch_name || 'another branch');
    return null;
  }

  function refreshTechs() {
    const d = dateInput.value;
    const prev = techSel.value || ticket.assigned_technician_id || '';
    techSel.replaceChildren(new Option('Select technician…', ''));
    for (const t of ctx.all_technicians || []) {
      const c = getConflict(t.id, d);
      const opt = new Option(
        `${t.full_name} (${t.branch_name})${c ? ' — ' + c : ''}`,
        String(t.id),
      );
      if (c) opt.disabled = true;
      techSel.add(opt);
    }
    if (prev) techSel.value = String(prev);
    checkWarnings();
  }

  function checkWarnings() {
    const techId = +techSel.value;
    const c = getConflict(techId, dateInput.value);
    conflictWarn.textContent = c || '';
    conflictWarn.hidden = !c;
    submitBtn.disabled = Boolean(c);
    const tech = (ctx.all_technicians || []).find((t) => t.id === techId);
    const cat = (ticket.equipment_category || '').toLowerCase();
    if (tech && cat && tech.skills?.length && !tech.skills.some((s) => s.toLowerCase().includes(cat))) {
      specWarn.textContent = `Specialization note: ${tech.full_name} skills (${tech.skills.join(', ')}) do not explicitly match ${ticket.equipment_category}.`;
      specWarn.hidden = false;
    } else {
      specWarn.hidden = true;
    }
    const pid = +partSel.value;
    if (pid && (stockByProduct[pid] || 0) < Number(qtyInput.value || 1)) {
      stockWarn.textContent = 'Out of stock in this branch. You may set status to Awaiting Parts.';
      stockWarn.hidden = false;
    } else {
      stockWarn.hidden = true;
    }
  }

  dateInput.onchange = refreshTechs;
  techSel.onchange = checkWarnings;
  partSel.onchange = checkWarnings;
  qtyInput.oninput = checkWarnings;

  const wrap = (lbl, node) => {
    const l = el('label', lbl);
    l.append(node);
    return l;
  };
  f.append(
    wrap('Scheduled Date', dateInput),
    wrap('Field Technician', techSel),
    conflictWarn,
    specWarn,
    wrap('Mobile Service Unit', msuSel),
    wrap('Replacement Part', partSel),
    wrap('Part Quantity', qtyInput),
    stockWarn,
    wrap('Service Status *', statusSel),
    wrap('Resolution / Diagnostic Notes', notesInput),
    submitBtn,
  );
  refreshTechs();
  submit(f, () =>
    save(
      'dispatch_service',
      {
        status: statusSel.value,
        technician_id: techSel.value ? +techSel.value : null,
        scheduled_date: dateInput.value || null,
        msu_unit: msuSel.value || null,
        part_product_id: partSel.value ? +partSel.value : null,
        part_qty: partSel.value ? String(qtyInput.value || 1) : null,
        resolution_notes: notesInput.value || null,
      },
      ticket.id,
    ),
  );
  popup('Dispatch & Service · ' + ticket.code, f);
}
async function assignment(ticket) {
  await load('skills technicians assets');
  edit(
    'Schedule ' + ticket.code,
    { estimated_minutes: 'number', 'skill_ids?': 'text' },
    async (d) => {
      const skill_ids = d.skill_ids ? d.skill_ids.split(',').map(Number) : [];
      await api('requirements', { estimated_minutes: d.estimated_minutes, skill_ids }, ticket.id);
      const { suggestion: s } = await api('suggest', undefined, ticket.id);
      if (!s)
        return popup(
          'No eligible slot',
          el('p', 'Check shifts, leave, required skills, vehicle maintenance and existing visits.'),
        );
      popup(
        'Confirm suggested visit',
        el('p', find('technicians', s.technician_id).full_name + ' · ' + name('assets', s.vehicle_id)),
        el('p', s.starts_at + ' – ' + s.ends_at + ' UTC'),
        act('Assign', 'assign', ticket.id, s),
      );
    },
    { estimated_minutes: ticket.estimated_minutes || 60 },
  );
  $('form', modal).prepend(
    el(
      'p',
      'Required skills (comma-separated IDs): ' +
      (arr('skills')
        .map((x) => x.id + ' ' + x.name)
        .join(', ') || 'None registered'),
    ),
  );
}
function schedulingQueue(panel, hr, manage, visits) {
  panel.replaceChildren();
  const conflicts = visits.filter((visit) => visit.conflict_flagged);
  if (conflicts.length) {
    const alert = el('details', '', 'schedule-alert');
    alert.append(el('summary', 'Schedule conflicts (' + conflicts.length + ')'));
    for (const visit of conflicts)
      alert.append(el('p', [visit.ticket, visit.starts_at + ' UTC', visit.conflict_reason].filter(Boolean).join(' · ')));
    panel.append(alert);
  }
  if (hr) {
    if (!conflicts.length) panel.append(el('p', 'No schedule conflicts.'));
    return;
  }

  const overdue = arr('assets').filter((a) => a.flag === 'overdue' && a.asset_type === 'vehicle');
  if (overdue.length) {
    const maintenance = el('div', '', 'schedule-maintenance');
    maintenance.append(el('strong', 'Overdue vehicle maintenance (' + overdue.length + ')'),
      el('span', overdue.map((a) => a.code).join(', ')), btn('Open maintenance', () => render('09')));
    panel.append(maintenance);
  }

  const tickets = arr('tickets').filter((ticket) => ticket.state === 'ready');
  const heading = el('h2', 'Awaiting Technician Assignment');
  heading.append(el('span', String(tickets.length)));
  panel.append(heading);
  if (!tickets.length) {
    panel.append(el('p', 'No repairs waiting for assignment.'));
    return;
  }

  const grid = el('div', '', 'schedule-grid');
  for (const ticket of tickets) {
    const card = btn('', () => {
      if (manage) return assignment(ticket);
      popup(ticket.code, el('p', [ticket.customer, ticket.branch].filter(Boolean).join(' · ')),
        el('p', ticket.equipment_model || ticket.serial_no), el('p', ticket.problem));
    }, 'schedule-card');
    card.append(el('strong', ticket.customer || ticket.branch || 'Repair request'),
      el('span', ticket.equipment_model || ticket.problem || ticket.serial_no, 'schedule-description'),
      el('code', ticket.code), el('span', manage ? 'Assign technician →' : 'View details →', 'schedule-link'));
    grid.append(card);
  }
  panel.append(grid);
  if (tickets.length > 6) {
    const toggle = btn('', () => display(!expanded));
    let expanded = false;
    function display(all) {
      expanded = all;
      Array.from(grid.children).slice(6).forEach((card) => card.hidden = !all);
      toggle.textContent = all ? 'Show fewer' : 'Show all ' + tickets.length + ' tickets';
      toggle.setAttribute('aria-expanded', String(all));
    }
    display(false);
    panel.append(toggle);
  }
}

async function schedule() {
  if (can('audit')) return summary();
  const hr = can('hr'),
    field = can('field'),
    manage = can('manage');
  tabs(field ? ['visits'] : hr ? ['hr', 'assignment'] : ['assignment']);
  text('#tabAssignment th:last-child', 'Schedule');
  await load('visits');
  const v = arr('visits');
  if (!field) {
    await load('technicians skills attendance technician_skills leave_periods technician_shifts');
    if (!hr) await load('tickets assets');
    schedulingQueue($('#scheduleQueue'), hr, manage, v);
    table(
      0,
      arr('technicians').map((t) => {
        const mine = (n) => arr(n).filter((x) => x.technician_id === t.id);
        return [
          t.full_name,
          mine('attendance')[0]?.status || 'No attendance',
          mine('technician_skills')
            .map((x) => name('skills', x.skill_id))
            .join(', ') || '—',
          mine('visits')[0]?.vehicle || '—',
          btn('Schedule', () =>
            popup(
              t.full_name,
              ...[...mine('technician_shifts'), ...mine('leave_periods'), ...mine('visits')].map((x) =>
                el('p', (x.state || 'Shift') + ' · ' + x.starts_at + ' – ' + x.ends_at),
              ),
            ),
          ),
        ];
      }),
    );
    $('#tabAssignment>div').append(
      box(
        'Visits · UTC',
        ...v.map((x) =>
          line(
            x.ticket,
            x.starts_at,
            x.vehicle,
            badge(x.state),
            x.conflict_flagged &&
              el('span', x.conflict_reason || 'Schedule conflict', 'badge-pill badge-warranty-unverified'),
            manage && x.state === 'assigned' && act('Unassign', 'unassign', x.id),
          ),
        ),
      ),
    );
  }
  if (hr) {
    await load('employees');
    const [tech, state, skill] = formFields('#tabHr');
    options(tech, active('technicians'), 'Technician');
    options(state, [
      ['present', 'Present'],
      ['absent', 'Absent'],
      ['approved', 'Approved leave'],
      ['shift', 'Shift'],
      ['skill', 'Qualification'],
    ]);
    const sk = convert(skill, arr('skills'), 'Skill');
    const area = $('#tabHr>div');
    area.append(
      line(
        btn('Add technician', () =>
          edit('Technician', { employee_id: active('employees') }, (d) => save('technicians', d)),
        ),
        btn('Add skill', () => edit('Qualification', { name: 'text' }, (d) => save('skills', d))),
      ),
    );
    click($('#tabHr>div>button'), () => {
      const technician_id = +tech.value;
      if (!technician_id || !state.value) throw Error('Choose a technician and record type.');
      if (state.value === 'skill') {
        if (!sk.value) throw Error('Choose a qualification.');
        return edit(
          'Qualification',
          { valid_from: 'date', 'valid_until?': 'date', 'renewal_on?': 'date' },
          (d) => save('technician_skills', { technician_id, skill_id: +sk.value, ...d }),
        );
      }
      if (['approved', 'shift'].includes(state.value))
        return edit(label(state.value), { starts_at: 'datetime-local', ends_at: 'datetime-local' }, (d) =>
          save(state.value === 'shift' ? 'technician_shifts' : 'leave_periods', {
            technician_id,
            state: 'approved',
            ...d,
          }),
        );
      edit('Attendance', { work_date: 'date' }, (d) => {
        const old = arr('attendance').find(
          (x) => x.technician_id === technician_id && x.work_date === d.work_date,
        );
        return save(
          'attendance',
          { technician_id, status: state.value, ...d },
          old?.id,
          old ? 'PATCH' : 'POST',
        );
      });
    });
    area.append(
      box(
        'Approved leave',
        ...arr('leave_periods')
          .filter((x) => x.state === 'approved')
          .map((x) =>
            line(
              find('technicians', x.technician_id).full_name,
              x.starts_at,
              x.ends_at,
              btn('Cancel leave', () => save('leave_periods', { state: 'cancelled' }, x.id, 'PATCH')),
            ),
          ),
      ),
    );
  } else $('#tabHr').remove();
  if (field) {
    const [visit, parts, result] = formFields('#tabVisits');
    options(
      visit,
      v.filter((x) => x.state === 'started').map((x) => [x.id, x.ticket + ' · ' + x.customer]),
      'Started visit',
    );
    $('#tabVisits').prepend(
      box(
        'My visits · UTC',
        ...v.map((x) =>
          line(
            x.ticket,
            x.customer,
            x.starts_at,
            x.vehicle,
            badge(x.state),
            x.state === 'assigned' && act('Start visit', 'start_visit', x.id),
          ),
        ),
      ),
    );
    click($('#tabVisits>div:last-child>button'), () =>
      save('report', { parts_used: parts.value, work_result: result.value }, +visit.value),
    );
  } else $('#tabVisits').remove();
}
async function purchases() {
  if (can('audit')) return summary();
  await load('suppliers purchase_orders purchase_lines products');
  if (!can('inspect')) await load('purchase_requests');
  const po = $('#poForm'),
    recv = $('#recvForm');
  let selected = [];
  if (can('buy')) {
    const [supplier, q, date] = formFields('#poForm');
    options(supplier, active('suppliers'), 'Supplier');
    const group = el('label', 'Product', 'extra');
    po.insertBefore(group, supplier.parentElement);
    const p = pick(group, active('products'), 'Product');
    p.required = true;
    p.onchange = () => {
      const unit = find('products', p.value).unit;
      q.parentElement.querySelector('label').textContent =
        'Quantity ' + (unit ? '(' + unit + ') ' : '') + '*';
    };
    p.onchange();
    q.step = '.001';
    q.min = '.001';
    submit(po, () =>
      save('purchase', {
        supplier_id: +supplier.value,
        expected_on: date.value,
        product_id: +p.value,
        qty: q.value,
        request_ids: selected,
      }),
    );
    const open = arr('purchase_requests').filter((x) => x.state === 'open');
    const checks = open.map((x) => {
      const n = el('input');
      n.type = 'checkbox';
      n.onchange = () => {
        const rows = open.filter((_, i) => checks[i].checked);
        if (new Set(rows.map((x) => x.product_id)).size > 1) {
          n.checked = false;
          return notify('Choose one product per order.', true);
        }
        selected = rows.map((x) => x.id);
        p.disabled = q.disabled = !!selected.length;
        if (rows.length) {
          p.value = x.product_id;
          q.value = rows.reduce((t, x) => t + Number(x.qty), 0);
          p.onchange();
        }
      };
      return n;
    });
    if (open.length) group.append(...open.map((x, i) => line(checks[i], x.code + ' · ' + x.qty)));
    po.append(
      btn('Reorder policy', () =>
        edit(
          'Stock policy',
          { product_id: active('products'), reorder_point: 'qty', target_qty: 'qty' },
          (d) => save('stock_policies', d),
        ),
      ),
    );
  } else po.remove();
  if (can('warehouse')) {
    const [sel, batch, q, expiry, loc] = formFields('#recvForm');
    options(
      sel,
      arr('purchase_lines')
        .filter((x) => +x.received < +x.qty)
        .map((x) => [x.id, name('purchase_orders', x.po_id) + ' · ' + x.product]),
      'Open purchase order',
    );
    options(loc, arr('branches'), 'Location', me.scope_branch);
    loc.disabled = true;
    q.step = '.001';
    q.min = '.001';
    submit(recv, () =>
      save('receive', {
        po_line_id: +sel.value,
        batch_no: batch.value,
        qty: q.value,
        expiry_on: expiry.value || null,
      }),
    );
  } else recv.remove();
  table(0, [
    ...arr('purchase_orders').map((x) => [
      x.code,
      x.supplier +
      ' · ' +
      arr('purchase_lines')
        .filter((l) => l.po_id === x.id)
        .map((l) => l.product + ' ' + l.received + '/' + l.qty)
        .join(),
      x.expected_on,
      badge(x.state),
    ]),
    ...arr('purchase_requests').map((x) => [
      x.code,
      name('products', x.product_id) + ' × ' + x.qty,
      '—',
      badge(x.state),
    ]),
  ]);
}
async function quality() {
  if (can('audit')) return summary();
  await load('stock suppliers');
  const inspect = can('inspect'),
    service = can('service');
  if (!service) await load('receipts supplier_returns');
  if (!can('warehouse')) await load('complaints nonconformances');
  const [check, log] = all('main h2');
  text(
    'main section:first-child>div>span',
    'Near expiry · ' +
    (stats.near_expiry ??
      arr('stock').filter(
        (x) => x.expiry_on && !+x.expired && Date.parse(x.expiry_on) - Date.now() < 2592000000,
      ).length),
  );
  table(
    0,
    arr('stock').map((x) => [
      x.batch_no,
      name('suppliers', x.supplier_id) + ' · ' + (x.expiry_on || 'Undated'),
      badge(+x.expired ? 'Expired' : x.quality_state),
    ]),
  );
  if (inspect) {
    check.textContent = 'Inspection checklist';
    const sel = pick(
      check,
      arr('receipts')
        .filter((x) => x.quality_state === 'hold')
        .map((x) => [x.id, x.batch_no + ' · ' + x.code]),
      'Select held receipt',
    );
    const [p, s, e, f] = all('main input[type=checkbox]');
    sel.onchange = () => {
      for (const n of [p, s, e, f]) n.checked = false;
      $('#rejectReason').value = '';
    };
    for (const [id, result] of [
      ['passBatchBtn', 'approved'],
      ['rejectBatchBtn', 'rejected'],
    ])
      click($('#' + id), () => {
        if (!sel.value) throw Error('Select a held receipt.');
        if (result === 'approved' && !e.checked) throw Error('Verify expiry before release.');
        return save(
          'inspect',
          {
            packaging_ok: p.checked,
            specifications_ok: s.checked,
            functionality_ok: f.checked,
            result,
            rejection_reason: $('#rejectReason').value,
          },
          +sel.value,
        );
      });
  } else check.parentElement.remove();
  const body = log.parentElement;
  body.replaceChildren(log);
  if (can('warehouse')) {
    log.textContent = 'Supplier returns';
    paginateList(body, arr('supplier_returns').map((x) =>
        line(
          find('receipts', x.receipt_id).batch_no,
          badge(x.state),
          x.state === 'pending' && act('Confirm return', 'return', x.id),
        )));
  } else {
    if (service) {
      await load('customers');
      body.append(
        btn('New complaint', () =>
          edit(
            'Complaint',
            {
              customer_id: active('customers'),
              batch_id: arr('stock').map((x) => [x.batch_id, x.batch_no]),
              issue: 'long',
            },
            (d) => save('complaint', d),
          ),
        ),
      );
    }
    const rows = arr('complaints').map((x) =>
        line(
          x.code,
          x.issue,
          x.batch_no,
          name('suppliers', x.supplier_id),
          badge(x.state),
          x.state === 'open' &&
          btn('Raise nonconformance', () =>
            edit(x.code, { details: 'long' }, (d) => save('nonconformance', d, x.id)),
          ),
          x.state === 'open' && act('Close complaint', 'close_complaint', x.id),
        ));
    rows.push(...arr('nonconformances').map((x) =>
        line(
          x.code,
          x.details,
          badge(x.state),
          inspect && x.state === 'open' && act('Resolve', 'resolve', x.id),
        )));
    paginateList(body, rows);
  }
}
async function expiry() {
  await load('stock products');
  const title = $('main h1');
  if (title) title.textContent = 'Batch & Expiry';
  const near = arr('stock').filter((x) => x.expiry_on).sort((a,b) => a.expiry_on.localeCompare(b.expiry_on));
  table(0, near.map((x) => [
    x.batch_no,
    name('products', x.product_id),
    x.expiry_on,
    x.available + ' ' + (x.unit || ''),
    badge(+x.expired ? 'Blocked' : x.quality_state),
    +x.expired ? badge('Expired stock blocked') : btn('Issue earliest first', async () => {
      ss.expiryProduct = String(x.product_id);
      await render('04');
    }),
  ]));
  const heads = all('main table thead th');
  ['Batch','Product','Expiry','Available','Status','Action'].forEach((v,i)=>{if(heads[i]) heads[i].textContent=v;});
}
async function maintenance() {
  if (can('audit')) return summary();
  await load('assets work_orders');
  const open = arr('work_orders').filter((w) => w.state === 'open');
  table(
    0,
    arr('assets').map((a) => [
      a.code + ' · ' + a.name,
      a.interval_days + ' days',
      (a.last_service_on || '—') + ' → ' + a.next_due_on,
      line(
        badge(a.flag),
        can('maintain') &&
        !open.some((w) => w.asset_id === a.id) &&
        act('Open work order', 'open_work', a.id),
      ),
    ]),
  );
  const form = $('#woForm');
  if (!can('maintain')) return form.remove();
  text('h2', 'Close work order', form);
  const w = pick(
    $('h2', form),
    open.map((x) => [x.id, x.code + ' · ' + name('assets', x.asset_id)]),
    'Open work order',
  );
  w.required = true;
  submit(form, () =>
    save('close_work', { work_performed: $('#woWork').value, completed_on: $('#woDate').value }, +w.value),
  );
  $('main table').parentElement.after(
    btn('Register asset', () =>
      edit(
        'Asset',
        {
          code: 'text',
          name: 'text',
          asset_type: [
            ['vehicle', 'Vehicle'],
            ['equipment', 'Equipment'],
          ],
          interval_days: 'number',
          'last_service_on?': 'date',
          next_due_on: 'date',
        },
        (d) => save('assets', d),
      ),
    ),
  );
}
async function admin() {
  const manage = can('admin');
  tabs(manage ? ['users', 'ref', 'audit'] : ['audit']);
  await load('audit_events');
  table(
    1,
    arr('audit_events').map((x) => [
      x.occurred_at,
      x.actor_label + ' · ' + (x.role_label || '—'),
      x.action_code + ' · ' + (x.record_key || x.screen),
    ]),
  );
  show('#tempPwdPanel', false);
  if (!manage) {
    $('#tabUsers').remove();
    $('#tabRef').remove();
    return;
  }
  await load('users registrations roles reset_requests employees products customers suppliers');
  await load('permissions role_permissions');
  const rolePerms = box('Role permissions');
  paginateList(rolePerms, arr('roles').map((r) => {
    const ids = arr('role_permissions').filter((x) => x.role_id === r.id).map((x) => x.permission_id);
    const codes = arr('permissions').filter((x) => ids.includes(x.id)).map((x) => x.code).sort();
    return line(el('strong', r.name), el('span', codes.join(' · ') || 'No permissions'));
  }));
  $('#tabAudit').append(rolePerms);
  const search = $('input[type=search]'),
    filter = options(
      $('#tabUsers select'),
      ['active', 'pending', 'locked', 'rejected', 'deactivated'].map((s) => [s, label(s)]),
      'All statuses',
    );
  const account = { role_id: arr('roles'), branch_id: active('branches') };
  click($('#tabUsers button'), () =>
    edit('Create user', { employee_no: 'text', username: 'text', work_email: 'email', ...account }, (d) =>
      save('create_user', d),
    ),
  );
  function draw() {
    table(
      0,
      arr('users')
        .filter(
          (x) =>
            (!filter.value || filter.value === x.state) &&
            [x.full_name, x.employee_no, x.username, x.work_email]
              .join(' ')
              .toLowerCase()
              .includes(search.value.toLowerCase()),
        )
        .map((x) => [
          x.full_name + ' · ' + x.employee_no,
          x.role + ' · ' + name('branches', x.branch_id),
          badge(x.state),
          line(
            x.state === 'locked' && act('Unlock', 'unlock', x.id),
            x.can_resend && act('Resend email', 'resend_account', x.id),
            x.state === 'active' &&
            btn('Change role', () => edit('Role and branch', account, (d) => save('role', d, x.id), x)),
            x.state === 'active' &&
            btn('Deactivate', () =>
              popup('Deactivate ' + x.full_name + '?', act('Confirm', 'deactivate', x.id)),
            ),
          ),
        ]),
    );
  }
  search.oninput = draw;
  filter.onchange = draw;
  draw();
  const registrations = arr('registrations').filter((x) => x.state === 'pending');
  const regQueue = box(
    'Pending account requests',
    ...registrations.map((x) => {
      const actions = el('div', '', 'request-actions');
      actions.append(
        badge(x.employee_match ? 'directory_verified' : 'unverified'),
        btn('Review & verify', () =>
          popup(
            'Verify account request',
            el('p', 'Full name: ' + x.submitted_name),
            el('p', 'Employee ID: ' + (x.employee_no || '—')),
            el('p', 'Username: ' + (x.username || '—')),
            el('p', 'Gmail: ' + (x.work_email || '—')),
            el('p', 'Requested: ' + x.requested_role + ' · ' + x.requested_branch),
            el(
              'p',
              x.employee_match
                ? 'Directory match: ' + x.employee_name
                : 'Employee ID not found in active directory for this branch. Add them in Reference Data before approving.',
            ),
            line(
              x.employee_match && act('Verify & create account', 'approve', x.id),
              btn('Reject', () =>
                edit('Reject account request', { 'reason?': 'long' }, (d) => save('reject', d, x.id)),
              ),
            ),
          ),
        ),
      );
      const row = line(
        el(
          'span',
          [
            x.submitted_name + ' · ' + (x.employee_no || '—'),
            x.work_email || '—',
            x.requested_role + ' · ' + x.requested_branch,
          ].join(' · '),
          'request-info',
        ),
        actions,
      );
      row.classList.add('request-row');
      return row;
    }),
    registrations.length ? '' : 'No pending account requests.',
  );
  $('#tempPwdPanel').before(regQueue);
  const requests = arr('reset_requests').filter((x) => x.state === 'pending');
  function verifyRequest(x) {
    const panel = $('#tempPwdPanel'),
      id = $('#companyIdCheckedChk'),
      identity = $('#identityVerifiedChk'),
      generate = $('#genTempPwdBtn');
    panel.hidden = false;
    show('#tempPwdResult', false);
    id.checked = identity.checked = false;
    id.disabled = identity.disabled = false;
    generate.disabled = true;
    const details = [
      x.submitted_name + ' · ' + x.employee_no,
      x.work_email,
      name('roles', x.role_id) + ' · ' + name('branches', x.branch_id),
      x.contact_email,
    ];
    all('#tempPwdPanel>div:nth-of-type(2)>div>span:last-child').forEach(
      (n, i) => (n.textContent = details[i]),
    );
    id.onchange = identity.onchange = () => (generate.disabled = !(id.checked && identity.checked));
    click(generate, async () => {
      const out = await api(
        'temporary',
        { request_id: x.id, id_checked: id.checked, identity_verified: identity.checked },
        x.user_id,
      );
      text('#generatedPwdValue', out.temporary_password);
      text(
        '#tempPwdResult [data-design-text-token="body-sm"]',
        'Hand over privately after identity verification. The user must change this password on first login.',
      );
      show('#tempPwdResult', true);
      generate.disabled = id.disabled = identity.disabled = true;
      click($('#copyTempPwdBtn'), async () => {
        await navigator.clipboard.writeText(out.temporary_password);
        text('#copyBtnLabel', 'Copied');
      });
      panel.append(btn('Done', () => render('10', 'users')));
    });
    panel.scrollIntoView({ block: 'center' });
  }
  const queue = box(
    'Password reset requests',
    ...requests.map((x) =>
      line(
        x.submitted_name,
        x.employee_no,
        x.contact_email,
        x.user_id ? btn('Issue temporary password', () => verifyRequest(x)) : 'No account match',
      ),
    ),
    requests.length ? '' : 'No pending requests.',
  );
  $('#tempPwdPanel').before(queue);
  const base = { code: 'text', name: 'text' },
    contact = { ...base, 'email?': 'email', 'phone?': 'text' };
  const specs = {
    branches: { ...base, timezone_name: 'text' },
    products: {
      sku: 'text',
      name: 'text',
      category: 'text',
      unit: 'text',
      expiry_tracked: 'checkbox',
      serialized: 'checkbox',
      warranty_months: 'number',
    },
    customers: { ...contact, 'delivery_address?': 'long' },
    suppliers: contact,
    employees: { employee_no: 'text', full_name: 'text', branch_id: active('branches') },
  };
  const cards = $('#tabRef>div');
  cards.append(cards.firstElementChild.cloneNode(true));
  Object.entries(specs).forEach(([key, spec], i) => {
    const card = cards.children[i],
      title = label(key);
    card.firstElementChild.textContent = title;
    card.lastElementChild.textContent = active(key).length;
    card.role = 'button';
    card.tabIndex = 0;
    card.style.cursor = 'pointer';
    card.onkeydown = (e) => {
      if (e.key === 'Enter') card.click();
    };
    click(card, () =>
      popup(
        title,
        btn('Add', () => edit(title, spec, (d) => save(key, d))),
        ...active(key).map((x) =>
          line(
            x.name || x.full_name,
            btn('Edit', () => edit(title, spec, (d) => save(key, d, x.id, 'PATCH'), x)),
            btn('Archive', () =>
              popup(
                'Archive record?',
                btn('Confirm', () => save(key, {}, x.id, 'DELETE')),
              ),
            ),
          ),
        ),
      ),
    );
  });
}
run(async () => {
  let session;
  try {
    session = await api('session');
  } catch (e) {
    me = null;
  }
  if (session?.scope === 'full') {
    me = session.me;
    branch = '';
    return render('03');
  }
  if (session) {
    ss.mode = session.scope;
    return render(session.scope === 'setup' ? '01f' : '01b');
  }
  await render('01');
});
