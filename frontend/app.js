const API = 'http://localhost:5000';
let U = null, cur = 0, F = null, timer;
const S = {}, H = {}, R = {}; // submissions, households, residents by id
const $ = s => document.querySelector(s);
const e = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
const L = s => s.replace(/_/g, ' ');
const fd = ev => Object.fromEntries(new FormData(ev.target));
const opt = a => a.map(x => `<option value="${x.id}">${e(x.name)}</option>`).join('');
const bdg = s => `<span class="b ${e(s)}">${e(s)}</span>`;
const tbl = (h, rows) => rows.length
  ? `<div class="sc"><table><thead><tr>${h.map(x => `<th>${x}</th>`).join('')}</tr></thead><tbody>${rows.map(r => `<tr>${r.map(c => `<td>${c}</td>`).join('')}</tr>`).join('')}</tbody></table></div>`
  : '<p class="note">Nothing here yet.</p>';

async function api(p, m = 'GET', b) {
  let r, d = {};
  try {
    r = await fetch(`${API}/${p}`, {method: m, credentials: 'include', headers: {'Content-Type': 'application/json'}, body: b ? JSON.stringify(b) : undefined});
    d = await r.json();
  } catch (x) { if (!r) throw new Error('Cannot reach the backend on port 5000. Is it running?'); }
  if (r.status === 401 && U) { U = null; boot(); }
  if (!r.ok) throw new Error(d.error || 'Request failed');
  return d;
}
function toast(t, bad) {
  const x = $('#toast'); x.textContent = (bad ? 'Error: ' : '') + t; x.className = bad ? 'bad show' : 'show';
  clearTimeout(toast.t); toast.t = setTimeout(() => x.className = '', 4500);
}
const try_ = async f => { try { return await f(); } catch (x) { toast(x.message, 1); } };

