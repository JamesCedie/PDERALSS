function toggleSidebar() {
    const s = document.getElementById('sidebar');
    const m = document.getElementById('main');
    const overlay = document.getElementById('sidebarOverlay');

    if (window.innerWidth <= 1100) {
        const isOpen = s.classList.toggle('sidebar-open');
        if (overlay) overlay.style.display = isOpen ? 'block' : 'none';
    } else {
        s.classList.toggle('collapsed');
        m.classList.toggle('expanded');
    }
}

// Close the sidebar when the overlay is tapped (all small screens)
document.addEventListener('DOMContentLoaded', function () {
    const overlay = document.getElementById('sidebarOverlay');
    if (overlay) {
        overlay.addEventListener('click', function () {
            document.getElementById('sidebar').classList.remove('sidebar-open');
            overlay.style.display = 'none';
        });
    }
});

function openModal(id) {
    document.getElementById(id).classList.add('show');
}

function closeModal(id) {
    document.getElementById(id).classList.remove('show');
}


/**
 * OTP countdown. Shows "Expires in 0:45" and ticks down once a second.
 * When it reaches zero the code is treated as dead: the `lock` elements are
 * disabled and the `resend` button is revealed.
 * Uses a wall-clock deadline so it stays accurate in background tabs.
 */
function createOtpCountdown(opts) {
    let deadline = 0, tick = null;
    const api = { active: false };
    const fmt = (s) => Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');

    function render() {
        const left = Math.max(0, Math.ceil((deadline - Date.now()) / 1000));
        opts.timer.innerHTML = 'Expires in <b>' + fmt(left) + '</b>';
        opts.timer.classList.toggle('is-low', left <= 10);
        if (left <= 0) api.expire();
    }
    function lock(on) { (opts.lock || []).forEach(el => { if (el) el.disabled = on; }); }

    api.start = function (seconds) {
        clearInterval(tick);
        deadline = Date.now() + (seconds || 45) * 1000;
        api.active = true;
        opts.timer.hidden = false;
        opts.timer.classList.remove('is-expired');
        opts.resend.hidden = true;
        opts.resend.disabled = false;
        lock(false);
        render();
        tick = setInterval(render, 250);
    };
    api.expire = function () {
        clearInterval(tick);
        api.active = false;
        opts.timer.innerHTML = 'Code expired';
        opts.timer.classList.remove('is-low');
        opts.timer.classList.add('is-expired');
        opts.resend.hidden = false;
        lock(true);
        if (opts.onExpire) opts.onExpire();
    };
    api.stop = function (keepVisible) {
        clearInterval(tick);
        api.active = false;
        opts.resend.hidden = true;
        if (!keepVisible) opts.timer.classList.remove('is-low', 'is-expired');
    };
    return api;
}

/**
 * Login page: "Forgot Password" flow.
 * Looks up the username already typed in the login form, gets back a
 * masked email for the matching account, and opens the OTP modal.
 * Safe to call even on pages without a #otpModal / username field.
 */
let otpCountdown = null;
function getOtpCountdown() {
    if (!otpCountdown) {
        otpCountdown = createOtpCountdown({
            timer: document.getElementById('otpTimer'),
            resend: document.getElementById('otpResendBtn'),
            lock: [document.getElementById('otpCode'), document.getElementById('verifyOtpBtn')],
        });
    }
    return otpCountdown;
}
function otpExpireNow() { getOtpCountdown().expire(); }

function otpUsername() {
    const forgotField = document.getElementById('forgotUsername');
    const loginField = document.querySelector('form [name="username"]');
    return (forgotField && forgotField.value.trim())
        ? forgotField.value.trim()
        : (loginField ? loginField.value.trim() : '');
}

/** Asks the server for a fresh code and (re)starts the countdown. `onDone` runs on success. */
function sendOtpRequest(onDone) {
    const username = otpUsername();
    if (!username) {
        alert('Please enter your username first.');
        return;
    }
    fetch('login.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'lookup_username=1&username=' + encodeURIComponent(username),
    })
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                document.getElementById('otpEmailDisplay').textContent = data.masked_email;
                document.getElementById('otpCode').value = '';
                getOtpCountdown().start(data.expires_in);
                onDone && onDone();
            } else {
                alert(data.message || 'Something went wrong. Please try again.');
            }
        })
        .catch(() => alert('Something went wrong. Please try again.'));
}

function requestOtp() {
    // A still-valid code was already sent: just reopen the modal.
    if (otpCountdown && otpCountdown.active) {
        openModal('otpModal');
        return;
    }
    const btn = document.getElementById('sendOtpBtn');
    sendOtpRequest(function () {
        if (btn) { btn.textContent = 'OTP sent'; btn.disabled = true; }
        setTimeout(function () {
            closeModal('forgotPasswordModal');
            openModal('otpModal');
            const c = document.getElementById('otpCode'); if (c) c.focus();
        }, 800);
    });
}

function resendOtp() {
    const btn = document.getElementById('otpResendBtn');
    btn.disabled = true;
    sendOtpRequest(function () {
        const c = document.getElementById('otpCode'); if (c) c.focus();
    });
    setTimeout(function () { btn.disabled = false; }, 1500);
}

document.addEventListener('click', function (e) {
    if (e.target.classList.contains('modal')) {
        e.target.classList.remove('show');
    }
});
document.addEventListener('DOMContentLoaded', function () {
    const alerts = document.querySelectorAll('.alert');
    alerts.forEach(function (el) {
        setTimeout(function () {
            el.style.transition = 'opacity 0.5s ease';
            el.style.opacity = '0';
            setTimeout(function () {
                if (el.parentNode) el.parentNode.removeChild(el);
            }, 500);
        }, 10000);
    });
});
function showToast(message, type = 'info') {
    const container = document.getElementById('swToastContainer');
    if (!container) {
        // Keep non-social-worker pages using their normal browser behavior.
        return;
    }
    const toast = document.createElement('div');
    toast.className = 'sw-toast sw-toast-' + type;
    toast.setAttribute('role', 'status');
    toast.textContent = message;
    container.appendChild(toast);
    requestAnimationFrame(() => toast.classList.add('show'));
    window.setTimeout(() => {
        toast.classList.remove('show');
        window.setTimeout(() => toast.remove(), 180);
    }, 2800);
}

/**
 * MD pages: client-side filter for a table. Rows opt in with data-search="lowercase text".
 * An optional "no match" row (hidden by default) is shown when nothing matches.
 */
function mdBindSearch(inputId, tableId, noMatchId) {
    const box = document.getElementById(inputId);
    const table = document.getElementById(tableId);
    if (!box || !table) return;
    const rows = table.querySelectorAll('tbody tr[data-search]');
    const none = noMatchId ? document.getElementById(noMatchId) : null;
    box.addEventListener('input', function () {
        const q = box.value.trim().toLowerCase();
        let shown = 0;
        const seen = new Set();
        rows.forEach(function (r) {
            let match = r.dataset.search.indexOf(q) !== -1;
            // Rows that carry data-unique (e.g. a family head with several assessments) appear only once
            // in a search result: the first (latest) one. With the search box empty every row is listed.
            if (match && q !== '' && r.dataset.unique) {
                if (seen.has(r.dataset.unique)) match = false;
                else seen.add(r.dataset.unique);
            }
            r.hidden = !match;
            if (match) shown++;
        });
        if (none) none.hidden = shown > 0 || rows.length === 0;
    });
}


