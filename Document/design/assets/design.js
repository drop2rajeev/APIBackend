// Mockup runtime: renders the shared shell, icons, theme, and keeps tabs / filters / business in the URL (the Vue app does the same with vue-router query). "BizDesk" is a placeholder name.
(() => {
    const ICONS = {
        home: '<path d="M3 11l9-8 9 8"/><path d="M5 10v10h14V10"/>', cart: '<circle cx="9" cy="20" r="1.5"/><circle cx="18" cy="20" r="1.5"/><path d="M2 3h3l2.6 12.4a2 2 0 0 0 2 1.6h8.2a2 2 0 0 0 2-1.5L22 7H6"/>',
        receipt: '<path d="M5 2h14v20l-3-2-2 2-2-2-2 2-2-2-3 2z"/><path d="M9 7h6M9 11h6M9 15h4"/>', users: '<circle cx="9" cy="8" r="4"/><path d="M2 21a7 7 0 0 1 14 0"/><path d="M16 4a4 4 0 0 1 0 8M22 21a7 7 0 0 0-4-6.3"/>',
        user: '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>', box: '<path d="M21 8l-9-5-9 5 9 5 9-5z"/><path d="M3 8v8l9 5 9-5V8M12 13v8"/>',
        layers: '<path d="M12 2l10 6-10 6L2 8z"/><path d="M2 14l10 6 10-6"/>', truck: '<path d="M1 4h14v12H1zM15 9h4l4 4v3h-8"/><circle cx="6" cy="18" r="2"/><circle cx="18" cy="18" r="2"/>',
        file: '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/>', wallet: '<path d="M20 7H5a2 2 0 0 1 0-4h13v4"/><path d="M3 5v14a2 2 0 0 0 2 2h15V7"/><circle cx="16" cy="14" r="1.5"/>',
        card: '<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/>', link: '<path d="M10 13a5 5 0 0 0 7 0l3-3a5 5 0 0 0-7-7l-1 1"/><path d="M14 11a5 5 0 0 0-7 0l-3 3a5 5 0 0 0 7 7l1-1"/>',
        percent: '<path d="M19 5L5 19"/><circle cx="6.5" cy="6.5" r="2.5"/><circle cx="17.5" cy="17.5" r="2.5"/>', chart: '<path d="M3 3v18h18"/><path d="M7 14l4-4 4 3 5-6"/>',
        building: '<rect x="4" y="2" width="16" height="20" rx="1"/><path d="M9 22v-4h6v4M8 6h2M14 6h2M8 10h2M14 10h2M8 14h2M14 14h2"/>', settings: '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 0 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 0 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 0 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 0 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
        crown: '<path d="M2 18h20L19 7l-5 5-2-7-2 7-5-5z"/>', bell: '<path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/>',
        sun: '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>', moon: '<path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/>',
        search: '<circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/>', plus: '<path d="M12 5v14M5 12h14"/>', filter: '<path d="M22 3H2l8 9.5V19l4 2v-8.5z"/>',
        download: '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3"/>', upload: '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M17 8l-5-5-5 5M12 3v12"/>',
        edit: '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/>', trash: '<path d="M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6"/>',
        eye: '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8S1 12 1 12z"/><circle cx="12" cy="12" r="3"/>', phone: '<path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2z"/>',
        mail: '<rect x="2" y="4" width="20" height="16" rx="2"/><path d="M22 6l-10 7L2 6"/>', map: '<path d="M21 10c0 7-9 13-9 13S3 17 3 10a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/>',
        star: '<path d="M12 2l3.1 6.3 6.9 1-5 4.9 1.2 6.8L12 17.8 5.8 21l1.2-6.8-5-4.9 6.9-1z"/>', alert: '<path d="M10.3 3.9L1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/>',
        check: '<path d="M20 6L9 17l-5-5"/>', x: '<path d="M18 6L6 18M6 6l12 12"/>', refresh: '<path d="M23 4v6h-6M1 20v-6h6"/><path d="M3.5 9a9 9 0 0 1 14.8-3.4L23 10M1 14l4.6 4.4A9 9 0 0 0 20.5 15"/>',
        logout: '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>', menu: '<path d="M3 6h18M3 12h18M3 18h18"/>', tag: '<path d="M20.6 13.4l-7.2 7.2a2 2 0 0 1-2.8 0L2 12V2h10l8.6 8.6a2 2 0 0 1 0 2.8z"/><circle cx="7" cy="7" r="1.5"/>',
        gift: '<path d="M20 12v10H4V12M2 7h20v5H2zM12 22V7M12 7H7.5a2.5 2.5 0 0 1 0-5C11 2 12 7 12 7zM12 7h4.5a2.5 2.5 0 0 0 0-5C13 2 12 7 12 7z"/>', shield: '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>',
        server: '<rect x="2" y="2" width="20" height="8" rx="2"/><rect x="2" y="14" width="20" height="8" rx="2"/><path d="M6 6h.01M6 18h.01"/>', clock: '<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>',
        database: '<ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 12c0 1.7-4 3-9 3s-9-1.3-9-3M3 5v14c0 1.7 4 3 9 3s9-1.3 9-3V5"/>', key: '<circle cx="7.5" cy="15.5" r="5.5"/><path d="M21 2l-9.6 9.6M15.5 7.5l3 3L22 7l-3-3"/>',
        activity: '<path d="M22 12h-4l-3 9L9 3l-3 9H2"/>', arrow: '<path d="M5 12h14M12 5l7 7-7 7"/>', send: '<path d="M22 2L11 13M22 2l-7 20-4-9-9-4z"/>',
        copy: '<rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>', note: '<path d="M4 4h16v12l-4 4H4z"/><path d="M16 20v-4h4M8 9h8M8 13h5"/>',
        rupee: '<path d="M6 3h12M6 8h12M6 13l8.5 8M6 13h3a5 5 0 0 0 0-10"/>', zap: '<path d="M13 2L3 14h9l-1 8 10-12h-9z"/>', grid: '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/>',
        chev: '<path d="M6 9l6 6 6-6"/>', globe: '<circle cx="12" cy="12" r="10"/><path d="M2 12h20M12 2a15 15 0 0 1 0 20M12 2a15 15 0 0 0 0 20"/>', lock: '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
    };
    const icon = (name) => `<svg class="i" viewBox="0 0 24 24">${ICONS[name] ?? ICONS.grid}</svg>`;

    const CLIENT_NAV = [
        ['', [['dashboard', 'Dashboard', 'home']]],
        ['Sales', [['pos', 'New sale', 'zap'], ['orders', 'Orders', 'receipt'], ['returns', 'Returns & exchange', 'refresh'], ['customers', 'Customers', 'users'], ['credit-notes', 'Credit notes', 'note'], ['payment-links', 'Payment links', 'link']]],
        ['Inventory', [['products', 'Products', 'box'], ['stock', 'Stock', 'layers', 4], ['vendors', 'Vendors', 'truck'], ['purchases', 'Purchases', 'file']]],
        ['Money', [['payments', 'Payments', 'wallet'], ['expenses', 'Expenses', 'card', 0, 1], ['commissions', 'Commissions', 'percent', 0, 1]]],
        ['Insights', [['reports', 'Reports', 'chart']]],
        ['Organisation', [['businesses', 'Businesses', 'building', 0, 3], ['employees', 'Employees', 'user', 0, 3], ['subscription', 'Subscription', 'crown', 0, 2], ['settings', 'Settings', 'settings']]],
    ];
    const ADMIN_NAV = [
        ['', [['dashboard', 'Dashboard', 'home']]],
        ['Customers', [['clients', 'Clients', 'users'], ['businesses', 'Businesses', 'building'], ['subscriptions', 'Subscriptions', 'crown'], ['payments', 'Subscription payments', 'rupee'], ['plans', 'Plans & prices', 'tag']]],
        ['Content', [['templates', 'Templates', 'file']]],
        ['Platform', [['notifications', 'Notifications log', 'send'], ['crons', 'Cron jobs', 'clock'], ['jobs', 'Queue jobs', 'server'], ['apps', 'Apps (OAuth)', 'key'], ['system-config', 'System config', 'settings'], ['cache', 'Cache (Redis)', 'database'], ['maintenance', 'Maintenance', 'alert']]],
        ['Security', [['admins', 'Admins', 'shield'], ['audit-log', 'Audit log', 'activity']]],
    ];
    const COPYRIGHT = `© ${new Date().getFullYear()} BizDesk Technologies Pvt Ltd. All rights reserved.`;
    const BUSINESSES = [['all', 'All businesses'], ['12', 'Sharma Medicals'], ['15', 'Sharma Electricals'], ['18', 'City Tea House']];

    // Employee portal: seeded departments, one digit per area in AREAS order (0 none, 1 view, 2 edit, 3 approve) + "Can see money".
    const AREAS = ['sales', 'orders', 'customers', 'products', 'stock', 'purchases', 'vendors', 'payments', 'expenses', 'reports', 'staff', 'settings'];
    const DEPTS = { sales: ['Sales counter', '222110020000', 0], warehouse: ['Warehouse', '010232100000', 0], accounts: ['Accounts', '011113233100', 1], management: ['Management', '332232121100', 0] };
    const PAGE_AREA = { pos: 'sales', orders: 'orders', returns: 'orders', customers: 'customers', 'credit-notes': 'payments', 'payment-links': 'payments', payments: 'payments', products: 'products', stock: 'stock', vendors: 'vendors', purchases: 'purchases', expenses: 'expenses', commissions: 'money', reports: 'reports', employees: 'staff', settings: 'settings' };
    const isEmp = () => document.body.dataset.app === 'employee' || params().get('portal') === 'employee';
    const deptKey = () => (DEPTS[params().get('dept')] ? params().get('dept') : 'sales');
    const lvl = (area) => {
        const [, levels, money] = DEPTS[deptKey()];
        return area === 'money' ? money : area === 'approve' ? +levels.includes('3') : +(levels[AREAS.indexOf(area)] ?? 0);
    };

    const params = () => new URLSearchParams(location.search);
    const setParam = (key, value) => {
        const p = params();
        value === null || value === '' ? p.delete(key) : p.set(key, value);
        history.replaceState(null, '', `${location.pathname}${p.size ? '?' + p : ''}${location.hash}`);
        keepAll();
    };
    // Links keep the business in scope, like the Vue router does; in the employee portal every link stays in it.
    const keepParams = (a) => {
        const url = new URL(a.getAttribute('href'), location.href);
        ['business', 'as', ...(isEmp() ? ['portal', 'dept'] : [])].forEach((key) => { if (params().get(key)) url.searchParams.set(key, params().get(key)); });
        if (isEmp() && url.pathname.includes('/client/')) {
            url.pathname = url.pathname.replace('/client/dashboard.html', '/employee/home.html');
            if (url.pathname.includes('/client/')) url.searchParams.set('portal', 'employee');
        }
        a.href = url.href;
    };
    const keepAll = () => document.querySelectorAll(isEmp() ? 'a[href*=".html"]' : 'a[data-keep]').forEach(keepParams);

    // Theme: remembered per browser, follows the system on the first visit.
    const theme = localStorage.getItem('theme') ?? (matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark');
    document.documentElement.dataset.theme = theme;

    function shell(body) {
        const app = body.dataset.app ?? 'client';
        const page = body.dataset.page;
        const emp = isEmp();
        // Employee pages live in employee/, shared work screens in client/.
        const [C, E] = app === 'employee' ? ['../client/', ''] : ['', '../employee/'];
        const groups = emp
            ? [['', [['home', 'Home', 'home', 0, 0, E], ...(lvl('approve') ? [['approvals', 'Approvals', 'check', 5, 0, E]] : [])]],
                ...CLIENT_NAV.slice(1).map(([g, items]) => [g, items.filter(([id]) => lvl(PAGE_AREA[id]) >= (id === 'pos' ? 2 : 1)).map(([id, label, ic, count]) => [id, label, ic, count, 0, C])]),
                ['Me', [['profile', 'My profile', 'user', 0, 0, E]]]].filter(([, items]) => items.length)
            : app === 'admin' ? ADMIN_NAV : CLIENT_NAV;
        const nav = groups.map(([group, items]) => `
            ${group ? `<div class="nav-group">${group}</div>` : ''}
            <nav class="nav">${items.map(([id, label, ic, count, owner, dir = '']) => `<a data-keep href="${dir}${id}.html" class="${id === page ? 'active' : ''}${owner ? ' ' + ['', 'owner-only', 'account-only', 'partner-only'][owner] : ''}">${icon(ic)}${label}${count ? `<span class="count">${count}</span>` : ''}</a>`).join('')}</nav>`).join('');
        // Employees only see the businesses of this client they work in; no "All businesses".
        const bizList = emp ? BUSINESSES.filter(([id]) => id === '12' || id === '18') : BUSINESSES;
        const biz = params().get('business') ?? (emp ? '12' : 'all');
        const bizName = (bizList.find(([id]) => id === biz) ?? bizList[0])[1];
        const preview = emp
            ? `<div class="seg hide-sm" data-param="dept" id="dept-seg" title="Preview department (?dept=)">${Object.entries(DEPTS).map(([k, [n]]) => `<button data-value="${k}"${k === 'sales' ? ' class="active"' : ''}>${n}</button>`).join('')}</div>`
            : `<div class="seg hide-sm" data-param="as" title="Preview what each person sees"><button data-value="owner" class="active">Owner</button><button data-value="partner">Partner</button><button data-value="accountant">Accountant</button><button data-value="staff">Staff</button></div>`;
        const me = emp
            ? [['Priya Mehta', `${DEPTS[deptKey()][0]} · ${bizName}`], `<a href="${E}profile.html">${icon('user')}My profile</a><a href="${E}choose-business.html">${icon('building')}Switch business</a><a href="${E}login.html">${icon('logout')}Sign out</a>`]
            : app === 'admin'
                ? [['Super Admin', 'admin@example.test'], `<a href="login.html">${icon('logout')}Sign out</a>`]
                : [['Rakesh Sharma', 'Owner · Sharma Group'], `<a href="settings.html?tab=profile">${icon('user')}My profile</a><a href="login.html">${icon('logout')}Sign out</a>`];
        const bell = app === 'admin' ? ['New client registered · Sharma Group', 'Subscription payment ₹4,999 · City Tea House', 'Cron "housekeeping" failed']
            : emp ? ['Held bill waiting 40 min · Counter 2', 'Low stock: Paracetamol 500 (4 left)', 'Your return request R-118 was approved']
            : ['Low stock: Paracetamol 500 (4 left)', 'Payment received ₹1,250 · Link PL-0042', 'Subscription renews in 7 days'];
        const top = app === 'admin'
            ? `<div class="row"><span class="badge info">Super admin</span><span class="muted hide-sm">v1 · local</span></div>`
            : `<div class="dropdown">
                   <button class="biz-switch" data-toggle="#biz-menu">${icon('building')}<span>${bizName}</span>${icon('chev')}</button>
                   <div class="dropdown-menu" id="biz-menu" hidden style="left:0;right:auto">${emp ? '<div class="t-sub" style="padding:6px 10px">My businesses</div>' : ''}${bizList.map(([id, name]) => `<button data-biz="${id}">${id === 'all' ? icon('grid') : icon('building')}${name}${id === biz ? ' ' + icon('check') : ''}</button>`).join('')}</div>
               </div>
               ${preview}
               ${!emp || lvl('sales') >= 2 ? `<form class="quick-sale" action="${C}pos.html" data-keep-form>
                   ${icon('phone')}<input name="mobile" inputmode="tel" maxlength="10" placeholder="Customer mobile to start a sale…" autocomplete="off"><kbd>/</kbd>
               </form>` : ''}`;

        body.insertAdjacentHTML('afterbegin', `
            <aside class="side"><div class="brand"><div class="brand-mark">${app === 'admin' ? 'A' : 'B'}</div>${app === 'admin' ? 'BizDesk Admin' : 'BizDesk'}</div>${nav}</aside>
            <header class="top">
                <button class="icon-btn menu-btn" data-nav-toggle>${icon('menu')}</button>
                ${top}
                <div class="top-actions">
                    <button class="icon-btn" data-theme-toggle title="Light / dark">${icon(theme === 'dark' ? 'sun' : 'moon')}</button>
                    <div class="dropdown">
                        <button class="icon-btn" data-toggle="#bell" title="Notifications">${icon('bell')}<span class="dot">3</span></button>
                        <div class="dropdown-menu" id="bell" hidden style="width:320px">
                            <div class="row between" style="padding:6px 10px"><b>Notifications</b><a href="#">Mark all read</a></div>
                            ${bell.map((t) => `<a href="#">${icon('bell')}<span>${t}<br><small>${app === 'admin' ? 2 : 5} min ago</small></span></a>`).join('')}
                        </div>
                    </div>
                    <div class="dropdown">
                        <button class="icon-btn" data-toggle="#me" style="border:0;background:none"><span class="avatar">${me[0][0].split(' ').map((w) => w[0]).join('')}</span></button>
                        <div class="dropdown-menu" id="me" hidden>
                            <div style="padding:8px 10px"><b>${me[0][0]}</b><br><small>${me[0][1]}</small></div>
                            ${me[1]}
                        </div>
                    </div>
                </div>
            </header>`);
    }

    function wire() {
        const body = document.body;
        if (body.dataset.layout !== 'auth' && body.dataset.layout !== 'bare') shell(body);
        // Copyright always names the platform company (Admin → System config → Brand); clients cannot change or hide it.
        if (body.dataset.layout !== 'bare') (document.querySelector('.main') ?? body).insertAdjacentHTML('beforeend', `<footer class="app-foot">${COPYRIGHT}</footer>`);
        body.innerHTML = body.innerHTML.replace(/<i data-i="([a-z]+)"><\/i>/g, (_, n) => icon(n));
        viewAs(body);

        // Tabs: <div class="tabs" data-tabs="tab"> <button data-tab="x"> + <section class="pane" data-pane="x">; the active one lives in ?tab=.
        document.querySelectorAll('[data-tabs]').forEach((tabs) => {
            const key = tabs.dataset.tabs;
            const buttons = [...tabs.querySelectorAll('[data-tab]')];
            const scope = tabs.closest('[data-tab-scope]') ?? document;
            const show = (id) => {
                buttons.forEach((b) => b.classList.toggle('active', b.dataset.tab === id));
                scope.querySelectorAll(`[data-pane-of="${key}"]`).forEach((p) => { p.hidden = p.dataset.pane !== id; });
            };
            const initial = params().get(key);
            // Nobody lands on a tab hidden from them, even from a shared link: first visible tab instead.
            const allowed = buttons.filter((b) => !hiddenFor(b));
            show(allowed.some((b) => b.dataset.tab === initial) ? initial : allowed[0]?.dataset.tab);
            buttons.forEach((b) => b.addEventListener('click', () => { show(b.dataset.tab); setParam(key, b === buttons[0] ? null : b.dataset.tab); }));
        });

        // Segmented controls / chips with data-param keep their value in the URL too.
        document.querySelectorAll('[data-param]').forEach((group) => {
            const key = group.dataset.param;
            const items = [...group.querySelectorAll('[data-value]')];
            const current = params().get(key);
            if (current) items.forEach((i) => i.classList.toggle('active', i.dataset.value === current));
            items.forEach((i) => i.addEventListener('click', () => { items.forEach((x) => x.classList.toggle('active', x === i)); setParam(key, i.dataset.value); }));
        });
        // Filter inputs: <input data-url="q"> restores from and writes to the URL.
        document.querySelectorAll('[data-url]').forEach((input) => {
            const key = input.dataset.url;
            if (params().has(key)) input.value = params().get(key);
            input.addEventListener('change', () => setParam(key, input.value));
        });

        document.addEventListener('click', (e) => {
            const t = e.target.closest('[data-toggle],[data-theme-toggle],[data-nav-toggle],[data-biz],[data-modal],[data-close],[data-eye],[data-select],[data-print],[data-copy],.seg:not([data-param]) > button');
            document.querySelectorAll('.dropdown-menu:not([hidden])').forEach((m) => { if (!m.parentElement.contains(e.target)) m.hidden = true; });
            if (!t) return;
            if (t.dataset.toggle) { const m = document.querySelector(t.dataset.toggle); m.hidden = !m.hidden; }
            if (t.hasAttribute('data-theme-toggle')) {
                const next = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
                document.documentElement.dataset.theme = next; localStorage.setItem('theme', next);
                t.innerHTML = icon(next === 'dark' ? 'sun' : 'moon');
            }
            if (t.hasAttribute('data-nav-toggle')) body.classList.toggle('nav-open');
            if (t.dataset.biz) { setParam('business', t.dataset.biz === 'all' ? null : t.dataset.biz); location.reload(); }
            if (t.dataset.modal) document.querySelector(t.dataset.modal).hidden = false;
            if (t.hasAttribute('data-close')) t.closest('.modal-back').hidden = true;
            // A .seg without data-param (e.g. inside a dialog) still switches its active button.
            if (t.matches('.seg > button')) [...t.parentElement.children].forEach((b) => b.classList.toggle('active', b === t));
            if (t.hasAttribute('data-print')) print();
            if (t.dataset.copy) { navigator.clipboard?.writeText(t.dataset.copy); toast(`${icon('check')} Copied <b class="mono">${t.dataset.copy}</b>`); }
            if (t.hasAttribute('data-eye')) { const i = t.parentElement.querySelector('input'); i.type = i.type === 'password' ? 'text' : 'password'; }
            // data-select="group": one selected card in a group (addresses, plans).
            if (t.dataset.select) document.querySelectorAll(`[data-select="${t.dataset.select}"]`).forEach((x) => x.classList.toggle('selected', x === t));
        });
        document.querySelectorAll('.modal-back').forEach((m) => m.addEventListener('click', (e) => { if (e.target === m) m.hidden = true; }));

        shortcuts();
        // ?modal=id opens that dialog, so a link can land on "new return" directly.
        if (params().get('modal')) document.getElementById(params().get('modal'))?.removeAttribute('hidden');
        scanner();
        document.querySelectorAll('svg[data-ean]').forEach(drawEan13);
        document.querySelectorAll('[data-keep-form]').forEach((f) => f.addEventListener('submit', (e) => {
            ['business', ...(isEmp() ? ['dept'] : [])].forEach((key) => { if (params().get(key)) e.target.insertAdjacentHTML('beforeend', `<input type="hidden" name="${key}" value="${params().get(key)}">`); });
            if (isEmp()) e.target.insertAdjacentHTML('beforeend', '<input type="hidden" name="portal" value="employee">');
        }));
        keepAll();
    }

    // Classes each preview hides: .owner-only = money (a whole column on a <th>), .partner-only = staff / settings / integrations, .account-only = billing, partners, deleting, keys.
    const HIDES = { owner: [], partner: ['account-only'], accountant: ['account-only', 'partner-only'], staff: ['account-only', 'partner-only', 'owner-only'] };
    const hiddenFor = (el) => HIDES[document.body.dataset.as].some((cls) => el.classList.contains(cls));
    function viewAs(body) {
        document.querySelectorAll('table').forEach((table) => {
            [...table.querySelectorAll('thead th')].forEach((th, i) => ['owner-only', 'partner-only', 'account-only'].forEach((cls) => {
                if (th.classList.contains(cls)) table.querySelectorAll('tbody tr, tfoot tr').forEach((tr) => tr.children[i]?.classList.add(cls));
            }));
        });
        // Employee: the department decides; Accounts has money on, so it previews like the accountant.
        const as = isEmp() ? (lvl('money') ? 'accountant' : 'staff') : { employee: 'staff', partner: 'partner', accountant: 'accountant', staff: 'staff' }[params().get('as')] ?? 'owner';
        body.dataset.as = as;
        // data-for="sales management": shown only to those departments (employee home, approvals).
        if (isEmp()) document.querySelectorAll('[data-for]').forEach((el) => { el.style.display = el.dataset.for.split(' ').includes(deptKey()) ? '' : 'none'; });
        // data-owner-page = money page (open to accountant), ="partner" = staff / settings, ="account" = owner only.
        const page = body.dataset.ownerPage;
        // Employee: a client page whose area the department lacks (dashboard, businesses, subscription have none) or an employee page with data-area.
        const noArea = isEmp() && (body.dataset.area || (body.dataset.app !== 'employee' && body.dataset.page)) && !lvl(body.dataset.area ?? PAGE_AREA[body.dataset.page]);
        if (noArea || (page !== undefined && HIDES[as].includes({ account: 'account-only', partner: 'partner-only' }[page] ?? 'owner-only'))) {
            document.querySelector('.main').innerHTML = `<div class="card empty" style="margin-top:40px">${icon('lock')}<h2 class="mt-s">Your access does not include this area</h2><p>Ask the owner to add it to your access. The API answers 403 here.</p>${isEmp() ? `<a class="btn mt" href="${body.dataset.app === 'employee' ? '' : '../employee/'}home.html">Back to home</a>` : `<a class="btn mt" href="dashboard.html?as=${as}">Back to dashboard</a>`}</div>`;
        }
        document.querySelector('[data-param="as"], #dept-seg')?.addEventListener('click', () => setTimeout(() => location.reload(), 0));
    }

    // Same shortcuts on every page; a page binds one with data-key="F2" (input → focus, anything else → click).
    const SHORTCUTS = [
        ['/', 'Start a sale: customer mobile box'], ['F2', 'Product search / scan box'], ['F4', 'Customer mobile on the sale screen'],
        ['F6', 'Hold (park) this bill, serve the next customer'], ['F7', 'Held bills: resume one'], ['F8', 'Payment'], ['F9', 'Save / confirm'], ['Ctrl+Enter', 'Save / confirm'], ['Alt+N', 'New (on list pages)'],
        ['Alt+P', 'Print'], ['Esc', 'Close dialog / menu'], ['?', 'This help'],
    ];
    const typing = () => /INPUT|TEXTAREA|SELECT/.test(document.activeElement?.tagName ?? '');
    function shortcuts() {
        document.body.insertAdjacentHTML('beforeend', `<div class="modal-back" id="shortcuts" hidden><div class="modal"><div class="row between mb"><h2>Keyboard shortcuts</h2><button class="btn sm ghost" data-close>${icon('x')}</button></div>
            <table><tbody>${SHORTCUTS.map(([k, d]) => `<tr><td style="width:130px"><kbd>${k}</kbd></td><td>${d}</td></tr>`).join('')}</tbody></table>
            <p class="t-sub mt">A barcode scanner works anywhere: on a sale it adds the item, on a purchase or stock count it adds / counts it.</p></div></div>`);
        document.addEventListener('keydown', (e) => {
            const combo = (e.ctrlKey || e.metaKey ? 'Ctrl+' : '') + (e.altKey ? 'Alt+' : '') + (e.key === 'Escape' ? 'Esc' : e.key.length === 1 ? e.key.toUpperCase() : e.key);
            if (combo === 'Esc') { document.querySelectorAll('.modal-back:not([hidden]), .dropdown-menu:not([hidden])').forEach((m) => { m.hidden = true; }); return; }
            if (!typing() && (e.key === '/' || e.key === '?')) {
                e.preventDefault();
                e.key === '?' ? (document.querySelector('#shortcuts').hidden = false) : document.querySelector('.quick-sale input, [data-key~="/"]')?.focus();
                return;
            }
            const target = document.querySelector(`[data-key~="${combo}"]`) ?? (combo === 'Ctrl+Enter' ? document.querySelector('[data-key~="F9"]') : null);
            if (!target) return;
            e.preventDefault();
            /INPUT|TEXTAREA|SELECT/.test(target.tagName) ? (target.focus(), target.select?.()) : target.click();
        });
    }

    // A USB / Bluetooth scanner "types" a code in a few ms and presses Enter; people never type that fast.
    function scanner() {
        let buffer = '', last = 0;
        document.addEventListener('keydown', (e) => {
            const now = performance.now();
            if (e.key === 'Enter') {
                if (buffer.length >= 6 && now - last < 60) { e.preventDefault(); onScan(buffer); }
                buffer = '';
                return;
            }
            if (e.key.length !== 1) return;
            buffer = now - last > 60 ? e.key : buffer + e.key;
            last = now;
        }, true);
    }
    function onScan(code) {
        const box = document.querySelector('[data-scan]');
        if (box) { box.value = ''; box.blur(); }
        toast(`${icon('zap')} Scanned <b class="mono">${code}</b> — ${box?.dataset.scan ?? 'product found'}`);
        document.dispatchEvent(new CustomEvent('scan', { detail: code }));
    }
    function toast(html) {
        const t = document.createElement('div');
        t.className = 'toast';
        t.innerHTML = html;
        document.body.append(t);
        setTimeout(() => t.remove(), 2600);
    }

    // EAN-13 drawn as SVG (no library): <svg data-ean="200000001234"> (12 digits → check digit added).
    const EAN = {
        L: ['0001101', '0011001', '0010011', '0111101', '0100011', '0110001', '0101111', '0111011', '0110111', '0001011'],
        G: ['0100111', '0110011', '0011011', '0100001', '0011101', '0111001', '0000101', '0010001', '0001001', '0010111'],
        R: ['1110010', '1100110', '1101100', '1000010', '1011100', '1001110', '1010000', '1000100', '1001000', '1110100'],
        P: ['LLLLLL', 'LLGLGG', 'LLGGLG', 'LLGGGL', 'LGLLGG', 'LGGLLG', 'LGGGLL', 'LGLGLG', 'LGLGGL', 'LGGLGL'],
    };
    const eanCheck = (d12) => (10 - ([...d12].reduce((sum, d, i) => sum + Number(d) * (i % 2 ? 3 : 1), 0) % 10)) % 10;
    function drawEan13(svg) {
        let code = svg.dataset.ean.replace(/\D/g, '').slice(0, 12).padStart(12, '0');
        code += eanCheck(code);
        const [first, left, right] = [Number(code[0]), code.slice(1, 7), code.slice(7)];
        const bits = '101' + [...left].map((d, i) => EAN[EAN.P[first][i]][d]).join('') + '01010' + [...right].map((d) => EAN.R[d]).join('') + '101';
        const guard = (i) => i < 3 || (i >= 45 && i < 50) || i >= 92;
        const bars = [...bits].map((b, i) => (b === '1' ? `<rect x="${i + 11}" y="0" width="1" height="${guard(i) ? 56 : 50}"/>` : '')).join('');
        const text = (s, x) => `<text x="${x}" y="62" font-size="9" text-anchor="middle" font-family="ui-monospace,monospace">${s}</text>`;
        svg.setAttribute('viewBox', '0 0 117 64');
        svg.setAttribute('preserveAspectRatio', 'none');
        svg.innerHTML = `<rect width="117" height="64" fill="#fff"/><g fill="#000">${bars}</g><g fill="#000">${text(code[0], 5)}${text(left, 35)}${text(right, 81)}</g>`;
        svg.dataset.ean = code;
    }

    window.Design = { icon, params, setParam, toast, drawEan13, eanCheck, AREAS, DEPTS };
    document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', wire) : wire();
})();