const A = {
  login: ev => { ev.preventDefault(); return try_(async () => { U = (await api('login', 'POST', fd(ev))).user; shell(); }); },
  out: () => try_(async () => { await api('logout', 'POST'); U = null; boot(); }),
  post: (ev, p) => { ev.preventDefault(); return try_(async () => { await api(p, 'POST', fd(ev)); toast('Saved'); show(); }); },
  do: (p, m = 'POST', b) => try_(async () => { await api(p, m, b); toast('Done'); show(); }),
  del: (t, id) => confirm('Move to the recycle bin?') && A.do(`${t}/${id}`, 'DELETE'),
  ret: id => { const n = prompt('Reason for returning this form'); if (n) A.do(`submissions/${id}/return`, 'POST', {note: n}); },
  edit: id => {
    const h = H[id], v = {};
    for (const k of ['name', 'block', 'lot', 'street', 'purok']) { const n = prompt(L(k), h[k]); if (n === null) return; v[k] = n; }
    A.do(`households/${id}/edit`, 'POST', v);
  },
  find: ev => { ev?.preventDefault(); return try_(async () => {
    const h = await api('search?q=' + encodeURIComponent($('#q').value)), sec = U.role === 'secretary';
    h.forEach(x => { H[x.id] = x; x.members.forEach(m => R[m.id] = m); });
    $('#res').innerHTML = h.map(x => `<div class="card"><h3>${e(x.name)} <small>Purok ${e(x.purok)} · Block ${e(x.block)} Lot ${e(x.lot)} ${e(x.street)}</small></h3>
      ${tbl(['Name', 'Birthdate', 'Sex', 'Contact', 'Login ID', ''], x.members.map(m => [(m.photo ? `<img class="ph" src="${API}/photo/${e(m.photo)}" alt="Photo of ${e(m.first_name)}">` : '') + e(m.first_name + ' ' + m.last_name) + (m.pwd == 1 ? ' <span class="b">PWD</span>' : ''), e(m.birthdate), e(m.sex), e(m.contact), e(m.login_id), sec ? `<button class="l" onclick="A.editRes(${m.id})">Edit</button> <button class="l" onclick="A.del('residents',${m.id})">Delete</button> <button class="l" onclick="A.do('residents/${m.id}/reset')">Reset password</button>` : '']))}
      ${sec ? `<button class="l" onclick="A.edit(${x.id})">Edit address</button> <button class="l" onclick="A.del('households',${x.id})">Delete household</button>` : ''}</div>`).join('') || '<p class="note">No records found.</p>';
  }); },
  editRes: id => {
    const m = R[id], v = {};
    for (const k of ['first_name', 'last_name', 'birthdate', 'sex', 'contact']) { const n = prompt(L(k) + (k == 'birthdate' ? ' (YYYY-MM-DD)' : ''), m[k]); if (n === null) return; v[k] = n; }
    A.do(`residents/${id}/edit`, 'POST', v);
  },
  snap: i => { // optional photo, taken with the device camera; privacy notice first
    if (!F.consent) {
      if (!confirm('Privacy notice: this photo is personal data. It is kept only for barangay census records and is seen only by your barangay staff, under the Data Privacy Act of 2012 (RA 10173). Take the photo only with the resident\'s consent. Continue?')) return;
      F.consent = 1;
    }
    const f = document.createElement('input'); f.type = 'file'; f.accept = 'image/*'; f.capture = 'environment';
    f.onchange = () => f.files[0] && try_(async () => {
      const bmp = await createImageBitmap(f.files[0]), k = Math.min(1, 640 / Math.max(bmp.width, bmp.height)), c = document.createElement('canvas');
      c.width = Math.round(bmp.width * k); c.height = Math.round(bmp.height * k); c.getContext('2d').drawImage(bmp, 0, 0, c.width, c.height);
      F.payload.members[i].photo = (await api('photo', 'POST', {data: c.toDataURL('image/jpeg', 0.7)})).name;
      form(); save();
    });
    f.click();
  },
  backup: () => try_(async () => {
    const r = await fetch(`${API}/backup`, {credentials: 'include'});
    if (!r.ok) throw new Error('Backup failed');
    const a = document.createElement('a'); a.href = URL.createObjectURL(await r.blob()); a.download = 'barangay_census_backup.sql'; a.click();
  }),
  drop: id => confirm('Drop this enumerator? Their login is switched off until you restore them from the recycle bin.') && A.do(`enumerators/${id}`, 'DELETE'),
  purge: (t, id) => confirm('Delete permanently? Only the Super Administrator can bring it back, within 30 days.') && A.do('bin/0/purge', 'POST', {type: t, id}),
  delstaff: id => confirm('Delete this user? The Super Administrator can restore it later.') && A.do(`staff/${id}`, 'DELETE'),
  acct: () => { F = null; $('#main').innerHTML = `<form class="card" onsubmit="A.pw(event)"><h2>${U.must_change ? 'Set your password' : 'My account'}</h2>
    ${U.must_change ? '<p class="note">Privacy notice: we keep your name, birthdate, household details and photo for the barangay census. They are handled under the Data Privacy Act of 2012 (RA 10173) and seen only by your barangay staff. Choose a new password to continue.</p>' : ''}
    <label>Current password<input name="current" type="password" autocomplete="current-password" required></label>
    <label>New password (8+ characters)<input name="new" type="password" minlength="8" autocomplete="new-password" required></label>
    ${U.must_change ? '<label>Your birthdate<input name="birthdate" type="date" required></label>' : ''}<button>Save password</button></form>`; },
  pw: ev => { ev.preventDefault(); return try_(async () => { await api('password', 'POST', fd(ev)); U = (await api('me')).user; toast('Password saved'); shell(); }); },
  open: id => {
    F = {id, payload: id ? JSON.parse(S[id].payload) : {household: {}, members: [{}]}, note: id ? S[id].note : ''};
    F.payload.household ||= {}; F.payload.members ||= [{}];
    form();
  },
  add: () => { F.payload.members.push({}); form(); save(); },
  rm: i => { F.payload.members.splice(i, 1); form(); save(); },
  submit: () => try_(async () => {
    clearTimeout(timer); await flush();
    if (!F.id) throw new Error('Fill in the form first');
    await api(`submissions/${F.id}/submit`, 'POST'); F = null; toast('Submitted for verification'); show();
  }),
  back: () => { F = null; show(); },
};