/**
 * Theme toggle (next to Logout). Dark is the default; "light" is stored only
 * when the user picks it. The initial theme is applied by an inline script in
 * <head> before first paint, so this only wires the button and persistence.
 */
function currentTheme() {
    return document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
}
function applyTheme(theme) {
    document.documentElement.setAttribute('data-theme', theme);
    try { localStorage.setItem('theme', theme); } catch (e) {}
    var btn = document.getElementById('themeToggle');
    if (btn) {
        btn.setAttribute('aria-label', theme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode');
        btn.setAttribute('aria-pressed', theme === 'dark' ? 'true' : 'false');
    }
    document.dispatchEvent(new CustomEvent('themechange', { detail: { theme: theme } }));
}
document.addEventListener('DOMContentLoaded', function () {
    var btn = document.getElementById('themeToggle');
    if (!btn) return;
    var t = currentTheme();
    btn.setAttribute('aria-label', t === 'dark' ? 'Switch to light mode' : 'Switch to dark mode');
    btn.setAttribute('aria-pressed', t === 'dark' ? 'true' : 'false');
    btn.addEventListener('click', function () {
        applyTheme(currentTheme() === 'dark' ? 'light' : 'dark');
    });
});

// Date limiter: no date field may be set later than today (Philippine time).
// Fields that already declare a max, or opt out with data-allow-future (e.g. vehicle bookings), are left alone.
document.addEventListener('DOMContentLoaded', function () {
    var today;
    try { today = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Manila' }).format(new Date()); } catch (e) { today = new Date().toISOString().slice(0, 10); }
    document.querySelectorAll('input[type="date"]').forEach(function (el) {
        if (el.hasAttribute('data-allow-future') || el.hasAttribute('max')) return;
        el.setAttribute('max', today);
    });
});


/* ── Household forms: integer-only count fields, date-of-birth age checks, count limiters ── */
(function () {
    function pad(n) { return String(n).padStart(2, '0'); }
    function fmt(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }

    // Whole years since a yyyy-mm-dd date of birth; null when empty/invalid/in the future.
    function ageFromDob(v) {
        var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(v || '');
        if (!m) return null;
        var y = +m[1], mo = +m[2] - 1, d = +m[3];
        var b = new Date(y, mo, d);
        if (b.getFullYear() !== y || b.getMonth() !== mo || b.getDate() !== d) return null;
        var t = new Date();
        if (b > t) return null;
        var a = t.getFullYear() - y;
        if (t.getMonth() < mo || (t.getMonth() === mo && t.getDate() < d)) a--;
        return a;
    }
    function yearsAgo(n) { var t = new Date(); return fmt(new Date(t.getFullYear() - n, t.getMonth(), t.getDate())); }

    function num(el) { var n = parseInt(el.value, 10); return isNaN(n) ? null : n; }

    // Whole numbers only: no decimals, negatives, exponent, and never above the field's max.
    function bindInteger(el) {
        function clean() {
            var digits = String(el.value).replace(/\D/g, '');
            if (el.value !== '' && digits === '') { el.value = ''; return; }
            if (digits === '') return;
            var n = parseInt(digits, 10), max = el.getAttribute('max');
            if (max !== null && max !== '' && n > parseInt(max, 10)) n = parseInt(max, 10);
            if (String(n) !== el.value) el.value = String(n);
        }
        el.addEventListener('keydown', function (e) {
            if (['e', 'E', '+', '-', '.', ','].indexOf(e.key) !== -1) e.preventDefault();
        });
        el.addEventListener('paste', function (e) {
            e.preventDefault();
            var t = (e.clipboardData || window.clipboardData).getData('text').replace(/\D/g, '');
            el.value = t; clean(); el.dispatchEvent(new Event('input', { bubbles: true }));
        });
        el.addEventListener('wheel', function () { if (document.activeElement === el) el.blur(); }, { passive: true });
        el.addEventListener('input', clean);
    }

    // Step 1: PWD / senior counts can never exceed the total family members.
    function bindHead(form) {
        var dob = form.elements['date_of_birth'], total = form.elements['total_family_members'],
            pwd = form.elements['pwd_count'], sen = form.elements['senior_citizens'];
        var maxM = parseInt(form.dataset.maxMembers, 10) || 15, seniorAge = parseInt(form.dataset.seniorAge, 10) || 60;
        var maxAge = parseInt(form.dataset.maxAge, 10) || 120, minHeadAge = 18;
        dob.max = yearsAgo(minHeadAge); dob.min = yearsAgo(maxAge + 1);   // head must be 18..max age
        function sync() {
            var t = num(total), cap = (t === null || t < 1) ? maxM : Math.min(t, maxM);
            [pwd, sen].forEach(function (el) {
                el.max = cap;
                var v = num(el); if (v !== null && v > cap) el.value = cap;
            });
            var a = ageFromDob(dob.value), headSenior = a !== null && a >= seniorAge;
            sen.min = headSenior ? 1 : 0;
            sen.setCustomValidity(headSenior && (num(sen) || 0) < 1
                ? 'The household head is ' + seniorAge + '+, so at least 1 senior citizen is required.' : '');
            total.setCustomValidity(t === null || t < 1 ? 'Total family members must be at least 1.' : '');
        }
        ['date_of_birth', 'total_family_members', 'pwd_count', 'senior_citizens'].forEach(function (n) {
            form.elements[n].addEventListener('input', sync);
            form.elements[n].addEventListener('change', sync);
        });
        sync();
    }

    // Step 2: Save stays disabled until every member field is filled and the numbers are consistent.
    function bindMembers(form) {
        var btn = document.getElementById('hhSaveBtn'), msg = document.getElementById('hhMemberMsg');
        var headAge = parseInt(form.dataset.headAge, 10) || 0, seniors = parseInt(form.dataset.seniors, 10) || 0,
            seniorAge = parseInt(form.dataset.seniorAge, 10) || 60;
        var fields = form.querySelectorAll('input:not([type=hidden]), select');
        var maxAge = parseInt(form.dataset.maxAge, 10) || 120;
        form.querySelectorAll('[name$="_dob"]').forEach(function (d) { d.max = yearsAgo(0); d.min = yearsAgo(maxAge + 1); });
        function check() {
            var empty = 0;
            fields.forEach(function (el) {
                if (el.required && (el.value === '' || (el.pattern && !el.checkValidity()))) empty++;
            });
            var invalid = !form.checkValidity();
            var found = headAge >= seniorAge ? 1 : 0;
            form.querySelectorAll('[name$="_dob"]').forEach(function (d) { var v = ageFromDob(d.value); if (v !== null && v >= seniorAge) found++; });
            var text = '', isErr = false;
            if (found > seniors) {
                text = found + ' people in this household are ' + seniorAge + '+ but Senior Citizens in Step 1 is ' + seniors + '. Go back to Step 1 to correct it.';
                isErr = true;
            } else if (empty > 0 || invalid) {
                text = 'Fill in all the information for every member to enable Save.';
            }
            msg.textContent = text; msg.classList.toggle('is-error', isErr);
            btn.disabled = invalid || found > seniors;
        }
        form.addEventListener('input', check);
        form.addEventListener('change', check);
        form.addEventListener('submit', function (e) { check(); if (btn.disabled) e.preventDefault(); });
        check();
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('input[data-int]').forEach(bindInteger);
        document.querySelectorAll('form[data-hh-head]').forEach(bindHead);
        document.querySelectorAll('form[data-hh-members]').forEach(bindMembers);
    });
})();

/**
 * Stat count-up.
 * Whole-number stat values (e.g. "1,284" or "62%") count up from 0 the first
 * time they scroll into view. Skipped when the user prefers reduced motion,
 * and for the dashboard's live evacuee panel (.dash-live) which refreshes
 * itself every few seconds and must never re-animate.
 */
(function () {
    var SELECTOR = [
        '.stat-value', '.vr-card-value', '.rg-stat-value', '.rg-brgy-value',
        '.hh-folder-count strong', '.sw-breakdown-item strong', '.dash-tile strong'
    ].join(',');
    var NUMBER = /^(\d{1,3}(?:,\d{3})+|\d+)(%?)$/;
    var DURATION = 900;

    if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;

    function easeOutCubic(t) { return 1 - Math.pow(1 - t, 3); }

    function run(el) {
        var text = el.textContent.trim();
        var m = NUMBER.exec(text);
        if (!m) return;
        var target = parseInt(m[1].replace(/,/g, ''), 10);
        if (!(target > 0)) return;

        var withCommas = m[1].indexOf(',') !== -1;
        var suffix = m[2];
        var start = null;

        el.style.fontVariantNumeric = 'tabular-nums';

        function frame(ts) {
            if (start === null) start = ts;
            var p = Math.min((ts - start) / DURATION, 1);
            var value = Math.round(target * easeOutCubic(p));
            el.textContent = (withCommas ? value.toLocaleString('en-US') : String(value)) + suffix;
            if (p < 1) {
                requestAnimationFrame(frame);
            } else {
                el.textContent = text; // always finish on the exact server-rendered value
            }
        }
        requestAnimationFrame(frame);
    }

    document.addEventListener('DOMContentLoaded', function () {
        var els = Array.prototype.filter.call(document.querySelectorAll(SELECTOR), function (el) {
            return !el.closest('.dash-live') && el.children.length === 0 && NUMBER.test(el.textContent.trim());
        });
        if (!els.length) return;

        if (!('IntersectionObserver' in window)) {
            els.forEach(run);
            return;
        }
        var io = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    io.unobserve(entry.target);
                    run(entry.target);
                }
            });
        }, { threshold: 0.3 });
        els.forEach(function (el) { io.observe(el); });
    });
})();