// ---- census form (enumerator): autosaves a draft on the server
async function flush() {
  try {
    const r = await api('submissions' + (F.id ? '/' + F.id : ''), 'POST', {payload: F.payload});
    F.id = r.id; $('#st').textContent = 'Draft saved ' + new Date().toLocaleTimeString();
  } catch (x) { $('#st').textContent = 'Not saved: ' + x.message; }
}
function save() { clearTimeout(timer); $('#st').textContent = 'Unsaved changes…'; timer = setTimeout(flush, 1200); }
function form() {
  const h = F.payload.household, m = F.payload.members;
  $('#main').innerHTML = `<button class="l" onclick="A.back()">← Back to my forms</button>
  ${F.note ? `<p class="err">Returned by the Secretary: ${e(F.note)}</p>` : ''}
  <div class="card"><h2>Household</h2><div class="g">${['name', 'block', 'lot', 'street', 'purok'].map(k => `<label>${k == 'street' ? 'Street name' : k == 'name' ? 'Household name' : L(k)}<input data-h="${k}" value="${e(h[k])}" ${['block', 'lot', 'purok'].includes(k) ? 'inputmode="numeric" pattern="[0-9]*"' : ''}></label>`).join('')}
  <label>Barangay<input value="${e(U.barangay)}" disabled></label><label>City, province, ZIP<input value="Dasmariñas City, Cavite 4114" disabled></label></div></div>
  ${m.map((r, i) => `<div class="card"><h3>Member ${i + 1} ${m.length > 1 ? `<button class="l" onclick="A.rm(${i})">Remove</button>` : ''}</h3><div class="g">
    ${[['first_name'], ['last_name'], ['birthdate', 'date'], ['contact', 'tel']].map(([k, t = 'text']) => `<label>${L(k)}<input type="${t}" data-m="${i}" data-k="${k}" value="${e(r[k])}"></label>`).join('')}
    <label class="chk"><input type="checkbox" data-m="${i}" data-k="pwd" ${r.pwd ? 'checked' : ''}> PWD (person with disability)</label>
    <label>Sex<select data-m="${i}" data-k="sex">${['', 'Female', 'Male'].map(o => `<option ${r.sex == o ? 'selected' : ''}>${o}</option>`).join('')}</select></label></div>
    <p>${r.photo ? `<img class="ph" src="${API}/photo/${e(r.photo)}" alt="Photo of member ${i + 1}">` : ''}<button class="l" onclick="A.snap(${i})">${r.photo ? 'Retake' : 'Take'} photo (optional)</button></p>
    <p id="dup${i}" aria-live="polite"></p></div>`).join('')}
  <button class="l" onclick="A.add()">+ Add member</button>
  <div class="bar"><span id="st" aria-live="polite">Changes save automatically</span><button onclick="A.submit()">Submit for verification</button></div>`;
}
document.addEventListener('input', ev => {
  const t = ev.target, d = t.dataset;
  if (!F || !d) return;
  if (d.h) F.payload.household[d.h] = t.value; else if (d.m !== undefined) F.payload.members[d.m][d.k] = t.type == 'checkbox' ? t.checked : t.value; else return;
  save();
});
document.addEventListener('change', ev => try_(async () => {
  const t = ev.target, i = t.dataset.m;
  if (!F || i === undefined) return;
  const m = F.payload.members[i];
  if (!(m.first_name && m.last_name && m.birthdate)) return;
  const d = await api('dupcheck', 'POST', m), n = $('#dup' + i);
  n.className = d.score >= 100 ? 'err' : d.score >= 90 ? 'warn' : '';
  n.textContent = d.score >= 100 ? `Exact match with ${d.name}. This form cannot be submitted.` : d.score >= 90 ? `Warning: ${d.score}% similar to ${d.name}. You may continue.` : '';
}));