/* ── Duplicate person check ("Already recorded") ──────────────────────────────
 * Before a household form is submitted, the people on it are checked against everyone
 * already registered in any barangay (same first, middle and last name + date of birth).
 * If someone is already recorded, the modal below is shown and the form keeps what was typed.
 * The server runs the same check on save, so this is a convenience, not the only guard.
 */
var SW_ICON = {
    warn: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3.6l9.2 16H2.8z"/><path d="M12 10v4.2M12 17.2v.1"/></svg>',
    info: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v5.2M12 7.6v.1"/></svg>'
};

function showDuplicateModal(hits) {
    if (!hits || !hits.length) return;
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    var other = false;
    var items = hits.map(function (h) {
        var who = '<b>' + esc(h.name || h.label) + '</b>' + (h.dob ? ' <span class="dup-dob">born ' + esc(h.dob) + '</span>' : '');
        var msg;
        if (h.kind === 'form') {
            msg = 'is entered more than once in this form (same as ' + esc(h.with) + ').';
        } else if (h.kind === 'race') {
            msg = 'was just recorded by someone else. Reload the page and check the household list.';
        } else {
            var where = h.same_barangay ? 'in your barangay' : 'in Barangay ' + esc(h.barangay);
            if (!h.same_barangay) other = true;
            msg = h.kind === 'head'
                ? 'is already recorded as the household head ' + where + '.'
                : 'is already recorded as a family member' + (h.relationship ? ' (' + esc(h.relationship) + ')' : '') +
                  ' of ' + esc(h.head_name) + '\u2019s household ' + where + '.';
        }
        var action = h.can_transfer
            ? '<div class="dup-action"><button type="button" class="btn btn-primary dup-transfer" data-hit="' + hits.indexOf(h) + '">Request transfer of this household</button></div>'
            : (h.can_transfer_member
                ? '<div class="dup-action"><button type="button" class="btn btn-primary dup-transfer" data-hit="' + hits.indexOf(h) + '">Request transfer of this family member</button></div>'
                : '');
        return '<li class="dup-item"><div class="dup-label">' + esc(h.label) + '</div><div>' + who + ' ' + msg + '</div>' + action + '</li>';
    }).join('');
    var note = other
        ? '<p class="dup-note">A person can only be registered once. If this family, or one of its members, has moved to your barangay, ask for the transfer instead of adding the person again \u2014 the social worker of their current barangay will be asked to approve.</p>'
        : '<p class="dup-note">Nothing was saved. Check the entry, or open the existing record instead of adding it again.</p>';

    var m = document.getElementById('dupModal');
    if (!m) {
        m = document.createElement('div');
        m.id = 'dupModal';
        m.className = 'modal';
        m.setAttribute('role', 'alertdialog');
        m.setAttribute('aria-modal', 'true');
        document.body.appendChild(m);
    }
    m.innerHTML =
        '<div class="modal-box dup-modal">' +
            '<div class="modal-head"><div class="flash-head flash-confirm"><span class="flash-ico">' + SW_ICON.warn + '</span><div><h2>Already recorded</h2>' +
            '<div class="mini">' + (hits.length > 1 ? hits.length + ' people on this form are' : 'This person is') + ' already in the system</div></div></div></div>' +
            '<ul class="dup-list">' + items + '</ul>' + note +
            '<div class="actions"><button type="button" class="btn btn-primary" id="dupOk">OK, go back</button></div>' +
        '</div>';
    m.classList.add('show');
    var ok = document.getElementById('dupOk');
    ok.addEventListener('click', function () { m.classList.remove('show'); });
    ok.focus();
    m.querySelectorAll('.dup-transfer').forEach(function (b) {
        b.addEventListener('click', function () { showTransferRequestForm(m, hits[+b.getAttribute('data-hit')]); });
    });
}

/* Ask the social worker of the barangay a family is leaving to approve moving it to ours. */
function showTransferRequestForm(m, hit) {
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    if (hit.can_transfer_member) {
        // ONE family member moves (not the whole household): join one of our households, or start a household here.
        var join = hit.transfer_mode === 'join';
        m.innerHTML =
            '<div class="modal-box dup-modal">' +
                '<div class="modal-head"><div><h2>Request member transfer</h2>' +
                '<div class="mini">' + esc(hit.name) + ' \u00b7 now a member of ' + esc(hit.head_name) + '\u2019s household in Barangay ' + esc(hit.barangay) + '</div></div></div>' +
                '<p class="dup-note" style="margin-top:0">The social worker of Barangay ' + esc(hit.barangay) + ' will be asked to approve moving only this person' +
                (join ? ' into the household of <b>' + esc(hit.to_head_name) + '</b> in your barangay.' : ' to your barangay, where they will head a new household.') +
                ' The rest of their household stays where it is. Nothing changes until it is approved.</p>' +
                '<form method="post" action="households.php">' +
                    '<input type="hidden" name="request_member_transfer" value="1">' +
                    '<input type="hidden" name="composition_id" value="' + esc(hit.composition_id) + '">' +
                    '<input type="hidden" name="mode" value="' + (join ? 'join' : 'new_head') + '">' +
                    '<input type="hidden" name="to_household_id" value="' + esc(hit.to_household_id) + '">' +
                    '<input type="hidden" name="relationship" value="' + esc(hit.new_relationship) + '">' +
                    '<div class="form-grid" style="grid-template-columns:1fr">' +
                        (join ? '' :
                        '<div class="field"><label>New Purok / Sitio / Street (in your barangay)</label>' +
                            '<input name="new_purok_street" maxlength="150" required pattern="\\S.*" title="This field is required" autocomplete="off"></div>' +
                        '<div class="field"><label>Contact No. (optional)</label><input name="contact_no" maxlength="11" pattern="\\d{11}" placeholder="e.g. 0917XXXXXXX"></div>' +
                        '<div class="field"><label>4P\u2019s Member</label><select name="is_4ps_member" required>' +
                            '<option value="" disabled selected>Select Yes / No</option><option value="No">No</option><option value="Yes">Yes</option></select></div>') +
                        '<div class="field"><label>Note to the other social worker (optional)</label>' +
                            '<input name="note" maxlength="250" placeholder="e.g. Moved in with her husband last month"></div>' +
                    '</div>' +
                    '<div class="actions">' +
                        '<button type="button" class="btn btn-light" id="trCancel">Cancel</button>' +
                        '<button class="btn btn-primary">Send request</button>' +
                    '</div>' +
                '</form>' +
            '</div>';
        document.getElementById('trCancel').addEventListener('click', function () { m.classList.remove('show'); });
        (m.querySelector('input[name="new_purok_street"]') || m.querySelector('input[name="note"]')).focus();
        return;
    }
    m.innerHTML =
        '<div class="modal-box dup-modal">' +
            '<div class="modal-head"><div><h2>Request household transfer</h2>' +
            '<div class="mini">Household of ' + esc(hit.head_name) + ' \u00b7 currently in Barangay ' + esc(hit.barangay) + '</div></div></div>' +
            '<p class="dup-note" style="margin-top:0">The social worker of Barangay ' + esc(hit.barangay) + ' will be asked to approve moving this household ' +
            '(the head and all family members) to your barangay. Nothing changes until they approve.</p>' +
            '<form method="post" action="households.php">' +
                '<input type="hidden" name="request_transfer" value="1">' +
                '<input type="hidden" name="household_id" value="' + esc(hit.household_id) + '">' +
                '<div class="form-grid" style="grid-template-columns:1fr">' +
                    '<div class="field"><label>New Purok / Sitio / Street (in your barangay)</label>' +
                        '<input name="new_purok_street" maxlength="150" required pattern="\\S.*" title="This field is required" autocomplete="off"></div>' +
                    '<div class="field"><label>Note to the other social worker (optional)</label>' +
                        '<input name="note" maxlength="250" placeholder="e.g. Family moved here last month"></div>' +
                '</div>' +
                '<div class="actions">' +
                    '<button type="button" class="btn btn-light" id="trCancel">Cancel</button>' +
                    '<button class="btn btn-primary">Send request</button>' +
                '</div>' +
            '</form>' +
        '</div>';
    document.getElementById('trCancel').addEventListener('click', function () { m.classList.remove('show'); });
    m.querySelector('input[name="new_purok_street"]').focus();
}

/* Soft warning: same name as someone already recorded, but a different date of birth.
 * Not a block - the person can confirm it is someone else and carry on. */
function showSimilarModal(items, onContinue) {
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    var list = items.map(function (it) {
        var rows = it.matches.map(function (m) {
            var where = m.same_barangay ? 'in your barangay' : 'in Barangay ' + esc(m.barangay);
            var role = m.kind === 'head'
                ? 'household head ' + where
                : 'family member' + (m.relationship ? ' (' + esc(m.relationship) + ')' : '') + ' of ' + esc(m.head_name) + '\u2019s household ' + where;
            return '<li><b>' + esc(m.name) + '</b>, ' + (m.dob ? 'born ' + esc(m.dob) : 'date of birth not recorded') + ' \u2014 ' + role + '</li>';
        }).join('');
        return '<li class="dup-item dup-soft"><div class="dup-label">' + esc(it.label) + '</div>' +
               '<div><b>' + esc(it.name) + '</b> <span class="dup-dob">born ' + esc(it.dob) + '</span> has the same name as:</div>' +
               '<ul class="dup-matches">' + rows + '</ul></li>';
    }).join('');

    var m = document.getElementById('similarModal');
    if (!m) {
        m = document.createElement('div');
        m.id = 'similarModal';
        m.className = 'modal';
        m.setAttribute('role', 'alertdialog');
        m.setAttribute('aria-modal', 'true');
        document.body.appendChild(m);
    }
    m.innerHTML =
        '<div class="modal-box dup-modal">' +
            '<div class="modal-head"><div class="flash-head flash-info"><span class="flash-ico">' + SW_ICON.info + '</span><div><h2>Similar person found</h2>' +
            '<div class="mini">The date of birth is different, so this may be someone else</div></div></div></div>' +
            '<ul class="dup-list">' + list + '</ul>' +
            '<p class="dup-note">Is this a different person? If it is the same person, go back and correct the date of birth, or open the existing record instead.</p>' +
            '<div class="actions">' +
                '<button type="button" class="btn btn-light" id="simBack">Go back and check</button>' +
                '<button type="button" class="btn btn-primary" id="simGo">Yes, a different person \u2014 continue</button>' +
            '</div>' +
        '</div>';
    m.classList.add('show');
    document.getElementById('simBack').addEventListener('click', function () { m.classList.remove('show'); });
    document.getElementById('simGo').addEventListener('click', function () { m.classList.remove('show'); onContinue(); });
    document.getElementById('simBack').focus();
}