// ---- views
const V = {
  barangays: async () => `<form class="card row" onsubmit="A.post(event,'barangays')"><label>New barangay<input name="name" required></label><button>Add</button></form>` + tbl(['Barangay'], (await api('barangays')).map(x => [e(x.name)])),
  staff: async () => {
    const [s, b] = await Promise.all([api('staff'), api('barangays')]);
    return `<form class="card" onsubmit="A.post(event,'staff')"><h2>New staff account</h2><div class="g">
      <label>Full name<input name="full_name" required></label><label>Username<input name="username" required></label>
      <label>Password (8+ characters)<input name="password" type="password" minlength="8" required></label>
      <label>Role<select name="role"><option>secretary<option>captain<option>enumerator</select></label>
      <label>Barangay<select name="barangay_id">${opt(b)}</select></label></div><button>Create account</button></form>`
      + tbl(['Name', 'Username', 'Role', 'Barangay', ''], s.map(x => [e(x.full_name), e(x.username), x.role, e(x.barangay), x.role == 'super' ? '' :
        `<select onchange="this.value&&A.do('staff/${x.id}/barangay','POST',{barangay_id:this.value})" aria-label="Move ${e(x.full_name)} to another barangay"><option value="">Edit barangay…</option>${opt(b)}</select> <button class="l" onclick="A.delstaff(${x.id})">Delete user</button>`]));
  },
  deleted: async () => {
    const d = await api('deleted'), btn = (t, x) => `<button onclick="A.do('deleted','POST',{type:'${t}',id:${x.id}})">Restore</button>`;
    return `<p class="note">Records the Secretary deleted permanently stay here for 30 days. Deleted staff stay until restored.</p><h2>Staff</h2>`
      + tbl(['Name', 'Username', 'Role', 'Barangay', 'Deleted', ''], d.users.map(x => [e(x.full_name), e(x.username), x.role, e(x.barangay), e(x.deleted_at), btn('users', x)]))
      + `<h2>Households</h2>` + tbl(['Name', 'Barangay', 'Deleted', ''], d.households.map(x => [e(x.name), e(x.barangay), e(x.deleted_at), btn('households', x)]))
      + `<h2>Residents</h2>` + tbl(['Name', 'Barangay', 'Deleted', ''], d.residents.map(x => [e(x.first_name + ' ' + x.last_name), e(x.barangay), e(x.deleted_at), btn('residents', x)]));
  },
  backup: async () => `<div class="card"><h2>Backup</h2><p>Downloads the whole database as an .sql file. It contains personal data, so store it securely. Photos are not inside it: copy the <code>storage/photos</code> folder too. Restore by importing the file in phpMyAdmin.</p><button onclick="A.backup()">Download backup</button></div>`,
  audit: async () => tbl(['When', 'Role', 'Action', 'Detail'], (await api('audit')).map(x => [e(x.at), e(x.role), e(x.action), e(x.detail)])),
  report: async () => {
    const r = await api('report'), t = (h, a) => tbl([h, 'Residents'], a.map(x => [e(x.k), x.n]));
    return `<div class="stats"><div><b>${r.households}</b>Households</div><div><b>${r.residents}</b>Residents</div></div>
      <div class="g3"><div><h3>By sex</h3>${t('Sex', r.by_sex)}</div><div><h3>By age group</h3>${t('Age', r.by_age)}</div><div><h3>By purok</h3>${t('Purok', r.by_purok)}</div></div>`;
  },
  records: async () => {
    setTimeout(A.find, 0);
    return `<form class="card row" onsubmit="A.find(event)"><label>Search<input id="q" type="search" placeholder="Name, household no., block, lot, street, contact"></label><button>Search</button></form><div id="res"></div>`;
  },
  review: async () => {
    const s = (await api('submissions')).filter(x => x.status != 'draft');
    return s.map(x => {
      const p = JSON.parse(x.payload), h = p.household || {};
      return `<div class="card"><h3>${e(x.enumerator)} · ${e(x.cycle)} ${bdg(x.status)}</h3>
        <p>${e(h.name)} · Purok ${e(h.purok)} · Block ${e(h.block)} Lot ${e(h.lot)} ${e(h.street)}</p>
        <p>${(p.members || []).map(m => e(`${m.first_name} ${m.last_name} (${m.birthdate})`)).join(', ')}</p>
        ${x.status == 'submitted' && U.role == 'secretary' ? `<button onclick="A.do('submissions/${x.id}/verify')">Verify</button> <button class="l" onclick="A.ret(${x.id})">Return</button>` : ''}</div>`;
    }).join('') || '<p class="note">No submitted forms.</p>';
  },
  cycles: async () => {
    const c = await api('cycles'), nx = {Draft: ['Open', 'secretary', 'Open cycle'], Open: ['Closed', 'secretary', 'Close cycle'], Closed: ['Approved', 'captain', 'Approve results']};
    return (U.role == 'secretary' ? `<form class="card row" onsubmit="A.post(event,'cycles')"><label>New cycle name<input name="name" required></label><button>Create</button></form>` : '')
      + tbl(['Cycle', 'Status', ''], c.map(x => { const n = nx[x.status]; return [e(x.name), bdg(x.status), n && n[1] == U.role ? `<button onclick="A.do('cycles/${x.id}/status','POST',{status:'${n[0]}'})">${n[2]}</button>` : '']; }));
  },
  people: async () => {
    return tbl(['Enumerator', 'Recorded households', 'Verified records', ''], (await api('enumerators')).map(x => [e(x.full_name), x.recorded, x.verified, `<button class="l" onclick="A.drop(${x.id})">Drop enumerator</button>`]));
  },
  requests: async () => {
    const r = await api('requests'), res = U.role == 'resident';
    return (res ? `<form class="card" onsubmit="A.post(event,'requests')"><h2>New update request</h2><label>Type<select name="type"><option>Birth<option>Death<option>Transfer<option>Change of details</select></label><label>Details<textarea name="details" required></textarea></label><button>Submit request</button></form>` : '')
      + tbl(res ? ['Type', 'Details', 'Status'] : ['From', 'Type', 'Details', 'Status', ''], r.map(x => res ? [e(x.type), e(x.details), bdg(x.status)]
        : [e(x.full_name), e(x.type), e(x.details), bdg(x.status), x.status == 'pending' ? `<button onclick="A.do('requests/${x.id}/review','POST',{status:'approved'})">Approve</button> <button class="l" onclick="A.do('requests/${x.id}/review','POST',{status:'rejected'})">Reject</button>` : '']))
      + (res ? '' : '<p class="note">After approving, update the record under Records.</p>');
  },
  bin: async () => {
    const b = await api('bin'), btn = (t, x) => `<button onclick="A.do('bin','POST',{type:'${t}',id:${x.id}})">Restore</button> <button class="l" onclick="A.purge('${t}',${x.id})">Delete permanently</button>`;
    return `<p class="note">Logins of people listed here are switched off until you restore them. Items deleted permanently can still be restored by the Super Administrator for 30 days.</p><h2>Households</h2>`
      + tbl(['Name', 'Address', 'Deleted', ''], b.households.map(x => [e(x.name), e(`Block ${x.block} Lot ${x.lot} ${x.street}`), e(x.deleted_at), btn('households', x)]))
      + `<h2>Residents</h2>` + tbl(['Name', 'Household', 'Deleted', ''], b.residents.map(x => [e(x.first_name + ' ' + x.last_name), e(x.household), e(x.deleted_at), btn('residents', x)]))
      + `<h2>Enumerators</h2>` + tbl(['Name', 'Dropped', ''], b.enumerators.map(x => [e(x.full_name), e(x.deleted_at), btn('enumerators', x)]));
  },
  home: async () => '<p class="note">To be expanded in future versions.</p>',
  household: async () => {
    const r = await api('household');
    if (!r.length) return '<p class="note">No household record found.</p>';
    return `<h2>${e(r[0].household_name)}</h2><p>Purok ${e(r[0].purok)} · Block ${e(r[0].block)} Lot ${e(r[0].lot)} ${e(r[0].street)}, Dasmariñas City, Cavite 4114</p>`
      + tbl(['', 'Name', 'Birthdate', 'Sex'], r.map(x => [badge({photo: x.photo, full_name: x.first_name}), e(x.first_name + ' ' + x.last_name), e(x.birthdate), e(x.sex)]));
  },
  forms: async () => {
    const [s, c] = await Promise.all([api('submissions'), api('cycles')]), open = c.find(x => x.status == 'Open');
    s.forEach(x => S[x.id] = x);
    return `<p>${open ? `Open cycle: <b>${e(open.name)}</b>` : '<span class="warn">No census cycle is open. Ask the Secretary.</span>'}</p>
      ${open ? '<button onclick="A.open(0)">New census form</button>' : ''}
      <h2>My forms</h2>` + tbl(['Household', 'Status', 'Note', ''], s.map(x => [e((JSON.parse(x.payload).household || {}).name || '(not set)'), bdg(x.status), e(x.note),
        ['draft', 'returned'].includes(x.status) ? `<button class="l" onclick="A.open(${x.id})">Open</button>` : '']))
      + `<h2>Check if a resident already exists</h2><form class="card row" onsubmit="A.look(event)"><label>Name<input id="lk" minlength="2"></label><button>Check</button></form><div id="lkr"></div>`;
  },
};
A.look = ev => { ev.preventDefault(); return try_(async () => {
  const r = await api('search?q=' + encodeURIComponent($('#lk').value));
  $('#lkr').innerHTML = tbl(['Name', 'Birth year', 'Household'], r.map(x => [e(x.first_name + ' ' + x.last_name), e(x.birth_year), e(x.household_name)]));
}); };
const TABS = {
  super: [['Barangays', V.barangays], ['Staff', V.staff], ['Audit log', V.audit], ['Deleted records', V.deleted], ['Backup', V.backup]],
  secretary: [['Overview', V.report], ['Records', V.records], ['Review', V.review], ['Cycles', V.cycles], ['People', V.people], ['Requests', V.requests], ['Recycle bin', V.bin]],
  captain: [['Overview', V.report], ['Records', V.records], ['Cycles', V.cycles]],
  enumerator: [['Census forms', V.forms]],
  resident: [['Home', V.home], ['Requests', V.requests], ['My household', V.household]],
};