(function () {
    var SEL = 'form[data-hh-head], form[data-hh-members], form[data-hh-addmember], form.sw-edit-form';

    function val(form, name) { var e = form.elements[name]; return e ? String(e.value || '').trim() : ''; }

    // The people typed into a household form.
    function collect(form) {
        var people = [], i;
        if (form.hasAttribute('data-hh-head')) {
            people.push({ label: 'Household head', first_name: val(form, 'first_name'), middle_name: val(form, 'middle_name'),
                          last_name: val(form, 'last_name'), dob: val(form, 'date_of_birth') });
        } else if (form.hasAttribute('data-hh-addmember')) {
            people.push({ label: 'New member', first_name: val(form, 'first_name'), middle_name: val(form, 'middle_name'),
                          last_name: val(form, 'last_name'), dob: val(form, 'date_of_birth'),
                          target_household_id: val(form, 'household_id'), relationship: val(form, 'relationship') });
        } else if (form.hasAttribute('data-hh-members')) {
            for (i = 0; form.elements['member_' + i + '_first_name']; i++) {
                people.push({ label: 'Member ' + (i + 1), first_name: val(form, 'member_' + i + '_first_name'),
                              middle_name: val(form, 'member_' + i + '_middle_name'),
                              last_name: val(form, 'member_' + i + '_last_name'), dob: val(form, 'member_' + i + '_dob') });
            }
        } else {
            people.push({ label: 'Household head', ref_type: 'head', ref_id: val(form, 'household_id'),
                          first_name: val(form, 'first_name'), middle_name: val(form, 'middle_name'),
                          last_name: val(form, 'last_name'), dob: val(form, 'date_of_birth') });
            form.querySelectorAll('input[name^="member_ids["]').forEach(function (el) {
                var m = /\[(\d+)\]/.exec(el.name);
                if (!m || !el.value) return;
                var ix = m[1];
                people.push({ label: 'Family member', ref_type: 'member', ref_id: el.value,
                              first_name: val(form, 'comp_' + ix + '_first_name'), middle_name: val(form, 'comp_' + ix + '_middle_name'),
                              last_name: val(form, 'comp_' + ix + '_last_name'), dob: val(form, 'comp_' + ix + '_dob') });
            });
        }
        return people;
    }

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form.matches || !form.matches(SEL) || e.defaultPrevented) return;
        if (form.dataset.dupOk === '1') { form.dataset.dupOk = ''; return; }   // already checked: let it through
        e.preventDefault();
        var submitter = e.submitter;
        function proceed() {
            form.dataset.dupOk = '1';
            if (form.requestSubmit) form.requestSubmit(submitter || undefined); else form.submit();
        }
        fetch('households.php?action=check_duplicates', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ people: collect(form) })
        }).then(function (r) { return r.json(); })
          .then(function (d) {
              if (d && d.duplicates && d.duplicates.length) showDuplicateModal(d.duplicates);          // exact match: blocked
              else if (d && d.similar && d.similar.length) showSimilarModal(d.similar, proceed);        // same name only: ask first
              else proceed();
          })
          .catch(proceed);   // network hiccup: the server still checks on save
    });
})();

/* ── Household transfer requests: approve / reject / cancel in a modal (no browser pop-up),
 *    and removing finished request cards with a fade. ───────────────────────────────────── */
(function () {
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    // Same three dialogs for a request about ONE family member (not the whole household).
    function memberConfig(kind, d, who) {
        var sub = 'Family member: ' + esc(d.name);
        var dest = d.mode === 'join'
            ? 'join the household of <strong>' + esc(d.target || 'another household') + '</strong> in <strong>Barangay ' + esc(d.to) + '</strong>'
            : 'move to <strong>Barangay ' + esc(d.to) + '</strong> and head a new household there';
        if (kind === 'approve') return {
            title: 'Approve member transfer?', sub: sub,
            body: who + ' will leave the household of ' + esc(d.head) + ' and ' + dest + '. The rest of that household stays in your records.',
            name: 'approve_transfer', cancel: 'Cancel', ok: 'Approve transfer', okClass: 'btn-primary', field: false
        };
        if (kind === 'reject') return {
            title: 'Reject member transfer', sub: sub,
            body: who + ' will stay in the household of ' + esc(d.head) + '. The social worker of Barangay ' + esc(d.to) + ' will see your reason.',
            name: 'reject_transfer', cancel: 'Cancel', ok: 'Reject request', okClass: 'btn-reject', field: true
        };
        return {
            title: 'Cancel transfer request?', sub: sub,
            body: 'Withdraw your request to move ' + who + ' out of the household of ' + esc(d.head) + '? You can send a new request later.',
            name: 'cancel_transfer', cancel: 'Keep request', ok: 'Cancel request', okClass: 'btn-reject', field: false
        };
    }

    // What each button asks for. `field` adds the labelled reason input used elsewhere in the system.
    function config(kind, d) {
        var who = '<strong>' + esc(d.name) + '</strong>';
        if (d.kind === 'member') return memberConfig(kind, d, who);
        if (kind === 'approve') return {
            title: 'Approve transfer?', sub: 'Household of ' + esc(d.name),
            body: 'The whole household of ' + who + ' (the head and all family members) will move to <strong>Barangay ' + esc(d.to) +
                  '</strong> and will no longer appear in your records.',
            name: 'approve_transfer', cancel: 'Cancel', ok: 'Approve transfer', okClass: 'btn-primary', field: false
        };
        if (kind === 'reject') return {
            title: 'Reject transfer request', sub: 'Household of ' + esc(d.name),
            body: 'The household of ' + who + ' will stay in your barangay. The social worker of Barangay ' + esc(d.to) + ' will see your reason.',
            name: 'reject_transfer', cancel: 'Cancel', ok: 'Reject request', okClass: 'btn-reject', field: true
        };
        return {
            title: 'Cancel transfer request?', sub: 'Household of ' + esc(d.name),
            body: 'Withdraw your request to move ' + who + '\u2019s household out of <strong>Barangay ' + esc(d.to) + '</strong>? You can send a new request later.',
            name: 'cancel_transfer', cancel: 'Keep request', ok: 'Cancel request', okClass: 'btn-reject', field: false
        };
    }

    function openDecision(kind, d) {
        var c = config(kind, d);
        var m = document.getElementById('transferModal');
        if (!m) {
            m = document.createElement('div');
            m.id = 'transferModal';
            m.className = 'modal';
            m.setAttribute('role', 'alertdialog');
            m.setAttribute('aria-modal', 'true');
            document.body.appendChild(m);
        }
        m.innerHTML =
            '<div class="modal-box dup-modal">' +
                '<div class="modal-head"><div><h2>' + c.title + '</h2><div class="mini">' + c.sub + '</div></div></div>' +
                '<form method="post" action="households.php">' +
                    '<input type="hidden" name="request_id" value="' + esc(d.requestId) + '">' +
                    '<input type="hidden" name="' + c.name + '" value="1">' +
                    '<p class="dup-note" style="margin-top:0">' + c.body + '</p>' +
                    (c.field
                        ? '<div class="form-grid" style="grid-template-columns:1fr"><div class="field full"><label for="trReason">Reason for rejection (optional)</label>' +
                          '<input type="text" id="trReason" name="review_note" maxlength="250" autocomplete="off" placeholder="e.g. Family has not moved yet"></div></div>'
                        : '') +
                    '<div class="actions">' +
                        '<button type="button" class="btn btn-light" id="trNo">' + c.cancel + '</button>' +
                        '<button type="submit" class="btn ' + c.okClass + '" id="trYes">' + c.ok + '</button>' +
                    '</div>' +
                '</form>' +
            '</div>';
        m.classList.add('show');
        document.getElementById('trNo').addEventListener('click', function () { m.classList.remove('show'); });
        m.querySelector('form').addEventListener('submit', function () {
            var y = document.getElementById('trYes'); setTimeout(function () { y.disabled = true; }, 0);   // no double submit
        });
        var first = document.getElementById('trReason') || document.getElementById('trNo');
        first.focus();
    }

    document.addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('[data-transfer]') : null;
        if (!b) return;
        e.preventDefault();
        openDecision(b.getAttribute('data-transfer'), {
            requestId: b.getAttribute('data-request-id'), name: b.getAttribute('data-name'), to: b.getAttribute('data-to'),
            kind: b.getAttribute('data-kind'), mode: b.getAttribute('data-mode'), target: b.getAttribute('data-target'), head: b.getAttribute('data-head')
        });
    });

    // ✕ on a finished request card: fade it out, tell the server, and tidy up if it was the last one.
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form.matches || !form.matches('form[data-transfer-dismiss]')) return;
        e.preventDefault();
        var card = form.closest('.transfer-mini');
        if (!card || !window.fetch) { form.submit(); return; }
        var data = new FormData(form); data.append('dismiss_transfer', '1');

        card.style.maxHeight = card.offsetHeight + 'px';          // fix the height first so it can collapse smoothly
        void card.offsetHeight;
        card.classList.add('is-fading');

        fetch(form.getAttribute('action') || 'households.php', {
            method: 'POST', body: data, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' }
        }).then(function (r) {
            if (!r.ok) throw new Error('failed');
            setTimeout(function () {
                var group = card.parentNode;
                card.remove();
                if (group && group.id === 'transferGroup' && !group.querySelector('.transfer-mini')) group.remove();
            }, 380);
        }).catch(function () {
            card.classList.remove('is-fading'); card.style.maxHeight = '';   // could not save: bring it back and let the page explain
            form.submit();
        });
    });
})();

/* ── Result messages as a pop-up ─────────────────────────────────────────────────────────────
 * After an action (saved, approved, error...) the pages print a success / error banner at the top,
 * which pushes the content down. Here those banners are lifted out of the page and shown in a modal
 * that the user closes with the X (or Esc, or a click outside). If this script cannot run, the banner
 * simply stays where it is, so no message is ever lost.
 *
 * Left inline on purpose: anything marked data-inline (login messages, standing notices such as
 * "no barangay assigned" or "center is Full"), notification-list items, and warnings.
 */
(function () {
    var ICON = {
        success: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M8 12.5l2.8 2.8L16 9.6"/></svg>',
        error:   '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7.5v5.5M12 16.4v.1"/></svg>',
        close:   '<svg class="ui-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>'
    };

    // Every result-banner style used in the system: .alert-success/.alert-danger (most pages) and
    // .sw-inline-success/.sw-inline-error (Social Worker casualties + evacuation pages). Any other element can opt in
    // with data-flash="success" or data-flash="error".
    var BANNERS = '.alert-success, .alert-danger, .sw-inline-success, .sw-inline-error, [data-flash]';

    function kindOf(el) {
        var f = el.getAttribute('data-flash');
        if (f) return f === 'error' || f === 'danger' ? 'error' : 'success';
        return (el.classList.contains('alert-danger') || el.classList.contains('sw-inline-error')) ? 'error' : 'success';
    }

    function findBanners() {
        return Array.prototype.filter.call(document.querySelectorAll(BANNERS), function (el) {
            return !el.closest('[data-inline], .notif-alert');
        });
    }

    function open() {
        var banners = findBanners();
        var items = [];
        banners.forEach(function (el) {
            var text = (el.textContent || '').replace(/\s+/g, ' ').trim();
            if (text) items.push({ type: kindOf(el), text: text });
        });
        if (!items.length) return;
        banners.forEach(function (el) { if (el.parentNode) el.parentNode.removeChild(el); });

        var errors = items.filter(function (i) { return i.type === 'error'; }).length;
        var kind   = errors === 0 ? 'success' : (errors === items.length ? 'error' : 'mixed');
        var title  = kind === 'success' ? 'Success' : (kind === 'error' ? 'Something went wrong' : 'Notice');

        var prev = document.activeElement;
        var m = document.createElement('div');
        m.id = 'flashModal';
        m.className = 'modal show';
        m.setAttribute('role', 'alertdialog');
        m.setAttribute('aria-modal', 'true');
        m.setAttribute('aria-labelledby', 'flashTitle');

        var box = document.createElement('div');
        box.className = 'modal-box flash-modal';

        var head = document.createElement('div');
        head.className = 'modal-head';
        var left = document.createElement('div');
        left.className = 'flash-head flash-' + (kind === 'mixed' ? 'success' : kind);
        left.innerHTML = '<span class="flash-ico">' + (kind === 'error' ? ICON.error : ICON.success) + '</span>';
        var h2 = document.createElement('h2');
        h2.id = 'flashTitle';
        h2.textContent = title;
        left.appendChild(h2);
        var x = document.createElement('button');
        x.type = 'button';
        x.className = 'icon-btn';
        x.id = 'flashClose';
        x.setAttribute('aria-label', 'Close');
        x.innerHTML = ICON.close;
        head.appendChild(left);
        head.appendChild(x);

        var list = document.createElement('ul');
        list.className = 'flash-list';
        items.forEach(function (i) {
            var li = document.createElement('li');
            li.className = 'flash-item flash-' + i.type;
            li.textContent = i.text;             // textContent: a message can never inject markup
            list.appendChild(li);
        });

        box.appendChild(head);
        box.appendChild(list);
        m.appendChild(box);
        document.body.appendChild(m);

        function close() {
            document.removeEventListener('keydown', onKey);
            if (m.parentNode) m.parentNode.removeChild(m);
            if (prev && prev.focus) { try { prev.focus(); } catch (e) {} }
        }
        function onKey(e) { if (e.key === 'Escape') close(); }
        x.addEventListener('click', close);
        m.addEventListener('click', function (e) { if (e.target === m) close(); });
        document.addEventListener('keydown', onKey);
        x.focus();
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', open);
    else open();
})();

/* ── Loading indicators (whole system) ───────────────────────────────────────────────────────
 * - Forms: if the server is still working after a moment, a dimmed overlay with a spinner and a short
 *   label ("Saving...", "Logging in...") appears. Fast saves show nothing. A second click or Enter while
 *   it is working is ignored, so nothing is submitted twice.
 * - Moving between pages (clicking a link or menu item): a slim progress bar across the top of the page.
 *   The bar is for page navigation only: saving, logging in and background requests never show it.
 * - Left alone: downloads/exports and new-tab links (the page never leaves, so a spinner would hang),
 *   search/filter forms that use GET, and every background request (live updates, duplicate check, ...).
 *
 * Opt-outs / hints:  data-no-loading on a form or link  ·  data-loading="Sending..." on a form or button
 * Helpers for code that does its own fetch:  swLoading.show('Label') / swLoading.hide()
 * Never disables the submit button (that would drop its name/value from the submitted form).
 */
(function () {
    var cfg = { barDelay: 200, overlayDelay: 250, formSafety: 60000, linkSafety: 20000 };
    var NS = 'sw-load';

    function el(tag, cls, html) { var e = document.createElement(tag); if (cls) e.className = cls; if (html != null) e.innerHTML = html; return e; }

    /* ---- top progress bar (counted, so overlapping requests share it) ---- */
    var barCount = 0, barTimer = null, barEl = null;
    function bar() {
        if (!barEl) { barEl = el('div', 'sw-topbar', '<i></i>'); barEl.setAttribute('role', 'progressbar'); barEl.setAttribute('aria-label', 'Loading'); document.body.appendChild(barEl); }
        return barEl;
    }
    function barStart() {
        barCount++;
        if (barCount === 1) barTimer = setTimeout(function () { bar().classList.add('show'); }, cfg.barDelay);
    }
    function barDone() {
        barCount = Math.max(0, barCount - 1);
        if (barCount === 0) { clearTimeout(barTimer); if (barEl) barEl.classList.remove('show'); }
    }
    function barReset() { barCount = 0; clearTimeout(barTimer); if (barEl) barEl.classList.remove('show'); }

    /* ---- overlay with spinner + label (counted) ---- */
    var ovCount = 0, ovEl = null, ovText = null;
    function overlay() {
        if (!ovEl) {
            ovEl = el('div', 'sw-loading');
            ovEl.setAttribute('role', 'status'); ovEl.setAttribute('aria-live', 'polite');
            ovEl.innerHTML = '<div class="sw-loading-card"><span class="sw-spinner" aria-hidden="true"></span><span class="sw-loading-text"></span></div>';
            ovText = ovEl.querySelector('.sw-loading-text');
            document.body.appendChild(ovEl);
        }
        return ovEl;
    }
    var swLoading = {
        config: cfg,
        show: function (label) { ovCount++; overlay(); ovText.textContent = label || 'Please wait\u2026'; ovEl.classList.add('show'); },
        hide: function () { ovCount = Math.max(0, ovCount - 1); if (ovCount === 0 && ovEl) ovEl.classList.remove('show'); },
        reset: function () { ovCount = 0; if (ovEl) ovEl.classList.remove('show'); }
    };
    window.swLoading = swLoading;

    function inferLabel(form, btn) {
        var explicit = (form && form.getAttribute('data-loading')) || (btn && btn.getAttribute && btn.getAttribute('data-loading'));
        if (explicit) return explicit;
        var t = ((btn && (btn.textContent || btn.value)) || '').toLowerCase();
        if (/log\s?in|sign\s?in/.test(t)) return 'Logging in\u2026';
        if (/verify/.test(t)) return 'Verifying\u2026';
        if (/delete|remove/.test(t)) return 'Removing\u2026';
        if (/approve|reject|cancel|request|send|submit/.test(t)) return 'Submitting\u2026';
        if (/save|add|create|register|enter|update|edit|record|assess|apply|confirm|post|release|assign/.test(t)) return 'Saving\u2026';
        return 'Please wait\u2026';
    }

    /* ---- forms ---- */
    var active = [];   // forms currently waiting, so a back/forward restore or a timeout can undo everything
    function releaseForm(form) {
        if (!form || form.dataset.swBusy !== '1') return;
        form.dataset.swBusy = '';
        clearTimeout(form._swOv); clearTimeout(form._swSafe);
        if (form._swOverlayOn) { swLoading.hide(); form._swOverlayOn = false; }
        active = active.filter(function (f) { return f !== form; });
    }
    function releaseAll() { active.slice().forEach(releaseForm); barReset(); swLoading.reset(); }

    // Capture phase: runs before every other handler, so a second submit never reaches the page's own code.
    document.addEventListener('submit', function (e) {
        var f = e.target;
        if (f && f.dataset && f.dataset.swBusy === '1') { e.preventDefault(); e.stopImmediatePropagation(); }
    }, true);

    // Bubble phase, registered last: by now any handler that cancelled the submit (validation, duplicate
    // check, confirmation) has said so, and only a submit that is really going ahead starts the spinner.
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (e.defaultPrevented || !form || !form.matches || form.hasAttribute('data-no-loading')) return;
        var btn = e.submitter || form.querySelector('button[type="submit"], input[type="submit"], button:not([type])');
        var target = (btn && btn.formTarget) || form.getAttribute('target');
        if (target && target !== '_self') return;                          // opens elsewhere: this page never "finishes"
        var isGet = ((btn && btn.formMethod) || form.getAttribute('method') || 'get').toLowerCase() === 'get';
        if (isGet) return;                                                // search / filter forms: nothing to show

        form.dataset.swBusy = '1';
        var label = inferLabel(form, btn);
        form._swOv = setTimeout(function () { if (form.dataset.swBusy === '1') { swLoading.show(label); form._swOverlayOn = true; } }, cfg.overlayDelay);
        form._swSafe = setTimeout(function () { releaseForm(form); }, cfg.formSafety);   // never leave a form stuck (e.g. a download)
        active.push(form);
    });

    /* ---- link navigation ---- */
    document.addEventListener('click', function (e) {
        if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        var a = e.target.closest ? e.target.closest('a[href]') : null;
        if (!a || a.hasAttribute('data-no-loading') || a.hasAttribute('download')) return;
        var t = a.getAttribute('target'); if (t && t !== '_self') return;
        var raw = a.getAttribute('href') || '';
        if (raw === '' || raw.charAt(0) === '#' || /^(javascript:|mailto:|tel:)/i.test(raw)) return;
        var u; try { u = new URL(a.href, location.href); } catch (err) { return; }
        if (u.origin !== location.origin) return;
        if (u.pathname === location.pathname && u.search === location.search && u.hash) return;        // in-page anchor
        if (/[?&](export|download|print)=/i.test(u.search)) return;                                       // file downloads never navigate away
        barStart();
        setTimeout(barDone, cfg.linkSafety);                                                              // the click may be cancelled
    });

    /* ---- coming back with the Back button (page restored from memory with the spinner still on) ---- */
    window.addEventListener('pageshow', function (e) { if (e.persisted) releaseAll(); });
    window.swLoadingReset = releaseAll;
})();