const badge = u => u.photo ? `<img class="ph" src="${API}/photo/${e(u.photo)}" alt="Photo of ${e(u.full_name)}">` : `<span class="av" aria-hidden="true">${e(u.full_name[0])}</span>`;
function shell() {
  const res = U.role == 'resident', off = U.must_change;
  $('#app').innerHTML = `<header><div><img src="assets/Dasma_City_Logo.png" width="120" height="118" alt="City of Dasmariñas seal" onerror="this.remove()"><strong>Barangay Census</strong><span class="chip">${e(U.barangay || 'All barangays')}</span></div>
    <div>${res ? `<button class="l" style="color:#fff" onclick="A.acct()">${badge(U)} ${e(U.full_name)}</button>` : `${e(U.full_name)} · ${e(U.role)}`} <button class="l" style="color:#fff" onclick="A.out()">Sign out</button></div></header>
    <nav ${off ? 'hidden' : ''}>${TABS[U.role].map((t, i) => `<button onclick="show(${i})">${t[0]}</button>`).join('')}</nav><main id="main"></main>`;
  off ? A.acct() : show(0);
}
async function show(i = cur) {
  cur = i; F = null; clearTimeout(timer);
  document.querySelectorAll('nav button').forEach((b, j) => b.setAttribute('aria-current', j == i));
  $('#main').innerHTML = '<p>Loading…</p>';
  try { $('#main').innerHTML = await TABS[U.role][i][1](); } catch (x) { $('#main').innerHTML = `<p class="err">${e(x.message)}</p>`; }
}
function loginView() {
  $('#app').innerHTML = `<main class="auth"><img src="assets/Dasma_City_Logo.png" width="120" height="118" alt="City of Dasmariñas seal" onerror="this.remove()"><h1>Barangay Census System</h1><p>Dasmariñas City, Cavite 4114</p>
  <form class="card" onsubmit="A.login(event)"><h2>Sign in</h2><label>User ID (residents: the ID the Secretary gave you)<input name="username" autocomplete="username" required></label>
  <label>Password<input name="password" type="password" autocomplete="current-password" required></label><button>Sign in</button></form></main>`;
}
async function boot() {
  try { U = (await api('me')).user; } catch (x) { U = null; toast(x.message, 1); }
  U ? shell() : loginView();
}
boot();