/* ── In-app dialogs instead of the browser's alert() / confirm() ─────────────────────────────
 * alert(msg)  -> a pop-up with an X (same look as the result messages). Still works everywhere, no code changes.
 * confirm     -> a native confirm() freezes the page until it is answered, which a pop-up cannot do, so the
 *                action now waits for the button in the pop-up instead:
 *      <form data-confirm="Cancel this booking?" ...>            the form is submitted only after "Confirm"
 *      <button data-confirm="Reject VR-001?" ...>                the click goes through only after "Confirm"
 *      <button data-confirm="Delete?" data-confirm-href="x.php?delete=1">   goes to the address after "Confirm"
 *   optional:  data-confirm-title  data-confirm-ok="Delete"  data-confirm-cancel="Keep"  data-confirm-style="danger"
 * From JavaScript:  swAlert('Saved.', 'success')  ·  swConfirm('Sure?', {danger:true}).then(function (ok) { ... })
 */
(function () {
    var ICON = {
        success: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M8 12.5l2.8 2.8L16 9.6"/></svg>',
        error:   '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7.5v5.5M12 16.4v.1"/></svg>',
        info:    '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v5.2M12 7.6v.1"/></svg>',
        confirm: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3.6l9.2 16H2.8z"/><path d="M12 10v4.2M12 17.2v.1"/></svg>',
        close:   '<svg class="ui-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>'
    };
    var TITLE = { success: 'Success', error: 'Something went wrong', info: 'Notice', confirm: 'Please confirm' };

    // Dialogs open one after another, never stacked on top of each other.
    var chain = Promise.resolve();
    function enqueue(fn) { var p = chain.then(fn); chain = p.then(function () {}, function () {}); return p; }

    // Plain alert('...') has no type, so pick the icon from the wording.
    function guessKind(m) {
        if (/\b(wrong|fail|failed|error|invalid|incorrect|expired|cannot|can't|could not|couldn't|not found|denied|unable)\b/i.test(m)) return 'error';
        if (/\b(saved|success|successfully|sent|added|updated|created|deleted|removed|approved|reset)\b/i.test(m)) return 'success';
        return 'info';
    }

    function show(cfg) {
        return new Promise(function (resolve) {
            var prev = document.activeElement;
            var m = document.createElement('div');
            m.id = 'swDialog';
            m.className = 'modal show';
            m.setAttribute('role', 'alertdialog');
            m.setAttribute('aria-modal', 'true');
            m.setAttribute('aria-labelledby', 'swDialogTitle');
            m.setAttribute('aria-describedby', 'swDialogMsg');

            var box = document.createElement('div'); box.className = 'modal-box flash-modal';
            var head = document.createElement('div'); head.className = 'modal-head';
            var left = document.createElement('div'); left.className = 'flash-head flash-' + cfg.kind;
            left.innerHTML = '<span class="flash-ico">' + ICON[cfg.kind] + '</span>';
            var h2 = document.createElement('h2'); h2.id = 'swDialogTitle'; h2.textContent = cfg.title || TITLE[cfg.kind];
            left.appendChild(h2);
            var x = document.createElement('button'); x.type = 'button'; x.className = 'icon-btn'; x.setAttribute('aria-label', 'Close'); x.innerHTML = ICON.close;
            head.appendChild(left); head.appendChild(x);

            var msg = document.createElement('div'); msg.id = 'swDialogMsg'; msg.className = 'dialog-msg flash-item flash-' + cfg.kind; msg.textContent = cfg.message;   // textContent: never markup

            box.appendChild(head); box.appendChild(msg);
            var okBtn = null, noBtn = null;
            if (cfg.confirm) {
                var acts = document.createElement('div'); acts.className = 'actions';
                noBtn = document.createElement('button'); noBtn.type = 'button'; noBtn.className = 'btn btn-light'; noBtn.textContent = cfg.cancelText || 'Cancel';
                okBtn = document.createElement('button'); okBtn.type = 'button'; okBtn.className = 'btn ' + (cfg.danger ? 'btn-reject' : 'btn-primary'); okBtn.textContent = cfg.okText || 'Confirm';
                acts.appendChild(noBtn); acts.appendChild(okBtn); box.appendChild(acts);
            }
            m.appendChild(box); document.body.appendChild(m);

            var done = false;
            function finish(result) {
                if (done) return; done = true;
                document.removeEventListener('keydown', onKey, true);
                if (m.parentNode) m.parentNode.removeChild(m);
                if (prev && prev.focus) { try { prev.focus(); } catch (e) {} }
                resolve(result);
            }
            function onKey(e) { if (e.key === 'Escape') { e.stopPropagation(); finish(false); } }
            x.addEventListener('click', function () { finish(false); });
            m.addEventListener('click', function (e) { if (e.target === m) finish(false); });
            document.addEventListener('keydown', onKey, true);
            if (okBtn) {
                okBtn.addEventListener('click', function () { finish(true); });
                noBtn.addEventListener('click', function () { finish(false); });
                (cfg.danger ? noBtn : okBtn).focus();          // a destructive action never has focus by default
            } else { x.focus(); }
        });
    }

    window.swAlert = function (message, kind) {
        var text = String(message == null ? '' : message);
        return enqueue(function () { return show({ kind: kind || guessKind(text), message: text, confirm: false }); }).then(function () {});
    };
    window.swConfirm = function (message, opts) {
        opts = opts || {};
        return enqueue(function () {
            return show({ kind: 'confirm', message: String(message == null ? '' : message), confirm: true,
                          title: opts.title, okText: opts.ok, cancelText: opts.cancel, danger: !!opts.danger });
        });
    };
    window.alert = function (message) { window.swAlert(message); };   // every existing alert('...') becomes a pop-up

    function optsOf(el) {
        return { title: el.getAttribute('data-confirm-title') || undefined, ok: el.getAttribute('data-confirm-ok') || undefined,
                 cancel: el.getAttribute('data-confirm-cancel') || undefined, danger: el.getAttribute('data-confirm-style') === 'danger' };
    }

    // Forms: capture phase, so nothing else (duplicate check, loading overlay, page scripts) sees the submit until it is confirmed.
    document.addEventListener('submit', function (e) {
        var f = e.target;
        if (!f || !f.hasAttribute || !f.hasAttribute('data-confirm')) return;
        if (f.dataset.confirmed === '1') { f.dataset.confirmed = ''; return; }
        e.preventDefault(); e.stopImmediatePropagation();
        if (f._swAsking) return;
        f._swAsking = true;
        var submitter = e.submitter;
        window.swConfirm(f.getAttribute('data-confirm'), optsOf(f)).then(function (ok) {
            f._swAsking = false;
            if (!ok) return;
            f.dataset.confirmed = '1';
            if (f.requestSubmit) f.requestSubmit(submitter || undefined); else f.submit();
        });
    }, true);

    // Buttons / links / anything clickable (a form's own buttons are handled by the form rule above).
    document.addEventListener('click', function (e) {
        var el = e.target.closest ? e.target.closest('[data-confirm]:not(form)') : null;
        if (!el) return;
        if (el.dataset.confirmed === '1') { el.dataset.confirmed = ''; return; }
        e.preventDefault(); e.stopImmediatePropagation();
        if (el._swAsking) return;
        el._swAsking = true;
        window.swConfirm(el.getAttribute('data-confirm'), optsOf(el)).then(function (ok) {
            el._swAsking = false;
            if (!ok) return;
            var href = el.getAttribute('data-confirm-href');
            if (href) { window.location.href = href; return; }
            el.dataset.confirmed = '1';
            el.click();
        });
    }, true);
})();
